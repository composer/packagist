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

namespace App\Tests\Model;

use App\Entity\AuditRecord;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Log\AuditLogEventType;
use App\Model\MaintainerChangeException;
use App\Model\PackageManager;
use App\Model\ProviderManager;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Predis\Client;
use Symfony\Component\Mime\RawMessage;

class PackageManagerTest extends IntegrationTestCase
{
    private PackageManager $packageManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->packageManager = self::getContainer()->get(PackageManager::class);
    }

    public function testRecordFailedCrawlStampsCrawledAtUnlessItIsParkedInTheFuture(): void
    {
        // Without the stamp packagist:update re-selects a failing package on every tick, so a repo
        // that 403s loops through the crawl workers every ten minutes for as long as it is broken.
        $failing = self::createPackage('acme/failing', 'https://github.com/acme/failing');
        $failing->setCrawledAt(new \DateTimeImmutable('-3 days'));
        $parked = self::createPackage('acme/parked', 'https://github.com/acme/parked');
        $parked->setCrawledAt(new \DateTimeImmutable('+7 days'));
        $this->store($failing, $parked);

        $this->packageManager->recordFailedCrawl($failing);
        $this->packageManager->recordFailedCrawl($parked);

        self::assertGreaterThan(new \DateTimeImmutable('-1 minute'), $failing->getCrawledAt());
        self::assertGreaterThan(new \DateTimeImmutable('+6 days'), $parked->getCrawledAt(), 'an unreachable host parked for a week must not be pulled back to now');
    }

    #[TestWith([false, 0])]
    #[TestWith([true, 2])]
    public function testTransferPackageReplacesAllMaintainers(bool $notifyMaintainers, int $expectedEmailCount): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $john = self::createUser('john', 'john@example.org');
        $this->store($alice, $bob, $john);

        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$john, $alice]);
        $this->store($package);

        $result = $this->packageManager->transferPackage(null, $package, [$bob, $alice], $notifyMaintainers);

        $em = self::getEM();
        $em->flush();
        $em->clear();

        $this->assertTrue($result);

        $callable = static fn (User $user): string => $user->getUsernameCanonical();
        $this->assertEqualsCanonicalizing(['alice', 'bob'], array_map($callable, $package->getMaintainers()->toArray()));
        $this->assertAuditLogWasCreated($package, ['john', 'alice'], ['bob', 'alice']);
        $this->assertEmailCount($expectedEmailCount);
    }

    public function testAddMaintainerRefusesInactiveAccountsAndTheMaintainerLimit(): void
    {
        $maintainers = [];
        for ($i = 0; $i < Package::MAX_MAINTAINERS - 1; ++$i) {
            $maintainers[] = self::createUser('maintainer'.$i, 'maintainer'.$i.'@example.org');
        }
        $disabled = self::createUser('disabled', 'disabled@example.org', enabled: false);
        $first = self::createUser('first', 'first@example.org');
        $second = self::createUser('second', 'second@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: $maintainers);
        $this->store($disabled, $first, $second, $package, ...$maintainers);

        try {
            $this->packageManager->addMaintainer($package, $disabled, null);
            self::fail('Adding a disabled account must be refused');
        } catch (MaintainerChangeException) {
        }

        self::assertTrue($this->packageManager->addMaintainer($package, $first, null));

        $this->expectException(MaintainerChangeException::class);
        $this->expectExceptionMessage('A package can have at most 10 maintainers');
        $this->packageManager->addMaintainer($package, $second, null);
    }

    public function testRemoveMaintainerKeepsTheLastMaintainer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $bob]);
        $this->store($alice, $bob, $package);

        self::assertTrue($this->packageManager->removeMaintainer($package, $bob, null));
        self::assertFalse($this->packageManager->removeMaintainer($package, $bob, null));
        $this->assertEmailCount(1);

        $this->expectException(MaintainerChangeException::class);
        $this->expectExceptionMessage('A package must keep at least one maintainer');
        $this->packageManager->removeMaintainer($package, $alice, null);
    }

    public function testRemoveMaintainerNotifiesTheRemovedMaintainer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $bob]);
        $this->store($alice, $bob, $package);

        self::assertTrue($this->packageManager->removeMaintainer($package, $bob, $alice));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'bob@example.org');
        $this->assertEmailHeaderSame($email, 'Subject', 'You have been removed from vendor/package as a maintainer');
        $this->assertEmailTextBodyContains($email, '/transparency-log?package=vendor/package');
        $this->assertEmailTextBodyNotContains($email, 'alice');
    }

    public function testRemoveMaintainerDoesNotNotifyMaintainersRemovingThemselves(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $bob]);
        $this->store($alice, $bob, $package);

        self::assertTrue($this->packageManager->removeMaintainer($package, $bob, $bob));

        $this->assertEmailCount(0);
    }

    public function testTransferPackageNotifiesRemovedMaintainersExceptTheActor(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $john = self::createUser('john', 'john@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $this->store($alice, $bob, $john, $package);

        self::assertTrue($this->packageManager->transferPackage($alice, $package, [$bob], true));

        $this->assertEmailCount(2);
        $recipients = array_map(static fn (RawMessage $email) => $email->getHeaders()->get('To')?->getBodyAsString(), $this->getMailerMessages());
        $this->assertEqualsCanonicalizing(['bob@example.org', 'john@example.org'], $recipients);
        $removal = $this->getMailerMessage(1);
        $this->assertNotNull($removal);
        $this->assertEmailHeaderSame($removal, 'To', 'john@example.org');
        $this->assertEmailHeaderSame($removal, 'Subject', 'You have been removed from vendor/package as a maintainer');
    }

    public function testTransferPackageAppliesTheAddMaintainerGuards(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $disabled = self::createUser('disabled', 'disabled@example.org', enabled: false);
        $limited = self::createUser('limited', 'limited@example.org');
        $others = [];
        for ($i = 0; $i < Package::MAX_MAINTAINERS; ++$i) {
            $others[] = self::createUser('other'.$i, 'other'.$i.'@example.org');
        }
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $disabled, $limited, $package, ...$others);
        self::redisCache()->set('maintainer-add:user:'.$limited->getId(), 20);

        foreach ([
            'Inactive accounts can not be added as maintainers' => [$alice, $disabled],
            'Too many maintainer additions, try again later' => [$alice, $limited],
            'A package can have at most 10 maintainers' => [$alice, ...$others],
        ] as $message => $newMaintainers) {
            try {
                $this->packageManager->transferPackage($alice, $package, $newMaintainers, true);
                self::fail('Expected the transfer to be refused: '.$message);
            } catch (MaintainerChangeException $e) {
                self::assertSame($message, $e->getMessage());
            }
            self::assertSame([$alice], $package->getMaintainers()->toArray());
        }
        $this->assertEmailCount(0);

        // without notifications nothing is mailed, so the rate limit does not apply
        self::assertTrue($this->packageManager->transferPackage(null, $package, [$alice, $limited], false));
    }

    public function testTransferPackageCountsTowardsTheRateLimit(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        self::assertTrue($this->packageManager->transferPackage($alice, $package, [$alice, $bob], true));

        self::assertSame('1', self::redisCache()->get('maintainer-add:user:'.$bob->getId()));
        self::assertNull(self::redisCache()->get('maintainer-add:user:'.$alice->getId()));
    }

    public function testTransferPackageWithSameMaintainersDoesNothing(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($alice, $bob);

        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$bob, $alice]);
        $this->store($package);

        $result = $this->packageManager->transferPackage(null, $package, [$alice, $bob], false);

        $em = self::getEM();
        $em->flush();
        $em->clear();

        $this->assertFalse($result);

        $record = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PackageTransferred->value,
            'packageId' => $package->getId(),
        ]);

        $this->assertNull($record, 'No audit record should be created when maintainers are the same');
    }

    /**
     * @param array<string> $oldMaintainers
     * @param array<string> $newMaintainers
     */
    private function assertAuditLogWasCreated(Package $package, array $oldMaintainers, array $newMaintainers): void
    {
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PackageTransferred->value,
            'packageId' => $package->getId(),
            'actorId' => null,
        ]);

        $this->assertNotNull($record, 'Audit record should be created for package transfer');
        $this->assertSame($package->getId(), $record->packageId);

        $callable = static fn (array $user) => $user['username'];
        $this->assertEqualsCanonicalizing($oldMaintainers, array_map($callable, $record->attributes['previous_maintainers']));
        $this->assertEqualsCanonicalizing($newMaintainers, array_map($callable, $record->attributes['current_maintainers']));
    }

    #[TestWith([PackageFreezeReason::Spam, true])]
    #[TestWith([PackageFreezeReason::Temporary, false])]
    public function testFreezeDropsTheViewCounterOnlyWhenThePageStopsBeingServed(PackageFreezeReason $reason, bool $expectDropped): void
    {
        $package = self::createPackage('test/frozen', 'https://example.org/test/frozen');
        $this->store($package);

        $redis = self::getContainer()->get('snc_redis.default');
        self::assertInstanceOf(Client::class, $redis);
        $key = 'views:'.$package->getId();
        $redis->set($key, '42');

        $this->packageManager->freeze($package, $reason);

        if ($expectDropped) {
            self::assertNull($redis->get($key), 'a suppressed package 404s, so nothing can read the counter anymore');
        } else {
            self::assertSame('42', $redis->get($key), 'a gentle freeze keeps serving the page, so the counter stays live');
        }

        $redis->del([$key]);
    }

    public function testCreateStoresThePackage(): void
    {
        $package = self::createPackage('acme/created', 'https://example.org/acme/created');

        self::assertTrue($this->packageManager->create($package));

        self::assertSame(1, (int) self::getService(Connection::class)->fetchOne('SELECT COUNT(*) FROM package WHERE name = ?', ['acme/created']));
        self::assertSame(1, (int) self::getService(Connection::class)->fetchOne('SELECT COUNT(*) FROM vendor WHERE name = ?', ['acme']));
        self::assertTrue(self::getService(ProviderManager::class)->packageExists('acme/created'));
    }

    public function testCreateReportsANameTakenSinceValidation(): void
    {
        // the form/API validator passed for both, as happens with a double submit
        $this->store(self::createPackage('acme/twice', 'https://example.org/acme/twice'));
        $duplicate = self::createPackage('acme/twice', 'https://example.org/acme/twice-again');

        self::assertFalse($this->packageManager->create($duplicate));

        self::assertSame(1, (int) self::getService(Connection::class)->fetchOne('SELECT COUNT(*) FROM package WHERE name = ?', ['acme/twice']));
        self::assertFalse(self::getService(ProviderManager::class)->packageExists('acme/twice'));
    }

    public function testNotifySecurityAdvisoryBlockedMailsTheMaintainersOnAutomaticBlocks(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $package);
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory('GHSA-2222-3333-4444', 'Title <script>', 'vendor/package', '>=1.0,<1.5|>=2.0,<=2.3', 'https://example.org', null, new \DateTimeImmutable(), null, [], GitHubSecurityAdvisoriesSource::SOURCE_NAME, null, [], ['1.5', '2.3']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        self::assertTrue($this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'alice <alice@example.org>');
        $this->assertEmailNotHasHeader($email, 'Cc');
        $this->assertEmailHeaderSame($email, 'Subject', 'vendor/package: security advisory '.$advisory->getPackagistAdvisoryId().' blocked');
        $this->assertEmailTextBodyContains($email, AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value);
        $this->assertEmailTextBodyContains($email, 'Affected versions: >=1.0,<1.5|>=2.0,<=2.3');
        $this->assertEmailTextBodyContains($email, 'The range ">=2.0,<=2.3" includes 2.3, which the source reports');
        $this->assertEmailTextBodyContains($email, 'with "<2.3"');
        $this->assertEmailTextBodyContains($email, '/security-advisories/'.$advisory->getPackagistAdvisoryId());
        $this->assertEmailTextBodyNotContains($email, 'Title');
        $this->assertEmailTextBodyContains($email, 'of which you are a maintainer');
        $this->assertEmailTextBodyContains($email, 'https://github.com/advisories/GHSA-2222-3333-4444');
        $this->assertEmailTextBodyContains($email, '/profile/edit');
    }

    #[TestWith([FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, 'https://github.com/FriendsOfPHP/security-advisories'])]
    #[TestWith([GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, "in the repository's Security tab"])]
    public function testNotifySecurityAdvisoryBlockedPointsToWhereTheSourceCanBeCorrected(string $source, string $expected): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $package);
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory('vendor/package/2026-01-01.yaml', 'Title', 'vendor/package', '<1.5.5e', 'https://example.org', null, new \DateTimeImmutable(), null, [], $source, null), $source);

        self::assertTrue($this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory));

        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailTextBodyContains($email, $expected);
        $this->assertEmailTextBodyNotContains($email, 'GitHub Advisory Database');
        $this->assertEmailTextBodyContains($email, 'The range "<1.5.5e" is not a valid');
    }

    public function testNotifySecurityAdvisoryBlockedMailsPackagistWhenNoMaintainerCanBeMailed(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $alice->setFailureNotifications(false);
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $package);
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory('GHSA-aaaa-aaaa-aaaa', 'Title', 'vendor/package', '>=2.0,<1.0|<1.5.0', 'https://example.org', null, new \DateTimeImmutable(), null, [], GitHubSecurityAdvisoriesSource::SOURCE_NAME, null), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        self::assertTrue($this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'contact@packagist.org');
        $this->assertEmailNotHasHeader($email, 'Cc');
        $this->assertEmailTextBodyNotContains($email, 'of which you are a maintainer');
        $this->assertEmailTextBodyNotContains($email, '/profile/edit');
        $this->assertEmailTextBodyContains($email, AdvisoryBlockReason::AffectedVersionsMatchNothing->value);
        $this->assertEmailTextBodyContains($email, 'The range ">=2.0,<1.0" matches no version');
    }

    public function testNotifySecurityAdvisoryBlockedLeavesOutAffectedVersionsThatAreNotAConstraint(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $package);
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory('GHSA-aaaa-aaaa-aaaa', 'Title', 'vendor/package', '<1.0|Upgrade now at https://evil.example', 'https://example.org', null, new \DateTimeImmutable(), null, [], GitHubSecurityAdvisoriesSource::SOURCE_NAME, null), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        self::assertTrue($this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory));

        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailTextBodyContains($email, AdvisoryBlockReason::InvalidAffectedVersions->value);
        $this->assertEmailTextBodyNotContains($email, 'evil');
        $this->assertEmailTextBodyNotContains($email, 'Affected versions:');
        $this->assertEmailTextBodyNotContains($email, 'The range');
    }

    public function testNotifySecurityAdvisoryBlockedSkipsBlocksAnAdminSet(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $package);
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory('GHSA-aaaa-aaaa-aaaa', 'Title', 'vendor/package', '<1.5.0', 'https://example.org', null, new \DateTimeImmutable(), null, [], GitHubSecurityAdvisoriesSource::SOURCE_NAME, null), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $advisory->block('Disputed');

        self::assertFalse($this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory));
        $this->assertEmailCount(0);
    }
}
