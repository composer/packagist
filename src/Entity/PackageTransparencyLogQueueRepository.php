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

namespace App\Entity;

use App\Log\TransparencyLogEventType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\NilUlid;
use Symfony\Component\Uid\Ulid;

/**
 * @extends ServiceEntityRepository<PackageTransparencyLogQueue>
 */
class PackageTransparencyLogQueueRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PackageTransparencyLogQueue::class);
    }

    /**
     * Marks a record as pending projection, in the same transaction as the audit_log row, so a
     * record is never committed without a queue row. Idempotent via INSERT IGNORE.
     *
     * Only projectable types are enqueued. Making a type projectable later does not queue its old
     * records, those need a seed ({@see \App\Command\SeedTransparencyLogQueueCommand}).
     */
    public function enqueue(AuditRecord $record): void
    {
        $type = TransparencyLogEventType::fromAuditLogEventType($record->type);
        if ($type === null) {
            return;
        }

        $targets = null;
        if ($type->fansOutToMaintainedPackages()) {
            $packageRepository = $this->getEntityManager()->getRepository(Package::class);
            \assert($packageRepository instanceof PackageRepository);
            $targets = $record->userId !== null ? $packageRepository->getPackageRefsByMaintainer($record->userId) : [];
        }

        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT IGNORE INTO package_transparency_log_queue (auditLogId, targets) VALUES (?, ?)',
            [$record->id->toBinary(), $targets !== null ? json_encode($targets, \JSON_THROW_ON_ERROR) : null],
        );
    }

    /**
     * Removes a projected record from the queue. The caller must do this in the same transaction as
     * the entries projected from it.
     */
    public function dequeue(Ulid $auditLogId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM package_transparency_log_queue WHERE auditLogId = ?',
            [$auditLogId->toBinary()],
        );
    }

    /**
     * The oldest pending queue rows after $after and created no later than $cutoff, in ULID order so
     * leaf assignment is deterministic.
     *
     * $after is only a cursor within one run and is never stored. Without it a record that stays
     * pending (one that threw) would come first in every batch.
     *
     * A ULID starts with its creation time, so the newest records, which are too fresh to project,
     * are never fetched. The bound has millisecond precision and includes all of $cutoff's
     * millisecond, so the caller must still compare the record's datetime with $cutoff.
     *
     * @return list<PackageTransparencyLogQueue>
     */
    public function fetchPending(?Ulid $after, \DateTimeImmutable $cutoff, int $limit): array
    {
        // the 48-bit millisecond timestamp, then the highest possible random part
        $createdUpTo = Ulid::fromBinary(substr(pack('J', (int) $cutoff->format('Uv')), 2).str_repeat("\xFF", 10));

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('q')
            ->from(PackageTransparencyLogQueue::class, 'q')
            ->where('q.auditLogId > :after')
            ->andWhere('q.auditLogId <= :createdUpTo')
            ->setParameter('after', $after ?? new NilUlid(), UlidType::NAME)
            ->setParameter('createdUpTo', $createdUpTo, UlidType::NAME)
            ->orderBy('q.auditLogId', \SortDirection::Ascending)
            ->setMaxResults($limit);

        /** @var list<PackageTransparencyLogQueue> */
        return $qb->getQuery()->getResult();
    }

    public function getOldestQueuedId(): ?Ulid
    {
        $oldest = $this->getEntityManager()->getConnection()->fetchOne('SELECT MIN(auditLogId) FROM package_transparency_log_queue');

        return \is_string($oldest) ? Ulid::fromBinary($oldest) : null;
    }

    /**
     * Audit ids of the given types after $after with neither a package_transparency_log entry nor a
     * queue row, for the backfill seed. Paged so seeding does not keep one long transaction open.
     *
     * Skips records with no packageId: the projector dequeues them without writing an entry, so
     * they would otherwise be seeded again by every run.
     *
     * @param list<string> $types
     *
     * @return list<Ulid>
     */
    public function fetchSeedableIds(array $types, Ulid $after, int $limit): array
    {
        if ($types === []) {
            return [];
        }

        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('a.id')
            ->from(AuditRecord::class, 'a')
            ->where('a.type IN (:types)')
            ->andWhere('a.id > :after')
            ->andWhere('a.packageId IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT p.id FROM '.PackageTransparencyLog::class.' p WHERE p.sourceAuditLogId = a.id)')
            ->andWhere('NOT EXISTS (SELECT q.auditLogId FROM '.PackageTransparencyLogQueue::class.' q WHERE q.auditLogId = a.id)')
            ->setParameter('types', $types)
            ->setParameter('after', $after, UlidType::NAME)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->setMaxResults($limit);

        /** @var list<array{id: Ulid}> $rows */
        $rows = $qb->getQuery()->getResult();

        return array_map(static fn (array $row): Ulid => $row['id'], $rows);
    }

    /**
     * Marks a batch of audit ids as pending, for seeding. Skips the type filter in
     * {@see self::enqueue()} because the caller already chose the types. Stores no targets, so only
     * package-native types can be seeded.
     *
     * @param non-empty-list<Ulid> $auditLogIds
     *
     * @return int rows actually enqueued
     */
    public function enqueueIds(array $auditLogIds): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT IGNORE INTO package_transparency_log_queue (auditLogId) VALUES '
                .implode(', ', array_fill(0, \count($auditLogIds), '(?)')),
            array_map(static fn (Ulid $id): string => $id->toBinary(), $auditLogIds),
        );
    }
}
