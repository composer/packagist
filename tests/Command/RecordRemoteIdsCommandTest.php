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

namespace App\Tests\Command;

use App\Command\RecordRemoteIdsCommand;
use App\Entity\AuditRecord;
use App\Entity\AuditRecordRepository;
use App\Entity\Package;
use App\Log\AuditLogEventType;
use App\Package\RemoteIdMismatchVerdict;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class RecordRemoteIdsCommandTest extends IntegrationTestCase
{
    public function testRecordsTheIdsOfPackagesCreatedWithoutThem(): void
    {
        $github = $this->storePackage('test/github', 'github.com/1', '10');
        $ownerUnknown = $this->storePackage('test/owner-unknown', 'gitlab.com/2', null);
        $gone = $this->storePackage('test/gone', null, Package::REMOTE_OWNER_GONE);
        $noIds = $this->storePackage('test/no-ids', null, null);
        $this->forgetCreationIds();
        $createdWithIds = $this->storePackage('test/created-with-ids', 'github.com/3', '30');

        $tester = $this->runRecord([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([['github.com/1', '10']], $this->getRecordedIds($github));
        self::assertSame([['gitlab.com/2', null]], $this->getRecordedIds($ownerUnknown));
        self::assertSame([[null, Package::REMOTE_OWNER_GONE]], $this->getRecordedIds($gone));
        self::assertSame([], $this->getRecordedIds($noIds));
        self::assertSame([], $this->getRecordedIds($createdWithIds), 'The creation event already has the ids');
        self::assertStringContainsString('recorded: 3', $tester->getDisplay());
        self::assertStringContainsString('already recorded: 1', $tester->getDisplay());
        self::assertSame(1, $this->countQueued($github), 'The record is queued for the transparency log');
    }

    public function testRunningAgainRecordsNothingNew(): void
    {
        $package = $this->storePackage('test/github', 'github.com/1', '10');
        $this->forgetCreationIds();

        $this->runRecord([]);
        $tester = $this->runRecord([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertCount(1, $this->getRecordedIds($package));
        self::assertStringContainsString('recorded: 0', $tester->getDisplay());
    }

    public function testRecordsIdsFilledInWithoutBeingLogged(): void
    {
        $ownerFilledLater = $this->storePackage('test/owner-filled-later', 'github.com/2', null);
        $changed = $this->storePackage('test/changed', 'github.com/3', '30');
        $this->forgetCreationIds();
        // its creation event logs that it had no ids
        $createdWithoutIds = $this->storePackage('test/created-without-ids', null, null);
        $this->runRecord([]);

        // the remote id backfill writes with SQL, which logs nothing
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE package SET remoteId = :remoteId, remoteOwnerId = :ownerId WHERE id = :id', ['remoteId' => 'github.com/1', 'ownerId' => '10', 'id' => $createdWithoutIds->getId()]);
        $connection->executeStatement('UPDATE package SET remoteOwnerId = :ownerId WHERE id = :id', ['ownerId' => '20', 'id' => $ownerFilledLater->getId()]);
        // an id change logged by the Updater
        $connection->executeStatement('UPDATE package SET remoteId = :remoteId, remoteOwnerId = :ownerId WHERE id = :id', ['remoteId' => 'github.com/4', 'ownerId' => '30', 'id' => $changed->getId()]);
        $changed->setRemoteId('github.com/4', '30');
        self::getContainer()->get(AuditRecordRepository::class)->insert(AuditRecord::remoteIdChanged($changed, 'github.com/3', '30', RemoteIdMismatchVerdict::SameOwner));

        $tester = $this->runRecord([]);

        self::assertSame([['github.com/1', '10']], $this->getRecordedIds($createdWithoutIds));
        self::assertSame([['github.com/2', null], ['github.com/2', '20']], $this->getRecordedIds($ownerFilledLater));
        self::assertSame([['github.com/3', '30']], $this->getRecordedIds($changed), 'The id change already logs the current ids');
        self::assertStringContainsString('recorded: 2', $tester->getDisplay());
    }

    public function testResumesFromTheGivenId(): void
    {
        $first = $this->storePackage('test/first', 'github.com/1', '10');
        $second = $this->storePackage('test/second', 'github.com/2', '20');
        $this->forgetCreationIds();

        $tester = $this->runRecord(['--from-id' => (string) $second->getId()]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([], $this->getRecordedIds($first));
        self::assertSame([['github.com/2', '20']], $this->getRecordedIds($second));
    }

    public function testRejectsAnInvalidFromId(): void
    {
        $tester = $this->runRecord(['--from-id' => 'abc']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
    }

    private function storePackage(string $name, ?string $remoteId, ?string $ownerId): Package
    {
        $package = self::createPackage($name, 'https://github.com/'.$name);
        $package->setRemoteId($remoteId, $ownerId);
        // the gone marker comes without a repository id, which setRemoteId() does not allow
        new \ReflectionProperty($package, 'remoteOwnerId')->setValue($package, $ownerId);
        $this->store($package);

        return $package;
    }

    /**
     * Creation events from before they carried the ids.
     */
    private function forgetCreationIds(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE audit_log SET attributes = JSON_REMOVE(attributes, \'$.remote_id\', \'$.remote_owner_id\') WHERE type = :type',
            ['type' => AuditLogEventType::PackageCreated->value],
        );
    }

    /**
     * @param array<string, string> $options
     */
    private function runRecord(array $options): CommandTester
    {
        $tester = new CommandTester(new RecordRemoteIdsCommand(
            self::getContainer()->get(Connection::class),
            self::getContainer()->get(ManagerRegistry::class),
        ));
        $tester->execute($options);

        return $tester;
    }

    /**
     * @return list<array{string|null, string|null}>
     */
    private function getRecordedIds(Package $package): array
    {
        $rows = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT attributes FROM audit_log WHERE type = :type AND packageId = :id ORDER BY id',
            ['type' => AuditLogEventType::RemoteIdsRecorded->value, 'id' => $package->getId()],
        );

        return array_map(static function (mixed $json): array {
            $attributes = json_decode((string) $json, true, flags: \JSON_THROW_ON_ERROR);

            return [$attributes['remote_id'], $attributes['remote_owner_id']];
        }, $rows);
    }

    private function countQueued(Package $package): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM package_transparency_log_queue q JOIN audit_log a ON a.id = q.auditLogId WHERE a.type = :type AND a.packageId = :id',
            ['type' => AuditLogEventType::RemoteIdsRecorded->value, 'id' => $package->getId()],
        );
    }
}
