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

use App\Entity\AuditRecord;
use App\Entity\Package;
use App\Log\AuditLogEventType;
use App\Util\DoctrineTrait;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'packagist:record-remote-ids', description: 'Records the current repository and owner ids of every package in its audit and transparency logs, as a starting point for later id changes')]
class RecordRemoteIdsCommand extends Command
{
    use DoctrineTrait;

    private const int BATCH_SIZE = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly ManagerRegistry $doctrine,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('from-id', null, InputOption::VALUE_REQUIRED, 'Start at this package id, to resume an interrupted run', '0'),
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
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $loggedIds = $this->getLatestLoggedIds();

        $where = '(remoteId IS NOT NULL OR remoteOwnerId IS NOT NULL) AND id > :lastId';
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM package WHERE '.$where, ['lastId' => (int) $fromId - 1]);
        if (0 === $total) {
            $errorOutput->writeln('Nothing to do');

            return Command::SUCCESS;
        }

        $progress = new ProgressBar($errorOutput, $total);
        $progress->setFormat('%current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %message%');
        $progress->setMessage('starting');
        $progress->start();

        $em = $this->getEM();
        $auditRecords = $em->getRepository(AuditRecord::class);
        $lastId = (int) $fromId - 1;
        $counts = ['recorded' => 0, 'already recorded' => 0];
        while (true) {
            $ids = array_map(intval(...), $this->connection->fetchFirstColumn(
                'SELECT id FROM package WHERE '.$where.' ORDER BY id LIMIT '.self::BATCH_SIZE,
                ['lastId' => $lastId],
            ));
            if ([] === $ids) {
                break;
            }

            $packages = $em->getRepository(Package::class)->findBy(['id' => $ids], ['id' => 'ASC']);
            foreach ($packages as $package) {
                $progress->setMessage('id '.$package->getId().' '.$package->getName());
                if (($loggedIds[$package->getId()] ?? null) === [$package->getRemoteId(), $package->remoteOwnerId]) {
                    ++$counts['already recorded'];
                } else {
                    $auditRecords->insert(AuditRecord::remoteIdsRecorded($package));
                    ++$counts['recorded'];
                }
                $progress->advance();
            }

            $lastId = end($ids);
            $em->clear();
        }

        $progress->finish();
        $errorOutput->writeln('');
        $errorOutput->writeln('Done, the last package id was '.$lastId);
        foreach ($counts as $outcome => $count) {
            $output->writeln($outcome.': '.$count);
        }

        return Command::SUCCESS;
    }

    /**
     * The ids each package was last logged with. Ids filled in with SQL (the remote id backfill) are not logged,
     * so they show up as a difference with the package's current ids.
     *
     * @return array<int, array{string|null, string|null}>
     */
    private function getLatestLoggedIds(): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT packageId, type, JSON_EXTRACT(attributes, \'$.remote_id\') AS remoteId, JSON_EXTRACT(attributes, \'$.remote_owner_id\') AS ownerId,
                JSON_EXTRACT(attributes, \'$.remote_id_to\') AS remoteIdTo, JSON_EXTRACT(attributes, \'$.remote_owner_id_to\') AS ownerIdTo
            FROM audit_log
            WHERE packageId IS NOT NULL AND (type IN (:recorded, :changed) OR (type = :created AND JSON_CONTAINS_PATH(attributes, \'one\', \'$.remote_id\')))
            ORDER BY id',
            [
                'recorded' => AuditLogEventType::RemoteIdsRecorded->value,
                'changed' => AuditLogEventType::RemoteIdChanged->value,
                'created' => AuditLogEventType::PackageCreated->value,
            ],
        );

        $decode = static function (mixed $json): ?string {
            $value = null === $json ? null : json_decode((string) $json, flags: \JSON_THROW_ON_ERROR);

            return \is_scalar($value) ? (string) $value : null;
        };
        $logged = [];
        foreach ($rows->iterateAssociative() as $row) {
            $changed = AuditLogEventType::RemoteIdChanged->value === $row['type'];
            $logged[(int) $row['packageId']] = [
                $decode($changed ? $row['remoteIdTo'] : $row['remoteId']),
                $decode($changed ? $row['ownerIdTo'] : $row['ownerId']),
            ];
        }

        return $logged;
    }
}
