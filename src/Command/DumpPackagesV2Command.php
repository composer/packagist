<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Command;

use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Package\V2Dumper;
use App\Package\V2DumpOutcome;
use App\Package\V2DumpResult;
use App\Package\V2DumpWindow;
use App\Service\Locker;
use App\Util\DoctrineTrait;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Graze\DogStatsD\Client as StatsDClient;
use Monolog\Logger;
use Seld\Signal\SignalHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
#[AsCommand(name: 'packagist:dump-v2', description: 'Dumps the packages into the p2 directory')]
class DumpPackagesV2Command extends Command
{
    use DoctrineTrait;

    public function __construct(
        private V2Dumper $dumper,
        private Locker $locker,
        private ManagerRegistry $doctrine,
        private string $cacheDir,
        private Logger $logger,
        private StatsDClient $statsd,
        private V2DumpWindow $dumpWindow,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('force', null, InputOption::VALUE_NONE, 'Force a dump of all packages'),
                new InputOption('advisory-index', null, InputOption::VALUE_NONE, 'Publish the experimental advisory bounds index for comparison with p2 metadata'),
                new InputOption('gc', null, InputOption::VALUE_NONE, 'Runs garbage collection of old files'),
                new InputOption('worker-id', null, InputOption::VALUE_REQUIRED, 'Worker ID for parallel operation (0-based)', 0),
                new InputOption('num-workers', null, InputOption::VALUE_REQUIRED, 'Total number of parallel workers', 1),
            ])
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $force = (bool) $input->getOption('force');
        $gc = (bool) $input->getOption('gc');
        $verbose = (bool) $input->getOption('verbose');
        $workerId = (int) $input->getOption('worker-id');
        $numWorkers = (int) $input->getOption('num-workers');

        if ($numWorkers < 1) {
            $output->writeln('<error>--num-workers must be >= 1</error>');

            return Command::FAILURE;
        }
        if ($workerId < 0 || $workerId >= $numWorkers) {
            $output->writeln('<error>--worker-id must be >= 0 and < --num-workers</error>');

            return Command::FAILURE;
        }

        $deployLock = $this->cacheDir.'/deploy.globallock';
        if (file_exists($deployLock)) {
            if ($verbose) {
                $output->writeln('Aborting, '.$deployLock.' file present');
            }

            return Command::SUCCESS;
        }

        // another dumper is still active
        $lockName = ($this->getName() ?? __CLASS__).'-'.$workerId;
        if ($gc) {
            if ($workerId > 0) {
                $output->writeln('<error>--gc can only be run from worker 0</error>');

                return Command::FAILURE;
            }
            $lockName = ($this->getName() ?? __CLASS__).'-gc';
        }
        if (!$this->locker->lockCommand($lockName)) {
            if ($verbose) {
                $output->writeln('Aborting, another task is running already');
            }

            return Command::SUCCESS;
        }

        if ($gc) {
            try {
                $this->dumper->gc();
            } finally {
                $this->locker->unlockCommand($lockName);
            }

            return Command::SUCCESS;
        }

        $signal = $force ? null : SignalHandler::create(null, $this->logger);

        $iterations = $force ? 1 : 120;
        try {
            if ($workerId === 0) {
                $this->dumper->dumpRoot($verbose, (bool) $input->getOption('advisory-index'));
            }

            while ($iterations--) {
                $selectedAt = new \DateTimeImmutable();
                $stale = $dropped = [];
                if ($force) {
                    // Dump everything publicly served: skip only suppressed (spam/malware) packages,
                    // matching V2Dumper::dump()'s own guard; gentle freezes keep their served files.
                    $sql = 'SELECT id FROM package WHERE (frozen IS NULL OR frozen NOT IN (:suppressed))';
                    $params = ['suppressed' => PackageFreezeReason::suppressingValues()];
                    $types = ['suppressed' => ArrayParameterType::STRING];
                    if ($numWorkers > 1) {
                        $sql .= ' AND id % :numWorkers = :workerId';
                        $params['numWorkers'] = $numWorkers;
                        $params['workerId'] = $workerId;
                    }
                    $sql .= ' ORDER BY id ASC';
                    $ids = $this->getEM()->getConnection()->fetchFirstColumn($sql, $params, $types);
                } else {
                    // instrumentation only: time the stale-select query to rule it out as a bottleneck during a buildup
                    $selectStart = microtime(true);
                    $stale = $this->getEM()->getRepository(Package::class)->getStalePackagesForDumpingV2($workerId, $numWorkers, $this->dumpWindow->since($workerId));
                    $this->statsd->timing('packagist.metadata_dump.select_time', round((microtime(true) - $selectStart) * 1000, 4), ['worker' => (string) $workerId]);
                    if (\count($stale) > 2000) {
                        $this->logger->emergency('Huge backlog in packages to be dumped is abnormal', ['count' => \count($stale), 'worker' => (string) $workerId]);
                        $dropped = \array_slice($stale, 2000, null, true);
                        $stale = \array_slice($stale, 0, 2000, true);
                    }
                    $ids = array_keys($stale);
                }
                $this->statsd->gauge('packagist.metadata_dump_queue', \count($ids), ['worker' => (string) $workerId]);

                $result = new V2DumpResult(V2DumpOutcome::Complete, []);
                if ($ids || $force) {
                    ini_set('memory_limit', -1);
                    gc_enable();

                    $ids = array_map('intval', $ids);

                    $result = $this->dumper->dump($ids, $force, $verbose, $workerId);

                    $this->logger->reset();
                }

                if (!$force) {
                    $pending = $dropped + array_intersect_key($stale, array_flip($result->leftStale));
                    $this->dumpWindow->record($workerId, V2DumpWindow::anchorFor($pending, $selectedAt));
                }

                if ($result->outcome === V2DumpOutcome::Aborted) {
                    break;
                }

                if ($signal !== null && $signal->isTriggered()) {
                    break;
                }

                if (!$force) {
                    // exit the loop whenever we approach the full minute to ensure it gets restarted promptly
                    if ($iterations < 20 && (int) date('s') > 55) {
                        break;
                    }
                    sleep(2);
                }
            }
        } finally {
            $this->locker->unlockCommand($lockName);
        }

        return Command::SUCCESS;
    }
}
