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
use App\Model\DownloadManager;
use App\Model\PackageManager;
use App\Package\RemoteIdMismatch;
use App\Package\RemoteIdMismatchResolver;
use App\Package\RemoteIdMismatchVerdict;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Predis\PredisException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'packagist:resolve-remote-id-mismatches', description: 'Reviews packages frozen for a remote id mismatch, and unfreezes those whose new repository can be trusted')]
class ResolveRemoteIdMismatchesCommand extends Command
{
    use DoctrineTrait;

    public function __construct(
        private ManagerRegistry $doctrine,
        private PackageManager $packageManager,
        private RemoteIdMismatchResolver $resolver,
        private DownloadManager $downloadManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('apply', null, InputOption::VALUE_NONE, 'Unfreeze the packages listed as adopted, without it the command only lists them'),
                new InputOption('package', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only review these packages'),
            ])
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool) $input->getOption('apply');
        $criteria = ['frozen' => PackageFreezeReason::RemoteIdMismatch];
        if ($names = $input->getOption('package')) {
            $criteria['name'] = $names;
        }
        $packages = $this->getEM()->getRepository(Package::class)->findBy($criteria, ['id' => 'ASC']);

        try {
            $downloads = $this->downloadManager->getPackagesDownloads(array_map(static fn (Package $package): int => $package->getId(), $packages));
        } catch (PredisException) {
            $downloads = [];
        }

        $table = new Table($output);
        $table->setHeaders(['Package', 'Downloads', 'Known id', 'Current id', 'Verdict', 'Details']);
        $counts = [];
        foreach ($packages as $package) {
            $knownRemoteId = (string) $package->getRemoteId();
            $current = null !== $package->getGitHubComponents() ? $this->resolver->fetchCurrentRepository($package) : false;
            if (\is_array($current)) {
                $mismatch = $this->resolver->resolve($package, $current['remoteId'], $current['ownerId']);
                $details = $mismatch->describe($knownRemoteId, $current['remoteId']);
            } elseif (null === $package->getGitHubComponents()) {
                $mismatch = new RemoteIdMismatch(RemoteIdMismatchVerdict::Unsupported);
                $details = 'Only GitHub repositories can be reviewed';
            } else {
                // the repository at the package URL itself is gone or unreachable, that is a different problem
                $mismatch = new RemoteIdMismatch(null === $current ? RemoteIdMismatchVerdict::Unsupported : RemoteIdMismatchVerdict::Unknown);
                $details = null === $current ? 'No GitHub repository found at '.$package->getRepository() : 'Could not look up '.$package->getRepository();
            }

            $verdict = $mismatch->verdict;
            $counts[$verdict->value] = ($counts[$verdict->value] ?? 0) + 1;
            $table->addRow([$package->getName(), $downloads[$package->getId()] ?? '?', $knownRemoteId, $current['remoteId'] ?? '-', $verdict->value.($verdict->adoptsNewId() ? ' (adopt'.($mismatch->notifyAdmins ? ', double-check' : '').')' : ''), $details]);

            if ($apply && $verdict->adoptsNewId() && \is_array($current)) {
                $this->packageManager->unfreeze($package, 'remote id mismatch review', $current['remoteId']);
            }
        }

        $table->render();
        ksort($counts);
        foreach ($counts as $verdict => $count) {
            $output->writeln($verdict.': '.$count);
        }
        if (!$apply) {
            $output->writeln('<comment>Dry run, pass --apply to unfreeze the packages marked (adopt)</comment>');
        }

        return Command::SUCCESS;
    }
}
