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

namespace App\Service;

use App\Entity\AuditRecord;
use App\Entity\AuditRecordRepository;
use App\Entity\PackageTransparencyLog;
use App\Entity\PackageTransparencyLogQueue;
use App\Entity\PackageTransparencyLogQueueRepository;
use App\Entity\PackageTransparencyLogRepository;
use App\Entity\PackageTransparencyLogSearchRepository;
use App\Log\TransparencyLogEventType;
use App\Log\TransparencyLogScrubber;
use DataDog\DogStatsd as StatsDClient;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Seld\Signal\SignalHandler;
use Symfony\Component\Uid\Ulid;

/**
 * Projects package-relevant audit_log rows into the public package_transparency_log, scrubbing PII
 * and assigning a gapless leaf index.
 *
 * {@see \App\Entity\PackageTransparencyLogQueue}: a queue row is written in the same
 * transaction as the audit_log row and deleted in the same transaction as the entries projected from
 * it. Old records need an explicit seed ({@see \App\Command\SeedTransparencyLogQueueCommand}).
 *
 * audit_log.id is a ULID created with the record, not when it commits, so a record can commit after
 * newer ones were already projected. It is still queued then, and gets the next leaf index instead
 * of one in between: leafIndex is the order rows were inserted, not the order the events happened.
 * The safety lag only makes this less likely, {@see self::logIfAppendedOutOfOrder()} reports it.
 */
class TransparencyLogProjector
{
    use \App\Util\DoctrineTrait;

    private const int BATCH_SIZE = 500;

    /**
     * A failing record stays queued and is retried next run, so we log it and move on. This many in
     * a row means something bigger is broken, not one bad record, so stop.
     */
    private const int MAX_CONSECUTIVE_FAILURES = 10;

    public function __construct(
        private ManagerRegistry $doctrine,
        private TransparencyLogScrubber $scrubber,
        private AuditRecordRepository $auditRecordRepository,
        private PackageTransparencyLogRepository $transparencyLogRepository,
        private PackageTransparencyLogSearchRepository $transparencyLogSearchRepository,
        private PackageTransparencyLogQueueRepository $queueRepository,
        private LoggerInterface $logger,
        private StatsDClient $statsd,
    ) {
    }

    /**
     * Projects every queued audit record older than the safety-lag window.
     *
     * @param int                                                   $minEventAgeSeconds         safety-lag window in seconds (records younger than this stay queued for a later run)
     * @param SignalHandler|null                                    $signal                     checked between records for graceful shutdown
     * @param (callable(int $projected, int $leafIndex): void)|null $onProgress                 called after each non-empty batch
     * @param bool                                                  $suppressOutOfOrderLogging  turns off {@see self::logIfAppendedOutOfOrder()} for runs where appending out of order is expected, such as a backfill
     *
     * @return int the number of transparency-log rows created
     */
    public function project(int $minEventAgeSeconds, ?SignalHandler $signal = null, ?callable $onProgress = null, bool $suppressOutOfOrderLogging = false): int
    {
        try {
            $projected = $this->projectPending($minEventAgeSeconds, $signal, $onProgress, $suppressOutOfOrderLogging);
            // A run counts as "completed" even if some records failed, since failed records stay in
            // the queue for a later run. The increasing age of the oldest queued record will show
            // when the log falls behind.
            $this->statsd->increment('packagist.transparency_log.projector.run', tags: ['status' => 'completed']);

            return $projected;
        } catch (\Throwable $e) {
            $this->statsd->increment('packagist.transparency_log.projector.run', tags: ['status' => 'failed']);

            throw $e;
        } finally {
            $this->reportOldestQueuedAge();
        }
    }

    /**
     * Sends the age of the oldest queued record. A failed run sends it too, because a failed run is
     * when the queue grows.
     *
     * The age comes from the audit record's ULID, which is when the event happened, not when it was
     * queued. So the gauge is also high when:
     * - a seed queues old records. It drops again when the projector has projected them.
     * - one record keeps failing. The gauge then shows that record's age, which grows with every
     *   run, so a later stall does not show on the gauge until the record is projected or removed.
     */
    private function reportOldestQueuedAge(): void
    {
        try {
            $this->statsd->gauge('packagist.transparency_log.queue.oldest_age', $this->getOldestQueuedAgeSeconds());
        } catch (\Doctrine\DBAL\Exception $e) {
            // The read can fail, for example when the database is down. Throwing here would hide why
            // a run failed, or fail a good run.
            $this->logger->warning('Could not read the age of the oldest queued transparency log record', ['exception' => $e]);
        }
    }

    /**
     * @param (callable(int $projected, int $leafIndex): void)|null $onProgress
     */
    private function projectPending(int $minEventAgeSeconds, ?SignalHandler $signal, ?callable $onProgress, bool $suppressOutOfOrderLogging): int
    {
        $cutoff = (new \DateTimeImmutable())->modify(\sprintf('-%d seconds', $minEventAgeSeconds));
        $em = $this->getEM();

        $leafIndex = $this->transparencyLogRepository->getMaxLeafIndex();
        // Only used for logging. Read once, since within a run we project in ascending ULID order.
        $highestProjected = $this->transparencyLogRepository->getHighestProjectedSourceId();
        $projected = 0;
        $failures = 0;
        $after = null;

        // Each record is committed on its own, so a run that fails has still added entries.
        try {
            do {
                $pending = $this->queueRepository->fetchPending($after, $cutoff, self::BATCH_SIZE);
                $records = $this->auditRecordRepository->getRecordsByIds(array_map(static fn (PackageTransparencyLogQueue $queued): Ulid => $queued->auditLogId, $pending));

                foreach ($pending as $queued) {
                    if ($signal?->isTriggered()) {
                        break;
                    }

                    $id = $after = $queued->auditLogId;

                    $record = $records[(string) $id] ?? null;
                    if ($record === null) {
                        // Only possible if someone deleted the record from the audit log.
                        $this->logger->error('Transparency log queue references a missing audit record, dropping it', ['auditLogId' => (string) $id]);
                        $this->queueRepository->dequeue($id);

                        continue;
                    }

                    // Too fresh: stays queued for a later run, it is never dropped. fetchPending() only
                    // bounds by millisecond, this is the exact check.
                    if ($record->datetime > $cutoff) {
                        continue;
                    }

                    try {
                        $inserted = $this->projectAndDequeue($record, $queued->targets, $leafIndex);
                        $failures = 0;
                    } catch (\Throwable $e) {
                        // The queue row stays, so this is retried next run. The order is not guaranteed
                        // anyway, so one bad record must not block the ones behind it.
                        $this->logger->error('Failed to project an audit record into the transparency log', ['auditLogId' => (string) $id, 'exception' => $e]);
                        $this->statsd->increment('packagist.transparency_log.projector.audit_records_failed');
                        if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
                            throw $e;
                        }

                        continue;
                    }

                    if ($inserted > 0 && !$suppressOutOfOrderLogging) {
                        $this->logIfAppendedOutOfOrder($record, $highestProjected, $minEventAgeSeconds, $leafIndex + 1);
                    }

                    // each inserted row consumes exactly one leaf index
                    $leafIndex += $inserted;
                    $projected += $inserted;
                }

                $em->clear();

                if ($onProgress !== null && $pending !== []) {
                    $onProgress($projected, $leafIndex);
                }

                if ($signal?->isTriggered()) {
                    break;
                }
            } while (\count($pending) === self::BATCH_SIZE);
        } finally {
            $this->statsd->increment('packagist.transparency_log.projector.log_entries_projected', value: $projected);
        }

        return $projected;
    }

    private function getOldestQueuedAgeSeconds(): int
    {
        $oldest = $this->queueRepository->getOldestQueuedId();
        if ($oldest === null) {
            return 0;
        }

        return max(0, time() - $oldest->getDateTime()->getTimestamp());
    }

    /**
     * Projects one record and dequeues it in one transaction: either every target package gets its
     * entry and the record is dequeued, or nothing happens and it stays queued.
     *
     * @param list<array{id: int, vendor: string|null, name: string}>|null $queuedTargets
     */
    private function projectAndDequeue(AuditRecord $record, ?array $queuedTargets, int $leafIndex): int
    {
        $connection = $this->getEM()->getConnection();
        $connection->beginTransaction();

        try {
            $inserted = $this->projectRecord($record, $queuedTargets, $leafIndex);
            $this->queueRepository->dequeue($record->id);
            $connection->commit();

            return $inserted;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Projects one record to its target package(s) and returns how many rows it wrote, which is how
     * many leaf indices it used. 0 is not a failure: the caller dequeues an out-of-scope record, or
     * an account event of a user who maintained nothing, because neither can ever be projected.
     *
     * @param list<array{id: int, vendor: string|null, name: string}>|null $queuedTargets
     */
    private function projectRecord(AuditRecord $record, ?array $queuedTargets, int $leafIndex): int
    {
        $type = TransparencyLogEventType::fromAuditLogEventType($record->type);
        if ($type === null) {
            // Only reachable from a seed that named a type we do not project.
            return 0;
        }

        $targets = $this->resolveTargets($record, $type, $queuedTargets);
        if ($targets === []) {
            return 0;
        }

        $scrubbedAttributes = $this->scrubber->scrub($record->type, $record->attributes);

        return $this->insertTargets($record, $type, $targets, $scrubbedAttributes, $leafIndex);
    }

    /**
     * The packages a record is written to. A package-native event uses its own package, an account
     * event the packages the user maintained when it was enqueued ({@see PackageTransparencyLogQueue::$targets}).
     *
     * @param list<array{id: int, vendor: string|null, name: string}>|null $queuedTargets
     *
     * @return list<array{id: int, vendor: string|null, name: string}>
     */
    private function resolveTargets(AuditRecord $record, TransparencyLogEventType $type, ?array $queuedTargets): array
    {
        if ($type->fansOutToMaintainedPackages()) {
            return $queuedTargets ?? [];
        }

        $missingPackageData = $this->findMissingPackageData($record);
        if ($missingPackageData !== null) {
            $this->logger->error('Refusing to project a package-native audit record with '.$missingPackageData, [
                'auditLogId' => (string) $record->id,
                'type' => $record->type->value,
            ]);

            return [];
        }

        \assert($record->packageId !== null && \is_string($record->attributes['name']));

        return [['id' => $record->packageId, 'vendor' => $record->vendor, 'name' => $record->attributes['name']]];
    }

    /**
     * A package-native record is written to its own package, so it needs the package id and name.
     * Returns which one is missing, or null when the record has both.
     */
    private function findMissingPackageData(AuditRecord $record): ?string
    {
        // packageId must not be null: MySQL treats NULLs as distinct, so (sourceAuditLogId, NULL)
        // would not clash in source_package_uniq and a retry could append a second leaf for the
        // same event.
        if ($record->packageId === null) {
            return 'no package';
        }

        $name = $record->attributes['name'] ?? null;
        if (!\is_string($name) || $name === '') {
            return 'no package name';
        }

        return null;
    }

    /**
     * Why a record cannot be projected, or null when it can. Runs the checks of
     * {@see self::projectRecord()} without writing anything, so the seed dry run reports the records
     * that would fail before they are queued.
     */
    public function validate(AuditRecord $record): ?string
    {
        $type = TransparencyLogEventType::fromAuditLogEventType($record->type);
        if ($type === null) {
            return 'type is not projected';
        }

        if (!$type->fansOutToMaintainedPackages()) {
            $missing = $this->findMissingPackageData($record);
            if ($missing !== null) {
                return $missing;
            }
        }

        try {
            $this->scrubber->scrub($record->type, $record->attributes);
        } catch (\UnexpectedValueException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Inserts one entry per target with consecutive leaf indices, all in one flush
     * ({@see PackageTransparencyLogRepository::appendProjectedEntries()}). The caller rolls back on
     * failure, so those indices are free again for the next record and no numbers are skipped.
     *
     * @param list<array{id: int, vendor: string|null, name: string}> $targets
     * @param array<string, mixed>                                    $scrubbedAttributes
     *
     * @return int rows inserted
     */
    private function insertTargets(AuditRecord $record, TransparencyLogEventType $type, array $targets, array $scrubbedAttributes, int $leafIndex): int
    {
        $entries = [];
        foreach ($targets as $offset => $target) {
            $entries[] = PackageTransparencyLog::project(
                $record,
                $type,
                $leafIndex + $offset + 1,
                $scrubbedAttributes,
                $target['id'],
                $target['vendor'],
                $target['name'],
            );
        }

        $this->transparencyLogRepository->appendProjectedEntries($entries);
        // same transaction, so every published entry can be found by person
        $this->transparencyLogSearchRepository->index($entries);

        return \count($entries);
    }

    /**
     * Warns when the record just appended is older than the newest one already in the log. The gap
     * between the two ULIDs says how late it was, and how long the safety lag would have to be.
     */
    private function logIfAppendedOutOfOrder(AuditRecord $record, ?Ulid $highestProjected, int $minEventAgeSeconds, int $leafIndex): void
    {
        if ($highestProjected === null || $record->id->compare($highestProjected) >= 0) {
            return;
        }

        $behind = (float) $highestProjected->getDateTime()->format('U.u') - (float) $record->id->getDateTime()->format('U.u');

        $this->logger->warning('Late-arriving audit record appended at the tip of the transparency log', [
            'auditLogId' => (string) $record->id,
            'type' => $record->type->value,
            'behindNewestProjectedSeconds' => round($behind, 3),
            'safetyLagSeconds' => $minEventAgeSeconds,
            'leafIndex' => $leafIndex,
        ]);
    }
}
