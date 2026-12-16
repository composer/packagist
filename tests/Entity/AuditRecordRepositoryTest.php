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

namespace App\Tests\Entity;

use App\Audit\UserRegistrationMethod;
use App\Entity\AuditRecord;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\Types\Exception\SerializationFailed;
use Graze\DogStatsD\Client as StatsDClient;
use Graze\DogStatsD\Exception\ConnectionException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

class AuditRecordRepositoryTest extends IntegrationTestCase
{
    public function testInsertEnrichesRecord(): void
    {
        $em = $this->getEM();
        $requestStack = static::getContainer()->get(RequestStack::class);
        $requestStack->push(new Request(server: [
            'REMOTE_ADDR' => 'fd12:3456:789a:1:1234:5678:9abc:def0',
        ]));

        $user = self::createUser();
        self::store($user);

        $record = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);

        $em->getRepository(AuditRecord::class)->insert($record);
        $em->clear();

        $insertedRecord = $em->getRepository(AuditRecord::class)->find($record->id);

        $this->assertNotNull($insertedRecord);
        $this->assertSame('fd12:3456:789a:1:1234:5678:9abc:def0', $insertedRecord->ip);
    }

    public function testInsertCountsRecordInStatsd(): void
    {
        $increments = $this->trackStatsdIncrements();

        $user = self::createUser();
        self::store($user);
        $increments->exchangeArray([]);

        $this->getEM()->getRepository(AuditRecord::class)->insert(AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM));

        $this->assertSame([['audit_record', ['type' => 'user_created']]], $increments->getArrayCopy());
    }

    public function testPersistCountsRecordInStatsd(): void
    {
        $increments = $this->trackStatsdIncrements();

        $user = self::createUser();
        self::store($user);
        $increments->exchangeArray([]);

        $em = $this->getEM();
        $em->persist(AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM));
        $em->flush();

        $this->assertSame([['audit_record', ['type' => 'user_created']]], $increments->getArrayCopy());
    }

    public function testFailedInsertIsNotCounted(): void
    {
        $increments = $this->trackStatsdIncrements();

        $user = self::createUser();
        self::store($user);
        $increments->exchangeArray([]);

        // invalid UTF-8 makes the attributes fail JSON encoding inside the insert transaction
        $user->setUsername("\xB1\x31");
        $record = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);

        try {
            $this->getEM()->getRepository(AuditRecord::class)->insert($record);
            $this->fail('Inserting a record with unencodable attributes should fail');
        } catch (SerializationFailed) {
        }

        $this->assertCount(0, $increments);
    }

    public function testStatsdFailureDoesNotBreakInserts(): void
    {
        $statsd = $this->createStub(StatsDClient::class);
        $statsd->method('increment')->willThrowException(new ConnectionException('statsd', 'unreachable'));
        static::getContainer()->set(StatsDClient::class, $statsd);

        $user = self::createUser();
        self::store($user);

        $em = $this->getEM();
        $inserted = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);
        $em->getRepository(AuditRecord::class)->insert($inserted);
        $persisted = AuditRecord::userCreated($user, UserRegistrationMethod::REGISTRATION_FORM);
        $em->persist($persisted);
        $em->flush();
        $em->clear();

        $this->assertNotNull($em->getRepository(AuditRecord::class)->find($inserted->id));
        $this->assertNotNull($em->getRepository(AuditRecord::class)->find($persisted->id));
    }

    /**
     * @return \ArrayObject<int, array{string, array<string, string>}>
     */
    private function trackStatsdIncrements(): \ArrayObject
    {
        $increments = new \ArrayObject();
        $statsd = $this->createStub(StatsDClient::class);
        $statsd->method('increment')->willReturnCallback(static function (string $metric, int $delta = 1, float $rate = 1.0, array $tags = []) use ($increments, $statsd): StatsDClient {
            $increments[] = [$metric, $tags];

            return $statsd;
        });
        static::getContainer()->set(StatsDClient::class, $statsd);

        return $increments;
    }
}
