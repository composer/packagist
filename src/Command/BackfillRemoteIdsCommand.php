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
use App\Package\FoundRemoteRepository;
use App\Package\RemoteRepositoryLookup;
use App\Package\RemoteRepositoryLookupOutcome;
use App\Package\RemoteRepositoryRateLimitedException;
use App\Service\Scheduler;
use App\Util\DoctrineTrait;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'packagist:backfill-remote-ids', description: 'Looks up the repository and owner ids of packages, follows renamed repositories, and freezes packages whose repository is gone')]
class BackfillRemoteIdsCommand extends Command
{
    use DoctrineTrait;

    private const int BATCH_SIZE = 500;
    private const int MAX_RATE_LIMIT_WAIT = 3600;
    private const array OUTCOMES = ['stored', 'owner added', 'owner updated', 'up to date', 'gone', 'mismatch', 'unsupported', 'failed'];

    public function __construct(
        private readonly Connection $connection,
        private readonly ManagerRegistry $doctrine,
        private readonly RemoteRepositoryLookup $lookup,
        private readonly Scheduler $scheduler,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('from-id', null, InputOption::VALUE_REQUIRED, 'Start at this package id, to resume an interrupted run', '0'),
                new InputOption('all', null, InputOption::VALUE_NONE, 'Also check packages whose ids are known, for renamed repositories and transferred owners'),
                new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Look the repositories up without changing anything'),
            ])
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $fromId = $input->getOption('from-id');
        if (!is_numeric($fromId) || (int) $fromId < 0) {
            $output->writeln('<error>--from-id must be a package id</error>');

            return Command::INVALID;
        }
        $fromId = (int) $fromId;
        $dryRun = (bool) $input->getOption('dry-run');
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        // a remote id mismatch is resolved by admins, the stored ids are what they compare against
        $where = 'id >= :fromId AND (frozen IS NULL OR frozen != :mismatch) AND '
            .($input->getOption('all') ? '(remoteOwnerId IS NULL OR remoteOwnerId != :gone)' : 'remoteOwnerId IS NULL');
        $params = ['fromId' => $fromId, 'mismatch' => PackageFreezeReason::RemoteIdMismatch->value, 'gone' => Package::REMOTE_OWNER_GONE];
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM package WHERE '.$where, $params);
        if (0 === $total) {
            $errorOutput->writeln('Nothing to do');

            return Command::SUCCESS;
        }

        $progress = new ProgressBar($errorOutput, $total);
        $progress->setFormat('%current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %message%');
        $progress->setMessage('starting');
        $progress->start();

        $counts = array_fill_keys([...self::OUTCOMES, 'url updated', 'frozen as gone'], 0);
        $lastId = null;
        $mismatches = [];
        while (true) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, name, repository, remoteId, remoteOwnerId, frozen FROM package WHERE '.$where.' ORDER BY id LIMIT '.self::BATCH_SIZE,
                $params,
            );
            if ([] === $rows) {
                break;
            }

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $progress->setMessage('id '.$id.' '.$row['name']);

                try {
                    $result = $this->lookUp((string) $row['repository'], $progress, $errorOutput);
                } catch (RemoteRepositoryRateLimitedException $e) {
                    $progress->clear();
                    $errorOutput->writeln('<error>'.$e->getMessage().', resume with --from-id='.$id.'</error>');

                    return Command::FAILURE;
                }

                $outcome = $this->describe($row, $result);
                ++$counts[$outcome];
                if ('mismatch' === $outcome && $result instanceof FoundRemoteRepository) {
                    $mismatches[] = $row['name'].': known '.$row['remoteId'].', found '.$result->identity->remoteId;
                }

                $moveTo = $result instanceof FoundRemoteRepository && \in_array($outcome, ['stored', 'owner added', 'owner updated', 'up to date'], true) ? $result->movedTo : null;
                $freeze = RemoteRepositoryLookupOutcome::Gone === $result && null === $row['frozen'];
                $counts['url updated'] += (int) (null !== $moveTo);
                $counts['frozen as gone'] += (int) $freeze;

                if (!$dryRun) {
                    $this->storeIds($row, $result, $outcome);
                    if (null !== $moveTo || $freeze) {
                        $this->updatePackage($id, $moveTo, $freeze);
                    }
                }

                $lastId = $id;
                $progress->advance();
            }

            $params['fromId'] = $lastId + 1;
        }

        $progress->finish();
        $errorOutput->writeln('');
        $errorOutput->writeln('Done, the last package id was '.$lastId);

        foreach ($mismatches as $mismatch) {
            $output->writeln('Remote id mismatch, left for the next update to resolve: '.$mismatch);
        }
        foreach ($counts as $outcome => $count) {
            $output->writeln(($dryRun ? '[dry-run] ' : '').$outcome.': '.$count);
        }

        return Command::SUCCESS;
    }

    /**
     * @throws RemoteRepositoryRateLimitedException when the wait would be too long or of unknown length
     */
    private function lookUp(string $repositoryUrl, ProgressBar $progress, OutputInterface $errorOutput): FoundRemoteRepository|RemoteRepositoryLookupOutcome
    {
        while (true) {
            try {
                return $this->lookup->lookup($repositoryUrl);
            } catch (RemoteRepositoryRateLimitedException $e) {
                $wait = null !== $e->retryAt ? $e->retryAt->getTimestamp() - $this->clock->now()->getTimestamp() + 1 : null;
                if (null === $wait || $wait > self::MAX_RATE_LIMIT_WAIT) {
                    throw $e;
                }

                $progress->clear();
                $errorOutput->writeln('Rate limited by '.$e->host.', waiting '.max(1, $wait).'s');
                $progress->display();
                $this->clock->sleep(max(1, $wait));
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return value-of<self::OUTCOMES>
     */
    private function describe(array $row, FoundRemoteRepository|RemoteRepositoryLookupOutcome $result): string
    {
        if ($result instanceof RemoteRepositoryLookupOutcome) {
            return match ($result) {
                RemoteRepositoryLookupOutcome::Gone => 'gone',
                RemoteRepositoryLookupOutcome::Unsupported => 'unsupported',
                RemoteRepositoryLookupOutcome::Failed => 'failed',
            };
        }

        $identity = $result->identity;
        if (null === $row['remoteId']) {
            // the crawler saw the repository deleted, so whatever is at the URL now was re-created and must not become the baseline
            return PackageFreezeReason::Gone->value === $row['frozen'] ? 'gone' : 'stored';
        }
        if ($row['remoteId'] !== $identity->remoteId) {
            return 'mismatch';
        }
        if (null === $identity->ownerId) {
            return null === $row['remoteOwnerId'] ? 'failed' : 'up to date';
        }
        if (null === $row['remoteOwnerId']) {
            return 'owner added';
        }

        return $row['remoteOwnerId'] === $identity->ownerId ? 'up to date' : 'owner updated';
    }

    /**
     * The conditions keep what a concurrent update stored, and never resurrect a repository marked gone
     *
     * @param array<string, mixed> $row
     */
    private function storeIds(array $row, FoundRemoteRepository|RemoteRepositoryLookupOutcome $result, string $outcome): void
    {
        $identity = $result instanceof FoundRemoteRepository ? $result->identity : null;
        match ($outcome) {
            'stored' => $this->connection->executeStatement(
                'UPDATE package SET remoteId = :remoteId, remoteOwnerId = :ownerId WHERE id = :id AND remoteId IS NULL AND remoteOwnerId IS NULL',
                ['id' => $row['id'], 'remoteId' => $identity?->remoteId, 'ownerId' => $identity?->ownerId],
            ),
            'owner added', 'owner updated' => $this->connection->executeStatement(
                'UPDATE package SET remoteOwnerId = :ownerId WHERE id = :id AND remoteId = :remoteId AND remoteOwnerId <=> :knownOwnerId',
                ['id' => $row['id'], 'remoteId' => $identity?->remoteId, 'ownerId' => $identity?->ownerId, 'knownOwnerId' => $row['remoteOwnerId']],
            ),
            'gone' => $this->connection->executeStatement(
                'UPDATE package SET remoteOwnerId = :gone WHERE id = :id AND remoteOwnerId IS NULL',
                ['id' => $row['id'], 'gone' => Package::REMOTE_OWNER_GONE],
            ),
            default => null,
        };
    }

    /**
     * Goes through the entity so the URL change and the freeze are audited like any other
     */
    private function updatePackage(int $id, ?string $moveTo, bool $freeze): void
    {
        $em = $this->getEM();
        $package = $em->find(Package::class, $id);
        if (null === $package) {
            return;
        }

        if (null !== $moveTo) {
            $package->moveRepositoryTo($moveTo);
        }
        if ($freeze && !$package->isFrozen()) {
            $package->freeze(PackageFreezeReason::Gone, 'The repository host reported it missing while backfilling remote ids');
        }
        $em->flush();

        if (null !== $moveTo && !$package->isFrozen()) {
            // rewrites the source and dist URLs of every version
            $this->scheduler->scheduleUpdate($package, 'backfill remote ids', updateSourceDistUrl: true, forceDump: true);
        }
        $em->clear();
    }
}
