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

namespace App\Tests\Service;

use App\Audit\UserRegistrationMethod;
use App\Entity\AuditRecord;
use App\Entity\AuditRecordRepository;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\PackageTransparencyLog;
use App\Entity\PackageTransparencyLogQueueRepository;
use App\Entity\PackageTransparencyLogRepository;
use App\Entity\PackageTransparencyLogSearchRepository;
use App\Entity\WebAuthnCredential;
use App\Log\AuditLogEventType;
use App\Log\TransparencyLogEventType;
use App\Log\TransparencyLogScrubber;
use App\Service\TransparencyLogProjector;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Graze\DogStatsD\Client as StatsDClient;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

class TransparencyLogProjectorTest extends IntegrationTestCase
{
    public function testProjectsPackageNativeEventAndReturnsCreatedCount(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $package = self::createPackage('svc/one', 'https://github.com/svc/one');
        $em->persist($package);
        $em->flush();
        $packageId = $package->getId();

        $created = self::getService(TransparencyLogProjector::class)->project(0);

        // The return value equals the number of rows actually written this run.
        $total = (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log');
        self::assertSame($total, $created);
        self::assertSame(1, (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM package_transparency_log WHERE type = 'package_created' AND packageId = ?",
            [$packageId],
        ));
        self::assertSame('svc/one', $conn->fetchOne(
            "SELECT packageName FROM package_transparency_log WHERE type = 'package_created' AND packageId = ?",
            [$packageId],
        ));
    }

    #[TestWith([null])]
    #[TestWith([AuditLogEventType::WebAuthnCredentialAdded])]
    #[TestWith([AuditLogEventType::WebAuthnCredentialDeleted])]
    #[TestWith([AuditLogEventType::WebAuthnCredentialRenamed])]
    public function testProjectsAccountSecurityChangesToMaintainedPackages(?AuditLogEventType $eventType): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $user = self::createUser('svcmaint', 'svcmaint@example.org');
        $em->persist($user);
        $em->flush();

        $p1 = self::createPackage('svc/one', 'https://github.com/svc/one', null, [$user]);
        $p2 = self::createPackage('svc/two', 'https://github.com/svc/two', null, [$user]);
        $em->persist($p1);
        $em->persist($p2);
        $em->flush();

        $credential = new WebAuthnCredential($user, CredentialRecord::create(
            'credential-id', 'public-key', [], 'none', EmptyTrustPath::create(), Uuid::v4(), 'public-key', 'user-handle', 0,
        ));
        $record = $eventType !== null
            ? AuditRecord::webAuthnCredentialChanged($credential, $eventType, previousName: $eventType === AuditLogEventType::WebAuthnCredentialRenamed ? 'Previous name' : null)
            : AuditRecord::totpAuthenticationDeactivated($user, $user, 'x');
        $em->getRepository(AuditRecord::class)->insert($record);
        $type = $record->type->value;

        if ($eventType === AuditLogEventType::WebAuthnCredentialRenamed) {
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue WHERE auditLogId = ?', [$record->id->toBinary()]));
        }

        $created = self::getService(TransparencyLogProjector::class)->project(0);

        $expectedPackages = $eventType === AuditLogEventType::WebAuthnCredentialRenamed ? [] : ['svc/one', 'svc/two'];
        self::assertSame(\count($expectedPackages), (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log WHERE type = ?', [$type]));
        // Return value accounts for the package-created rows and any projected account changes
        self::assertSame((int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log'), $created);

        self::assertSame($expectedPackages, $conn->fetchFirstColumn(
            'SELECT packageName FROM package_transparency_log WHERE type = ? ORDER BY packageName', [$type],
        ));
    }

    /**
     * An account takeover: the owner is replaced before the projector runs.
     */
    public function testAccountEventGoesToThePackagesMaintainedWhenItWasRecorded(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $owner = self::createUser('owner', 'owner@example.org');
        $attacker = self::createUser('attacker', 'attacker@example.org');
        $em->persist($owner);
        $em->persist($attacker);
        $em->flush();

        $package = self::createPackage('svc/taken-over', 'https://github.com/svc/taken-over', null, [$owner]);
        $em->persist($package);
        $em->flush();

        $em->getRepository(AuditRecord::class)->insert(AuditRecord::emailChanged($owner, $owner, 'owner@example.org'));

        $package->addMaintainer($attacker);
        $package->getMaintainers()->removeElement($owner);
        $later = self::createPackage('svc/later', 'https://github.com/svc/later', null, [$owner]);
        $em->persist($later);
        $em->flush();

        self::getService(TransparencyLogProjector::class)->project(0);

        self::assertSame(['svc/taken-over'], $conn->fetchFirstColumn(
            "SELECT packageName FROM package_transparency_log WHERE type = 'email_changed'",
        ));
    }

    /**
     * A lookup at projection time would find no targets here.
     */
    public function testAccountEventIsProjectedAfterItsUserAndPackageAreDeleted(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $user = self::createUser('deleted', 'deleted@example.org');
        $em->persist($user);
        $em->flush();

        $kept = self::createPackage('svc/kept', 'https://github.com/svc/kept', null, [$user]);
        $removed = self::createPackage('svc/removed', 'https://github.com/svc/removed', null, [$user]);
        $em->persist($kept);
        $em->persist($removed);
        $em->flush();
        $removedId = $removed->getId();

        $em->getRepository(AuditRecord::class)->insert(AuditRecord::passwordChanged($user, $user));

        $em->remove($removed);
        $em->remove($user);
        $em->flush();

        self::getService(TransparencyLogProjector::class)->project(0);

        self::assertSame(
            [['packageId' => $kept->getId(), 'vendor' => 'svc', 'packageName' => 'svc/kept'], ['packageId' => $removedId, 'vendor' => 'svc', 'packageName' => 'svc/removed']],
            array_map(
                static fn (array $row): array => ['packageId' => (int) $row['packageId'], 'vendor' => $row['vendor'], 'packageName' => $row['packageName']],
                $conn->fetchAllAssociative("SELECT packageId, vendor, packageName FROM package_transparency_log WHERE type = 'password_changed' ORDER BY packageId"),
            ),
        );
    }

    /**
     * A record should never be projected twice, so if one target of a fan-out already has an entry,
     * the whole record fails instead of skipping that target. It is rolled back, stays in the queue
     * and is logged as an error. The rest of the run carries on, and the leaf indices the record
     * would have used go to the next one.
     */
    public function testFanOutOntoAnAlreadyProjectedTargetFailsTheWholeRecord(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);
        $logRepository = self::getService(PackageTransparencyLogRepository::class);
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $user = self::createUser('svcdupe', 'svcdupe@example.org');
        $em->persist($user);
        $em->flush();

        $p1 = self::createPackage('svc/dupe-one', 'https://github.com/svc/dupe-one', null, [$user]);
        $p2 = self::createPackage('svc/dupe-two', 'https://github.com/svc/dupe-two', null, [$user]);
        $p3 = self::createPackage('svc/dupe-three', 'https://github.com/svc/dupe-three', null, [$user]);
        $em->persist($p1);
        $em->persist($p2);
        $em->persist($p3);
        $em->flush();

        $failingRecord = AuditRecord::totpAuthenticationDeactivated($user, $user, 'x');
        $em->getRepository(AuditRecord::class)->insert($failingRecord);

        // The middle target is already published, as a re-queued record would find it.
        $logRepository->appendProjectedEntries([PackageTransparencyLog::project(
            $failingRecord,
            TransparencyLogEventType::TotpAuthenticationDeactivated,
            $logRepository->getMaxLeafIndex() + 1,
            [],
            $p2->getId(),
            $p2->getVendor(),
            $p2->getName(),
        )]);

        // Newer than the failing record, so it is projected after the failed flush reset the
        // EntityManager, in the same run.
        $recordAfterFailure = AuditRecord::maintainerRemoved($p1, $user, $user);
        $em->getRepository(AuditRecord::class)->insert($recordAfterFailure);

        $created = $this->createProjectorLoggingTo($logger)->project(0);

        // The fan-out is written in one flush, which fails on the seeded target, so none of the
        // record's own entries survive: only the entry seeded above is left.
        self::assertSame(['svc/dupe-two'], $conn->fetchFirstColumn(
            "SELECT packageName FROM package_transparency_log WHERE type = 'totp_deactivated' ORDER BY packageName",
        ));

        // Still pending, so the next run retries it rather than losing the event.
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
        self::assertSame(1, (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM package_transparency_log_queue WHERE auditLogId = ?',
            [$failingRecord->id->toBinary()],
        ));

        $errors = array_values(array_filter(
            $logger->records,
            static fn (array $logged): bool => $logged['level'] === LogLevel::ERROR,
        ));
        self::assertCount(1, $errors);
        self::assertSame((string) $failingRecord->id, $errors[0]['context']['auditLogId']);

        // The record after the failure is still projected and dequeued.
        self::assertSame(1, (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM package_transparency_log WHERE sourceAuditLogId = ?',
            [$recordAfterFailure->id->toBinary()],
        ));

        // The three package_created records and the record after the failure are projected, and the
        // failed record consumed nothing, so the sequence has no hole where its entries would have been.
        self::assertSame(4, $created);
        $leafIndices = array_map(intval(...), $conn->fetchFirstColumn('SELECT leafIndex FROM package_transparency_log ORDER BY leafIndex'));
        self::assertSame(range(0, \count($leafIndices) - 1), $leafIndices);
    }

    /**
     * The failure the projection queue exists to fix. A record's ULID and datetime are both minted
     * when the AuditRecord is constructed, but the row is only committed at the end of its
     * transaction, so a record constructed early can land after a newer one was already projected.
     * It must still be projected, appended at the end of package_transparency_log.
     */
    public function testLateArrivingRecordIsProjectedAtTheTipOfTheLog(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);
        $projector = self::getService(TransparencyLogProjector::class);

        $user = self::createUser('latecomer', 'latecomer@example.org');
        $em->persist($user);
        $em->flush();

        $late = self::createPackage('svc/late', 'https://github.com/svc/late', null, [$user]);
        $em->persist($late);
        $em->flush();

        // Constructed now, so its ULID and datetime are early, but not yet committed: this stands in
        // for a record persisted inside a transaction that has not been flushed yet.
        $lateRecord = AuditRecord::maintainerAdded($late, $user, $user);

        // Meanwhile a newer event happens and is projected, moving the highest projected audit_log id
        // past it.
        $newer = self::createPackage('svc/newer', 'https://github.com/svc/newer');
        $em->persist($newer);
        $em->flush();
        $projector->project(0);

        $tipBefore = (int) $conn->fetchOne('SELECT MAX(leafIndex) FROM package_transparency_log');

        // Only now is the early record committed.
        $em->getRepository(AuditRecord::class)->insert($lateRecord);
        self::assertSame(1, $projector->project(0));

        $rows = $conn->fetchAllAssociative(
            "SELECT leafIndex, datetime FROM package_transparency_log WHERE type = 'maintainer_added'",
        );

        self::assertCount(1, $rows, 'the late record must be published, not skipped');
        // Appended at the end, because an append-only log cannot take an insertion...
        self::assertSame($tipBefore + 1, (int) $rows[0]['leafIndex']);
        // ...so it necessarily carries a datetime older than the leaf below it.
        $below = $conn->fetchOne('SELECT datetime FROM package_transparency_log WHERE leafIndex = ?', [$tipBefore]);
        self::assertLessThanOrEqual((string) $below, (string) $rows[0]['datetime']);
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    /**
     * The late-arrival diagnostic: it reports how far back a late entry lands, which is the only real
     * evidence for whether the configured safety lag is the right size.
     */
    public function testLateArrivalIsLoggedWithHowFarBehindItLands(): void
    {
        $em = $this->getEM();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $projector = $this->createProjectorLoggingTo($logger);

        $user = self::createUser('logged', 'logged@example.org');
        $em->persist($user);
        $em->flush();

        $package = self::createPackage('svc/logged', 'https://github.com/svc/logged', null, [$user]);
        $em->persist($package);
        $em->flush();

        $lateRecord = AuditRecord::maintainerAdded($package, $user, $user);

        // A ULID's timestamp has millisecond resolution, so without a gap here the two records can be
        // constructed inside the same millisecond and the reported delta is a legitimate 0.
        usleep(2000);

        $newer = self::createPackage('svc/logged-newer', 'https://github.com/svc/logged-newer');
        $em->persist($newer);
        $em->flush();
        $projector->project(0);

        $em->getRepository(AuditRecord::class)->insert($lateRecord);
        $projector->project(0);

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::WARNING,
        ));

        self::assertCount(1, $warnings);
        self::assertStringContainsString('Late-arriving audit record', (string) $warnings[0]['message']);
        self::assertSame((string) $lateRecord->id, $warnings[0]['context']['auditLogId']);
        self::assertGreaterThan(0, $warnings[0]['context']['behindNewestProjectedSeconds']);
        self::assertSame(0, $warnings[0]['context']['safetyLagSeconds']);
    }

    /**
     * The run that drains a seeded backfill appends history behind the tip on purpose, so it would
     * warn once per seeded record. That run passes --suppress-out-of-order-logging, and the record
     * is still projected: only the diagnostic goes away.
     */
    public function testBackfillRunCanSuppressTheOutOfOrderDiagnostic(): void
    {
        $em = $this->getEM();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $projector = $this->createProjectorLoggingTo($logger);

        $user = self::createUser('suppressed', 'suppressed@example.org');
        $em->persist($user);
        $em->flush();

        $package = self::createPackage('svc/suppressed', 'https://github.com/svc/suppressed', null, [$user]);
        $em->persist($package);
        $em->flush();

        // Built now, committed after the run below: exactly the shape a seeded record has.
        $lateRecord = AuditRecord::maintainerAdded($package, $user, $user);

        // A ULID's timestamp has millisecond resolution, so without a gap the two records can share one.
        usleep(2000);

        $newer = self::createPackage('svc/suppressed-newer', 'https://github.com/svc/suppressed-newer');
        $em->persist($newer);
        $em->flush();
        $projector->project(0);

        $em->getRepository(AuditRecord::class)->insert($lateRecord);

        self::assertSame(1, $projector->project(0, suppressOutOfOrderLogging: true), 'the record is still projected');

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::WARNING,
        ));

        self::assertSame([], $warnings);
    }

    /**
     * A record that projects nothing takes no leaf, so it was not appended anywhere and the
     * diagnostic has to stay silent: the index it would have named goes to the next record.
     */
    public function testLateRecordThatProjectsNothingIsNotReportedAsAppended(): void
    {
        $em = $this->getEM();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $projector = $this->createProjectorLoggingTo($logger);

        $user = self::createUser('silent', 'silent@example.org');
        $em->persist($user);
        $em->flush();

        // Built before the package below, so its ULID lands behind the leaf projected from it.
        $unprojectable = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);

        // A ULID's timestamp has millisecond resolution, so without a gap the two can share one.
        usleep(2000);

        $package = self::createPackage('acme/test', 'https://github.com/acme/test');
        $em->persist($package);
        $em->flush();
        // The premise of the test: this run gives the log a tip for the late record to land behind.
        self::assertGreaterThan(0, $projector->project(0));

        $em->getRepository(AuditRecord::class)->insert($unprojectable);
        // A seed naming a type we do not project is the only way to get such a record queued.
        self::getService(Connection::class)->executeStatement(
            'INSERT IGNORE INTO package_transparency_log_queue (auditLogId) VALUES (?)',
            [$unprojectable->id->toBinary()],
        );

        self::assertSame(0, $projector->project(0));

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === LogLevel::WARNING,
        ));

        self::assertSame([], $warnings);
    }

    /**
     * For example an old row from before an attribute changed type.
     */
    public function testRecordWithAWronglyShapedAttributeStaysQueued(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $package = self::createPackage('svc/frozen', 'https://github.com/svc/frozen');
        $em->persist($package);
        $em->flush();

        $record = AuditRecord::packageFrozen($package, null, PackageFreezeReason::Malware);
        $em->getRepository(AuditRecord::class)->insert($record);
        $conn->executeStatement(
            "UPDATE audit_log SET attributes = JSON_SET(attributes, '$.reason', JSON_OBJECT('note', 'must-not-be-logged')) WHERE id = ?",
            [$record->id->toBinary()],
        );

        $created = $this->createProjectorLoggingTo($logger)->project(0);

        // the package_created record still projected
        self::assertSame(1, $created);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM package_transparency_log WHERE type = 'package_frozen'"));
        self::assertSame(1, (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM package_transparency_log_queue WHERE auditLogId = ?',
            [$record->id->toBinary()],
        ));

        $errors = array_values(array_filter(
            $logger->records,
            static fn (array $logged): bool => $logged['level'] === LogLevel::ERROR,
        ));
        self::assertCount(1, $errors);
        self::assertSame((string) $record->id, $errors[0]['context']['auditLogId']);
        self::assertInstanceOf(\UnexpectedValueException::class, $errors[0]['context']['exception']);
        self::assertStringContainsString('"reason"', $errors[0]['context']['exception']->getMessage());
        self::assertStringNotContainsString('must-not-be-logged', $errors[0]['context']['exception']->getMessage());
    }

    /**
     * Many failures in a row mean something bigger is broken, so the run
     * stops and the cron fails instead of logging an error for every queued record.
     */
    public function testRunStopsAfterTenConsecutiveFailures(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };

        $package = self::createPackage('svc/broken', 'https://github.com/svc/broken');
        $em->persist($package);
        $em->flush();

        $this->insertUnprojectableRecords($package, 10);

        $newer = self::createPackage('svc/after-broken', 'https://github.com/svc/after-broken');
        $em->persist($newer);
        $em->flush();

        try {
            $this->createProjectorLoggingTo($logger)->project(0);
            self::fail('Expected the run to stop after 10 consecutive failures');
        } catch (\UnexpectedValueException) {
        }

        $errors = array_values(array_filter(
            $logger->records,
            static fn (array $logged): bool => $logged['level'] === LogLevel::ERROR,
        ));
        self::assertCount(10, $errors);

        // the record before the failures is projected, the one after them is not reached
        self::assertSame(['svc/broken'], $conn->fetchFirstColumn('SELECT packageName FROM package_transparency_log'));
        self::assertSame(11, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    public function testSuccessResetsTheConsecutiveFailureCount(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $first = self::createPackage('svc/first', 'https://github.com/svc/first');
        $em->persist($first);
        $em->flush();

        $this->insertUnprojectableRecords($first, 9);

        $second = self::createPackage('svc/second', 'https://github.com/svc/second');
        $em->persist($second);
        $em->flush();

        $this->insertUnprojectableRecords($second, 9);

        self::assertSame(2, $this->createProjectorLoggingTo(new NullLogger())->project(0));

        self::assertSame(18, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    /**
     * Queues package_frozen records with a reason the scrubber rejects.
     *
     * @return list<string> the binary audit_log ids
     */
    private function insertUnprojectableRecords(Package $package, int $count): array
    {
        $conn = self::getService(Connection::class);

        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $record = AuditRecord::packageFrozen($package, null, PackageFreezeReason::Malware);
            $this->getEM()->getRepository(AuditRecord::class)->insert($record);
            $ids[] = $record->id->toBinary();
        }

        $conn->executeStatement(
            "UPDATE audit_log SET attributes = JSON_SET(attributes, '$.reason', JSON_OBJECT('note', 'x')) WHERE id IN (?)",
            [$ids],
            [ArrayParameterType::BINARY],
        );

        return $ids;
    }

    public function testOutOfScopeQueuedRecordIsDequeuedWithoutProjecting(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $user = self::createUser('seeded', 'seeded@example.org');
        $em->persist($user);
        $em->flush();

        // A seed naming a type we do not project is the only way to get here.
        $record = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);
        $em->getRepository(AuditRecord::class)->insert($record);
        $conn->executeStatement('INSERT IGNORE INTO package_transparency_log_queue (auditLogId) VALUES (?)', [$record->id->toBinary()]);

        self::assertSame(0, self::getService(TransparencyLogProjector::class)->project(0));

        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log'));
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    public function testQueuedIdWithNoAuditRowIsDropped(): void
    {
        $conn = self::getService(Connection::class);

        $conn->executeStatement('INSERT INTO package_transparency_log_queue (auditLogId) VALUES (?)', [new Ulid()->toBinary()]);

        self::assertSame(0, self::getService(TransparencyLogProjector::class)->project(0));

        // Dropped rather than left pending: it can never become projectable, and it would otherwise
        // pin the queue-age signal used to detect a stuck projection.
        self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    public function testPassThatProjectsNothingStillTerminates(): void
    {
        $conn = self::getService(Connection::class);

        // More than one batch of records, all too fresh to project. Progress has to come from paging
        // the queue, because nothing is dequeued: a loop driven by rows disappearing would spin here.
        $ids = [];
        for ($i = 0; $i < 501; $i++) {
            $ids[] = new Ulid()->toBinary();
        }

        $conn->executeStatement(
            'INSERT INTO audit_log (id, datetime, type, attributes) VALUES '
                .implode(', ', array_fill(0, \count($ids), "(?, NOW(), 'package_created', '{}')")),
            $ids,
        );
        $conn->executeStatement(
            'INSERT INTO package_transparency_log_queue (auditLogId) VALUES '
                .implode(', ', array_fill(0, \count($ids), '(?)')),
            $ids,
        );

        self::assertSame(0, self::getService(TransparencyLogProjector::class)->project(3600));

        self::assertSame(501, (int) $conn->fetchOne('SELECT COUNT(*) FROM package_transparency_log_queue'));
    }

    public function testCompletedRunIsReportedToStatsd(): void
    {
        $em = $this->getEM();
        $statsd = $this->createRecordingStatsd();

        $package = self::createPackage('svc/stats', 'https://github.com/svc/stats');
        $em->persist($package);
        $em->flush();

        $this->createProjector(new NullLogger(), $statsd)->project(0);

        self::assertSame([
            'packagist.transparency_log.projector.log_entries_projected:1|c',
            'packagist.transparency_log.projector.run:1|c|#status:completed',
            'packagist.transparency_log.queue.oldest_age:0|g',
        ], $statsd->messages);
    }

    /**
     * A record that keeps failing does not stop the run, so the run still completes. The age of the
     * oldest queued record grows with every run, and shows that the log falls behind.
     */
    public function testRecordThatStaysQueuedIsReportedByItsAge(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);
        $statsd = $this->createRecordingStatsd();

        $package = self::createPackage('svc/stuck', 'https://github.com/svc/stuck');
        $em->persist($package);
        $em->flush();

        $this->createProjector(new NullLogger(), $statsd)->project(0);
        $statsd->messages = [];

        $stuckId = $this->insertUnprojectableRecords($package, 1)[0];
        $twoHoursAgo = new Ulid(Ulid::generate(new \DateTimeImmutable('-2 hours')))->toBinary();
        $conn->executeStatement('UPDATE audit_log SET id = ? WHERE id = ?', [$twoHoursAgo, $stuckId]);
        $conn->executeStatement('UPDATE package_transparency_log_queue SET auditLogId = ? WHERE auditLogId = ?', [$twoHoursAgo, $stuckId]);

        $this->createProjector(new NullLogger(), $statsd)->project(0);

        self::assertCount(4, $statsd->messages);
        self::assertSame('packagist.transparency_log.projector.audit_records_failed:1|c', $statsd->messages[0]);
        self::assertSame('packagist.transparency_log.projector.log_entries_projected:0|c', $statsd->messages[1]);
        self::assertSame('packagist.transparency_log.projector.run:1|c|#status:completed', $statsd->messages[2]);
        self::assertMatchesRegularExpression('{^packagist\.transparency_log\.queue\.oldest_age:(\d+)\|g$}', $statsd->messages[3]);
        $age = (int) substr($statsd->messages[3], \strlen('packagist.transparency_log.queue.oldest_age:'));
        self::assertGreaterThanOrEqual(7200, $age);
        self::assertLessThan(7300, $age);
    }

    /**
     * A failed run still reports the entries it committed before it stopped, and the queue age.
     */
    public function testFailedRunIsReportedToStatsd(): void
    {
        $em = $this->getEM();
        $statsd = $this->createRecordingStatsd();

        $package = self::createPackage('svc/failing', 'https://github.com/svc/failing');
        $em->persist($package);
        $em->flush();

        $this->insertUnprojectableRecords($package, 10);

        try {
            $this->createProjector(new NullLogger(), $statsd)->project(0);
            self::fail('Expected the run to stop after 10 consecutive failures');
        } catch (\UnexpectedValueException) {
        }

        // The package_created record of svc/failing is projected before the 10 failing records.
        $gauge = array_pop($statsd->messages);
        self::assertSame(
            [
                ...array_fill(0, 10, 'packagist.transparency_log.projector.audit_records_failed:1|c'),
                'packagist.transparency_log.projector.log_entries_projected:1|c',
                'packagist.transparency_log.projector.run:1|c|#status:failed',
            ],
            $statsd->messages,
        );
        // The failing records were created during this test, so they are 0 or 1 second old.
        self::assertMatchesRegularExpression('{^packagist\.transparency_log\.queue\.oldest_age:[01]\|g$}', (string) $gauge);
    }

    /**
     * The queue age is read after the run. If that read fails, a failed run still throws its own
     * exception, and a completed run still completes.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testQueueAgeReadFailureDoesNotChangeTheRunResult(bool $runFails): void
    {
        $em = $this->getEM();
        $statsd = $this->createRecordingStatsd();
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string|\Stringable, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $queueRepository = new class(self::getService(ManagerRegistry::class)) extends PackageTransparencyLogQueueRepository {
            public function getOldestQueuedId(): ?Ulid
            {
                throw new \Doctrine\DBAL\Exception\InvalidArgumentException('database is down');
            }
        };

        $package = self::createPackage('svc/age-read', 'https://github.com/svc/age-read');
        $em->persist($package);
        $em->flush();

        if ($runFails) {
            $this->insertUnprojectableRecords($package, 10);
        }

        try {
            self::assertSame(1, $this->createProjector($logger, $statsd, $queueRepository)->project(0));
            self::assertFalse($runFails, 'Expected the run to stop after 10 consecutive failures');
        } catch (\UnexpectedValueException) {
            self::assertTrue($runFails);
        }

        self::assertSame('packagist.transparency_log.projector.run:1|c|#status:'.($runFails ? 'failed' : 'completed'), end($statsd->messages));
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => $record['level'] === LogLevel::WARNING));
        self::assertCount(1, $warnings);
        self::assertSame('Could not read the age of the oldest queued transparency log record', $warnings[0]['message']);
    }

    /**
     * The projector indexes every person that an entry names.
     */
    public function testIndexesEveryoneAPublishedEntryNames(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $previous = self::createUser('transferfrom', 'transferfrom@example.org');
        $current = self::createUser('transferto', 'transferto@example.org');
        $admin = self::createUser('transferadmin', 'transferadmin@example.org');
        $em->persist($previous);
        $em->persist($current);
        $em->persist($admin);
        $em->flush();

        $package = self::createPackage('svc/transferred', 'https://github.com/svc/transferred', null, [$current]);
        $em->persist($package);
        $em->flush();

        $em->getRepository(AuditRecord::class)->insert(
            AuditRecord::packageTransferred($package, $admin, [$previous], [$current]),
        );

        self::getService(TransparencyLogProjector::class)->project(0);

        $leafIndex = (int) $conn->fetchOne("SELECT leafIndex FROM package_transparency_log WHERE type = 'package_transferred'");
        // a transfer has no single subject
        self::assertNull($conn->fetchOne("SELECT userId FROM package_transparency_log WHERE type = 'package_transferred'"));

        // the maintainers are users, the admin is the actor
        self::assertSame(
            ['actor:transferadmin', 'user:transferfrom', 'user:transferto'],
            $conn->fetchFirstColumn(
                "SELECT CONCAT(type, ':', name) FROM package_transparency_log_search WHERE leafIndex = ? ORDER BY type, name",
                [$leafIndex],
            ),
        );
    }

    /**
     * Most entries name the person only as the actor.
     */
    public function testIndexesAnEntryThatOnlyNamesAnActor(): void
    {
        $em = $this->getEM();
        $conn = self::getService(Connection::class);

        $publisher = self::createUser('versionpublisher', 'versionpublisher@example.org');
        $em->persist($publisher);
        $em->flush();

        $package = self::createPackage('svc/published', 'https://github.com/svc/published', null, [$publisher]);
        $em->persist($package);
        $em->flush();

        $em->getRepository(AuditRecord::class)->insert(
            AuditRecord::packageDeleted($package, $publisher),
        );

        self::getService(TransparencyLogProjector::class)->project(0);

        $leafIndex = (int) $conn->fetchOne("SELECT leafIndex FROM package_transparency_log WHERE type = 'package_deleted'");
        self::assertNull($conn->fetchOne("SELECT userId FROM package_transparency_log WHERE type = 'package_deleted'"));
        self::assertSame(
            [(string) $publisher->getId()],
            array_map('strval', $conn->fetchFirstColumn(
                'SELECT userId FROM package_transparency_log_search WHERE leafIndex = ?',
                [$leafIndex],
            )),
        );
    }

    /**
     * The projector from the service container uses the app logger, which a test cannot read.
     * This creates a projector that writes its log messages to the given logger, so a test can check them.
     */
    private function createProjectorLoggingTo(LoggerInterface $logger): TransparencyLogProjector
    {
        return $this->createProjector($logger, $this->createStub(StatsDClient::class));
    }

    private function createProjector(LoggerInterface $logger, StatsDClient $statsd, ?PackageTransparencyLogQueueRepository $queueRepository = null): TransparencyLogProjector
    {
        return new TransparencyLogProjector(
            self::getService(ManagerRegistry::class),
            self::getService(TransparencyLogScrubber::class),
            self::getService(AuditRecordRepository::class),
            self::getService(PackageTransparencyLogRepository::class),
            self::getService(PackageTransparencyLogSearchRepository::class),
            $queueRepository ?? self::getService(PackageTransparencyLogQueueRepository::class),
            $logger,
            $statsd,
        );
    }

    /**
     * A StatsD client that keeps each message in $messages and does not send it.
     */
    private function createRecordingStatsd(): StatsDClient
    {
        return new class extends StatsDClient {
            /** @var list<string> */
            public array $messages = [];

            protected function sendMessages(array $messages)
            {
                array_push($this->messages, ...$messages);

                return $this;
            }
        };
    }
}
