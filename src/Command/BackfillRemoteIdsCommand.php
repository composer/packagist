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
use App\Package\RemoteRepositoryIdentity;
use App\Package\RemoteRepositoryLookup;
use App\Package\RemoteRepositoryLookupOutcome;
use App\Package\RemoteRepositoryRateLimitedException;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'packagist:backfill-remote-ids', description: 'Looks up the repository and owner ids of packages that miss them, and marks deleted repositories so they cannot be re-created unnoticed')]
class BackfillRemoteIdsCommand extends Command
{
    private const int BATCH_SIZE = 500;
    private const int MAX_RATE_LIMIT_WAIT = 3600;

    public function __construct(
        private readonly Connection $connection,
        private readonly RemoteRepositoryLookup $lookup,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('from-id', null, InputOption::VALUE_REQUIRED, 'Start at this package id, to resume an interrupted run', '0'),
                new InputOption('dry-run', null, InputOption::VALUE_NONE, 'Look the repositories up without storing anything'),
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
        $where = 'remoteOwnerId IS NULL AND id >= :fromId AND (frozen IS NULL OR frozen != :mismatch)';
        $params = ['fromId' => $fromId, 'mismatch' => PackageFreezeReason::RemoteIdMismatch->value];
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM package WHERE '.$where, $params);

        $progress = new ProgressBar($errorOutput, $total);
        $progress->setFormat('%current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %message%');
        $progress->setMessage('starting');
        $progress->start();

        $counts = array_fill_keys(['stored', 'owner added', 'marked gone', 'mismatch', 'unsupported', 'failed'], 0);
        $lastId = null;
        $mismatches = [];
        while (true) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, name, repository, remoteId, frozen FROM package WHERE '.$where.' ORDER BY id LIMIT '.self::BATCH_SIZE,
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

                $outcome = $dryRun ? $this->describe($row, $result) : $this->store($row, $result);
                ++$counts[$outcome];
                if ('mismatch' === $outcome && $result instanceof RemoteRepositoryIdentity) {
                    $mismatches[] = $row['name'].': known '.$row['remoteId'].', found '.$result->remoteId;
                }

                $lastId = $id;
                $progress->advance();
            }

            $params['fromId'] = $lastId + 1;
        }

        $progress->finish();
        $errorOutput->writeln('');
        $errorOutput->writeln(null !== $lastId ? 'Done, the last package id was '.$lastId : 'Nothing to do');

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
    private function lookUp(string $repositoryUrl, ProgressBar $progress, OutputInterface $errorOutput): RemoteRepositoryIdentity|RemoteRepositoryLookupOutcome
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
     */
    private function store(array $row, RemoteRepositoryIdentity|RemoteRepositoryLookupOutcome $result): string
    {
        $outcome = $this->describe($row, $result);
        // the conditions keep a concurrent update's ids, and never resurrect a repository marked gone
        match ($outcome) {
            'stored' => $this->connection->executeStatement(
                'UPDATE package SET remoteId = :remoteId, remoteOwnerId = :ownerId WHERE id = :id AND remoteId IS NULL AND remoteOwnerId IS NULL',
                ['id' => $row['id'], 'remoteId' => $result->remoteId ?? null, 'ownerId' => $result->ownerId ?? null],
            ),
            'owner added' => $this->connection->executeStatement(
                'UPDATE package SET remoteOwnerId = :ownerId WHERE id = :id AND remoteId = :remoteId AND remoteOwnerId IS NULL',
                ['id' => $row['id'], 'remoteId' => $result->remoteId ?? null, 'ownerId' => $result->ownerId ?? null],
            ),
            'marked gone' => $this->connection->executeStatement(
                'UPDATE package SET remoteOwnerId = :gone WHERE id = :id AND remoteOwnerId IS NULL',
                ['id' => $row['id'], 'gone' => Package::REMOTE_OWNER_GONE],
            ),
            default => null,
        };

        return $outcome;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return 'stored'|'owner added'|'marked gone'|'mismatch'|'unsupported'|'failed'
     */
    private function describe(array $row, RemoteRepositoryIdentity|RemoteRepositoryLookupOutcome $result): string
    {
        if ($result instanceof RemoteRepositoryLookupOutcome) {
            return match ($result) {
                RemoteRepositoryLookupOutcome::Gone => 'marked gone',
                RemoteRepositoryLookupOutcome::Unsupported => 'unsupported',
                RemoteRepositoryLookupOutcome::Failed => 'failed',
            };
        }

        if (null === $row['remoteId']) {
            // the crawler saw the repository deleted, so whatever is at the URL now was re-created and must not become the baseline
            return PackageFreezeReason::Gone->value === $row['frozen'] ? 'marked gone' : 'stored';
        }
        if ($row['remoteId'] !== $result->remoteId) {
            return 'mismatch';
        }

        // the host did not name an owner, nothing to add
        return null !== $result->ownerId ? 'owner added' : 'failed';
    }
}
