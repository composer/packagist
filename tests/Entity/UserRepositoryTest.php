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

use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Entity\UserRepository;
use App\Security\WebAuthn\CredentialType;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\Schema\Index;

class UserRepositoryTest extends IntegrationTestCase
{
    private UserRepository $userRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userRepository = self::getEM()->getRepository(User::class);
    }

    public function testGitHubIdIsIndexed(): void
    {
        // Without this index, each GitHub login scanned the entire fos_user table to find the account
        $indexes = self::getEM()->getConnection()->createSchemaManager()->listTableIndexes('fos_user');

        $indexedColumns = array_map(static fn (Index $index): array => $index->getColumns(), array_values($indexes));

        self::assertContains(['githubId'], $indexedColumns, 'fos_user needs an index on githubId');
    }

    public function testGetWebAuthnCredentialTypesListsActiveCredentialsOfTheGivenUsers(): void
    {
        $both = self::createUser('bothkeys', 'bothkeys@example.org');
        $revoked = self::createUser('revokedkey', 'revokedkey@example.org');
        $other = self::createUser('otherkeys', 'otherkeys@example.org');
        $this->store($both, $revoked, $other);
        $this->addPasskey($both);
        $this->addPasskey($both, 'Second passkey');
        $this->addHardwareKey($both);
        $this->addHardwareKey($revoked)->revoke();
        $this->addPasskey($other);
        self::getEM()->flush();

        $types = $this->userRepository->getWebAuthnCredentialTypes([$both->getId(), $revoked->getId()]);
        $types = array_map(static fn (array $list): array => array_map(static fn (CredentialType $type): string => $type->value, $list), $types);
        foreach ($types as &$list) {
            sort($list);
        }

        self::assertSame([$both->getId() => ['hardware', 'regular']], $types);
        self::assertSame([], $this->userRepository->getWebAuthnCredentialTypes([]));
    }

    public function testGetUsersQueryBuilderOrdersByFrozenAtWhenRequested(): void
    {
        $older = self::createUser('olderfreeze', 'older@example.org');
        $older->freeze(UserFreezeReason::Temporary);
        $newer = self::createUser('newerfreeze', 'newer@example.org');
        $newer->freeze(UserFreezeReason::Temporary);
        new \ReflectionProperty(User::class, 'frozenAt')->setValue($older, new \DateTimeImmutable('2026-01-01 00:00:00'));
        new \ReflectionProperty(User::class, 'frozenAt')->setValue($newer, new \DateTimeImmutable('2026-06-01 00:00:00'));
        $this->store($older, $newer);

        $rows = $this->userRepository->getUsersQueryBuilder(orderByFrozenAt: true)->getQuery()->getResult();
        $names = array_map(static fn (User $user): string => $user->getUsername(), $rows);

        self::assertSame(['newerfreeze', 'olderfreeze'], $names);
    }

    public function testFindUsersByUsernameWithMultipleValidUsernames(): void
    {
        $alice = self::createUser('Alice', 'alice@example.org');
        $bob = self::createUser('Bob', 'bob@example.org');
        $charlie = self::createUser('Charlie', 'charlie@example.org');
        $john = self::createUser('John', 'john@example.org', enabled: false);
        $this->store($alice, $bob, $charlie, $john);

        $result = $this->userRepository->findEnabledUsersByUsername(['alice', 'bob', 'john']);

        $this->assertCount(2, $result);

        $this->assertArrayHasKey('alice', $result);
        $this->assertArrayHasKey('bob', $result);

        $this->assertSame($alice->getId(), $result['alice']->getId());
        $this->assertSame($bob->getId(), $result['bob']->getId());
    }
}
