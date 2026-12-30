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
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Entity\UserFreezeReason;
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
            $this->packageManager->inviteMaintainer($package, $disabled, $maintainers[0]);
            self::fail('Inviting a disabled account must be refused');
        } catch (MaintainerChangeException) {
        }

        self::assertNotNull($this->packageManager->inviteMaintainer($package, $first, $maintainers[0]));
        self::getEM()->flush();

        // the open invitation for $first takes the last free place
        $this->expectException(MaintainerChangeException::class);
        $this->expectExceptionMessage('A package can have at most 10 maintainers');
        $this->packageManager->inviteMaintainer($package, $second, $maintainers[0]);
    }

    public function testInviteMaintainerDoesNotAddTheMaintainer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        $invitation = $this->packageManager->inviteMaintainer($package, $bob, $alice);
        self::assertNotNull($invitation);
        $this->assertEmailCount(0, message: 'the caller mails the invitation after the flush');
        self::getEM()->flush();
        $this->packageManager->sendMaintainerInvitationEmail($invitation);
        self::assertNull($this->packageManager->inviteMaintainer($package, $bob, $alice), 'an open invitation is not sent again');
        self::assertNull($this->packageManager->inviteMaintainer($package, $alice, $alice), 'a maintainer is not invited');

        self::assertFalse($package->isMaintainer($bob));
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'bob@example.org');
        $this->assertEmailTextBodyContains($email, '/packages/vendor/package/maintainer-invitation');
        $this->assertEmailTextBodyNotContains($email, 'alice');
        self::assertSame('1', self::redisCache()->get('maintainer-add:user:'.$bob->getId()));
    }

    public function testInviteMaintainerRenewsAnExpiredInvitation(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);
        $invitation = $this->storeExpiredInvitation($package, $bob, $alice);

        self::assertSame($invitation, $this->packageManager->inviteMaintainer($package, $bob, $alice));
        self::getEM()->flush();

        self::assertFalse($invitation->isExpired());
        self::assertCount(1, self::getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package));
    }

    public function testInviteMaintainerRenewsAnInvitationWhoseInviterIsFrozen(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $carol]);
        $this->store($alice, $carol, $bob, $package);

        $invitation = $this->packageManager->inviteMaintainer($package, $bob, $carol);
        self::assertNotNull($invitation);
        self::getEM()->flush();
        $carol->freeze(UserFreezeReason::Spam);
        self::getEM()->flush();

        self::assertFalse($invitation->isAcceptable());
        self::assertSame([], self::getEM()->getRepository(MaintainerInvitation::class)->findActiveByPackage($package), 'the invitation is not listed as open');
        self::assertSame([], self::getEM()->getRepository(MaintainerInvitation::class)->findActiveByUser($bob));

        self::assertSame($invitation, $this->packageManager->inviteMaintainer($package, $bob, $alice), 'alice can invite bob again');
        self::getEM()->flush();
        self::assertTrue($invitation->isAcceptable());
        self::assertSame($alice, $invitation->invitedBy);
    }

    public function testAcceptMaintainerInvitationAddsTheMaintainer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);
        $this->packageManager->inviteMaintainer($package, $bob, $alice);
        self::getEM()->flush();

        $invitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob);
        self::assertNotNull($invitation);
        $this->packageManager->acceptMaintainerInvitation($invitation);
        self::getEM()->flush();

        self::assertTrue($package->isMaintainer($bob));
        self::assertNull(self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob));
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerAdded->value,
            'packageId' => $package->getId(),
        ]);
        self::assertNotNull($record);
        self::assertSame($bob->getId(), $record->actorId, 'the accepting user is the actor');
        self::assertSame($bob->getId(), $record->userId);
        self::assertSame(['id' => $alice->getId(), 'username' => 'alice'], $record->attributes['invited_by']);
    }

    public function testAcceptMaintainerInvitationRefusesExpiredInvitationsAndFullPackages(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $others = [];
        for ($i = 1; $i < Package::MAX_MAINTAINERS; ++$i) {
            $others[] = self::createUser('other'.$i, 'other'.$i.'@example.org');
        }
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $carol, $package, ...$others);

        $expired = $this->storeExpiredInvitation($package, $bob, $alice);
        try {
            $this->packageManager->acceptMaintainerInvitation($expired);
            self::fail('An expired invitation must be refused');
        } catch (MaintainerChangeException $e) {
            self::assertStringContainsString('This invitation has expired', $e->getMessage());
        }

        $invitation = new MaintainerInvitation($package, $carol, $alice);
        $this->store($invitation);
        // an admin fills the package while the invitation is open
        foreach ($others as $other) {
            $package->addMaintainer($other);
        }

        $this->expectException(MaintainerChangeException::class);
        $this->expectExceptionMessage('A package can have at most 10 maintainers');
        $this->packageManager->acceptMaintainerInvitation($invitation);
    }

    public function testDeclineAndCancelRemoveTheInvitation(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $declined = new MaintainerInvitation($package, $bob, $alice);
        $cancelled = new MaintainerInvitation($package, $carol, $alice);
        $this->store($alice, $bob, $carol, $package, $declined, $cancelled);

        $this->packageManager->declineMaintainerInvitation($declined);
        $this->packageManager->cancelMaintainerInvitation($cancelled, $alice);
        self::getEM()->flush();

        self::assertSame([], self::getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package));
        self::assertSame([$alice], $package->getMaintainers()->toArray());
        $repo = self::getEM()->getRepository(AuditRecord::class);
        self::assertNotNull($repo->findOneBy(['type' => AuditLogEventType::MaintainerInvitationDeclined->value, 'packageId' => $package->getId(), 'actorId' => $bob->getId()]));
        self::assertNotNull($repo->findOneBy(['type' => AuditLogEventType::MaintainerInvitationCancelled->value, 'packageId' => $package->getId(), 'actorId' => $alice->getId()]));
    }

    public function testRemoveMaintainerCancelsTheInvitationsTheySent(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $mallory]);
        $this->store($alice, $mallory, $bob, $carol, $package, new MaintainerInvitation($package, $bob, $mallory), new MaintainerInvitation($package, $carol, $alice));

        $this->packageManager->removeMaintainer($package, $mallory, $alice);
        self::getEM()->flush();

        $remaining = self::getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package);
        self::assertSame(['carol'], array_map(static fn (MaintainerInvitation $invitation) => $invitation->user->getUsername(), $remaining));
    }

    public function testRemoveMaintainerDoesNotCancelExpiredInvitations(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $mallory]);
        $this->store($alice, $mallory, $bob, $package);
        $this->storeExpiredInvitation($package, $bob, $mallory);

        $this->packageManager->removeMaintainer($package, $mallory, $alice);
        self::getEM()->flush();

        self::assertNull(self::getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::MaintainerInvitationCancelled->value, 'packageId' => $package->getId()]));
    }

    public function testTransferPackageByInvitationInvitesNewUsersAndRemovesDroppedMaintainers(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $dave = self::createUser('dave', 'dave@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        // carol is already invited by alice and stays in the list, dave is invited and is dropped from it
        $this->store($alice, $john, $bob, $carol, $dave, $package, new MaintainerInvitation($package, $carol, $alice), new MaintainerInvitation($package, $dave, $john));

        $result = $this->packageManager->transferPackageByInvitation($alice, $package, [$alice, $bob, $carol]);
        self::getEM()->flush();

        self::assertSame([$john], $result['removed']);
        self::assertSame([$bob], $result['invited']);
        self::assertSame([$dave], $result['cancelled']);
        self::assertSame([$alice], array_values($package->getMaintainers()->toArray()));
        $invited = array_map(static fn (MaintainerInvitation $invitation) => $invitation->user->getUsername(), self::getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package));
        self::assertEqualsCanonicalizing(['bob', 'carol'], $invited);

        // john gets the removal notice now. The caller mails bob after the flush, carol is not mailed again.
        $this->assertEmailCount(1);
        self::assertSame(['bob'], array_map(static fn (MaintainerInvitation $invitation) => $invitation->user->getUsername(), $result['invitations']));
        foreach ($result['invitations'] as $invitation) {
            $this->packageManager->sendMaintainerInvitationEmail($invitation);
        }
        $recipients = array_map(static fn ($email) => $email->getHeaders()->get('To')?->getBodyAsString(), $this->getMailerMessages());
        self::assertEqualsCanonicalizing(['bob@example.org', 'john@example.org'], $recipients);
        $this->assertAuditLogWasCreated($package, ['alice', 'john'], ['alice'], $alice);
    }

    public function testTransferPackageByInvitationSendsAgainTheInvitationsOfRemovedMaintainers(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $invitation = new MaintainerInvitation($package, $carol, $john);
        $this->store($alice, $john, $carol, $package, $invitation);

        $result = $this->packageManager->transferPackageByInvitation($alice, $package, [$alice, $carol]);
        self::getEM()->flush();

        self::assertSame([$john], $result['removed']);
        self::assertSame([$carol], $result['invited'], 'john is removed, so alice invites carol again');
        self::assertSame([$invitation], $result['invitations'], 'the row is reused');
        self::assertSame($alice, $invitation->invitedBy);

        $this->packageManager->acceptMaintainerInvitation($invitation);
        self::getEM()->flush();
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::MaintainerAdded->value, 'packageId' => $package->getId()]);
        self::assertNotNull($record);
        self::assertSame(['id' => $alice->getId(), 'username' => 'alice'], $record->attributes['invited_by'], 'the removed john is not credited');
    }

    public function testTransferPackageByInvitationToOnlyNewUsersRemovesOnTheFirstAcceptance(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $this->store($alice, $john, $bob, $carol, $package);

        $result = $this->packageManager->transferPackageByInvitation($alice, $package, [$bob, $carol]);
        self::getEM()->flush();

        self::assertSame([], $result['removed']);
        self::assertSame([$bob, $carol], $result['invited']);
        self::assertSame([$alice, $john], $result['removalPending']);
        self::assertSame([$alice, $john], array_values($package->getMaintainers()->toArray()), 'nobody is removed before an acceptance');
        self::assertNull(self::getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageTransferred->value, 'packageId' => $package->getId()]));
        self::assertCount(2, $result['invitations']);
        $this->assertEmailCount(0, message: 'the caller mails the invitations after the flush');

        $repo = self::getEM()->getRepository(MaintainerInvitation::class);
        $this->packageManager->acceptMaintainerInvitation($repo->findOneByPackageAndUser($package, $bob) ?? self::fail());
        self::getEM()->flush();

        self::assertSame([$bob], array_values($package->getMaintainers()->toArray()));
        // john gets the removal notice, alice started the transfer and is not mailed
        $this->assertEmailCount(1);
        $removal = $this->getMailerMessage(0);
        self::assertNotNull($removal);
        $this->assertEmailHeaderSame($removal, 'To', 'john@example.org');
        $this->assertAuditLogWasCreated($package, ['alice', 'john'], ['bob'], $bob);

        // carol's invitation stays open but no longer removes anyone
        $carolsInvitation = $repo->findOneByPackageAndUser($package, $carol);
        self::assertNotNull($carolsInvitation);
        self::assertFalse($carolsInvitation->completesTransfer());
        $this->packageManager->acceptMaintainerInvitation($carolsInvitation);
        self::getEM()->flush();
        self::assertEqualsCanonicalizing(['bob', 'carol'], array_values(array_map(static fn (User $user) => $user->getUsername(), $package->getMaintainers()->toArray())));
    }

    public function testTransferPackageByInvitationIgnoresDuplicateUsers(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        $result = $this->packageManager->transferPackageByInvitation($alice, $package, [$alice, $bob, $bob]);
        self::getEM()->flush();

        self::assertSame([$bob], $result['invited']);
        self::assertCount(1, $result['invitations']);
        self::assertCount(1, self::getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package));
    }

    public function testAcceptMaintainerInvitationFailsWhenTheInviterIsFrozen(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        $this->packageManager->inviteMaintainer($package, $bob, $alice);
        self::getEM()->flush();
        $alice->freeze(UserFreezeReason::Temporary);

        $invitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob) ?? self::fail();
        try {
            $this->packageManager->acceptMaintainerInvitation($invitation);
            self::fail('Expected a MaintainerChangeException');
        } catch (MaintainerChangeException $e) {
            self::assertStringContainsString('This invitation is no longer valid', $e->getMessage());
        }
        self::assertFalse($package->isMaintainer($bob));
    }

    public function testAcceptingATransferCancelsInvitationsSentByRemovedMaintainers(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $this->store($alice, $john, $bob, $mallory, $package);

        $this->packageManager->transferPackageByInvitation($alice, $package, [$bob]);
        self::getEM()->flush();
        // john invites mallory while the transfer that removes john is pending
        $this->packageManager->inviteMaintainer($package, $mallory, $john);
        self::getEM()->flush();

        $repo = self::getEM()->getRepository(MaintainerInvitation::class);
        $this->packageManager->acceptMaintainerInvitation($repo->findOneByPackageAndUser($package, $bob) ?? self::fail());
        self::getEM()->flush();

        self::assertSame([$bob], array_values($package->getMaintainers()->toArray()));
        self::assertNull($repo->findOneByPackageAndUser($package, $mallory));
    }

    public function testTransferPackageByInvitationKeepingAMaintainerRemovesNow(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $this->store($alice, $john, $bob, $package);

        $result = $this->packageManager->transferPackageByInvitation($alice, $package, [$john, $bob]);
        self::getEM()->flush();

        self::assertSame([$alice], $result['removed']);
        self::assertSame([], $result['removalPending']);
        self::assertSame([$john], array_values($package->getMaintainers()->toArray()));
        $invitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob);
        self::assertNotNull($invitation);
        self::assertFalse($invitation->completesTransfer());
    }

    public function testANewTransferReplacesAPendingTransfer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $carol, $package);

        $this->packageManager->transferPackageByInvitation($alice, $package, [$bob]);
        self::getEM()->flush();
        // alice changes her mind: she stays and only invites bob and carol
        $this->packageManager->transferPackageByInvitation($alice, $package, [$alice, $bob, $carol]);
        self::getEM()->flush();

        $repo = self::getEM()->getRepository(MaintainerInvitation::class);
        $bobsInvitation = $repo->findOneByPackageAndUser($package, $bob);
        self::assertNotNull($bobsInvitation);
        self::assertFalse($bobsInvitation->completesTransfer());

        $this->packageManager->acceptMaintainerInvitation($bobsInvitation);
        self::getEM()->flush();
        self::assertEqualsCanonicalizing(['alice', 'bob'], array_map(static fn (User $user) => $user->getUsername(), $package->getMaintainers()->toArray()));
    }

    public function testAPendingTransferFromAFullPackageCanBeAccepted(): void
    {
        $maintainers = [];
        for ($i = 0; $i < Package::MAX_MAINTAINERS; ++$i) {
            $maintainers[] = self::createUser('maintainer'.$i, 'maintainer'.$i.'@example.org');
        }
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: $maintainers);
        $this->store($bob, $package, ...$maintainers);

        $this->packageManager->transferPackageByInvitation($maintainers[0], $package, [$bob]);
        self::getEM()->flush();
        $this->packageManager->acceptMaintainerInvitation(self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob) ?? self::fail());
        self::getEM()->flush();

        self::assertSame([$bob], array_values($package->getMaintainers()->toArray()));
    }

    public function testTransferPackageByInvitationAppliesTheAddMaintainerGuards(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $john = self::createUser('john', 'john@example.org');
        $disabled = self::createUser('disabled', 'disabled@example.org', enabled: false);
        $limited = self::createUser('limited', 'limited@example.org');
        $others = [];
        for ($i = 0; $i < Package::MAX_MAINTAINERS; ++$i) {
            $others[] = self::createUser('other'.$i, 'other'.$i.'@example.org');
        }
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice, $john]);
        $this->store($alice, $john, $disabled, $limited, $package, ...$others);
        self::redisCache()->set('maintainer-add:user:'.$limited->getId(), 20);

        foreach ([
            'Inactive accounts can not be added as maintainers' => [$alice, $disabled],
            'Too many maintainer additions, try again later' => [$alice, $limited],
            'A package can have at most 10 maintainers' => [$alice, ...$others],
        ] as $message => $newMaintainers) {
            try {
                $this->packageManager->transferPackageByInvitation($alice, $package, $newMaintainers);
                self::fail('Expected the transfer to be refused: '.$message);
            } catch (MaintainerChangeException $e) {
                self::assertSame($message, $e->getMessage());
            }
            self::assertSame([$alice, $john], array_values($package->getMaintainers()->toArray()));
        }
        $this->assertEmailCount(0);
    }

    private function storeExpiredInvitation(Package $package, User $invitee, User $inviter): MaintainerInvitation
    {
        $invitation = new MaintainerInvitation($package, $invitee, $inviter);
        $this->store($invitation);
        self::getEM()->getConnection()->executeStatement(
            'UPDATE maintainer_invitation SET expiresAt = :expiresAt WHERE id = :id',
            ['expiresAt' => new \DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'), 'id' => $invitation->id],
        );
        self::getEM()->refresh($invitation);

        return $invitation;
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

    public function testRemoveMaintainerLetsAdminsRemoveTheLastMaintainer(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $admin = self::createUser('admin', 'admin@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $admin, $package);

        self::assertTrue($this->packageManager->removeMaintainer($package, $alice, $admin, allowLastMaintainer: true));
        self::getEM()->flush();

        self::assertTrue($package->getMaintainers()->isEmpty());
        self::assertNotNull(self::getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::MaintainerRemoved->value, 'packageId' => $package->getId()]));
    }

    public function testTransferPackageByInvitationRemoveNowLeavesThePackageWithoutMaintainers(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $admin = self::createUser('admin', 'admin@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $admin, $bob, $package);

        $result = $this->packageManager->transferPackageByInvitation($admin, $package, [$bob], removeCurrentMaintainersNow: true);
        self::getEM()->flush();

        self::assertSame([$alice], $result['removed']);
        self::assertSame([$bob], $result['invited']);
        self::assertSame([], $result['removalPending']);
        self::assertTrue($package->getMaintainers()->isEmpty());
        $this->assertAuditLogWasCreated($package, ['alice'], [], $admin);

        $invitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob);
        self::assertNotNull($invitation);
        self::assertFalse($invitation->completesTransfer());

        $this->packageManager->acceptMaintainerInvitation($invitation);
        self::getEM()->flush();
        self::assertSame([$bob], array_values($package->getMaintainers()->toArray()));
    }

    public function testTransferPackageByInvitationFromTheCommandWorksWithoutAUser(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $limited = self::createUser('limited', 'limited@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $limited, $package);
        self::redisCache()->set('maintainer-add:user:'.$limited->getId(), 20);

        // The command is not rate limited and sends its own email.
        $result = $this->packageManager->transferPackageByInvitation(null, $package, [$limited], byPackagistAdmin: true);
        self::getEM()->flush();

        self::assertSame([$limited], $result['invited']);
        self::assertSame([$alice], $result['removalPending']);
        $this->assertEmailCount(0);
        self::assertSame('20', self::redisCache()->get('maintainer-add:user:'.$limited->getId()));

        $invitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $limited);
        self::assertNotNull($invitation);
        self::assertTrue($invitation->invitedByPackagistAdmin);

        $this->packageManager->acceptMaintainerInvitation($invitation);
        self::getEM()->flush();

        self::assertSame([$limited], array_values($package->getMaintainers()->toArray()));
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageTransferred->value, 'packageId' => $package->getId()]);
        self::assertNotNull($record);
        self::assertSame(['id' => $limited->getId(), 'username' => 'limited'], $record->attributes['actor']);
        self::assertSame('packagist-admin', $record->attributes['invited_by']);
    }

    public function testTransferPackageByInvitationWithoutAUserNeedsTheAdminFlag(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        $this->expectException(\LogicException::class);
        $this->packageManager->transferPackageByInvitation(null, $package, [$bob]);
    }

    public function testAcceptMaintainerInvitationFailsWhenTheInviterIsDeleted(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $deleted = self::createUser('deleted', 'deleted@example.org');
        $package = self::createPackage('vendor/package', 'https://github.com/vendor/package', maintainers: [$alice]);
        $this->store($alice, $bob, $deleted, $package, new MaintainerInvitation($package, $bob, $deleted));

        $em = self::getEM();
        $em->remove($deleted);
        $em->flush();
        $em->clear();

        $invitation = $em->getRepository(MaintainerInvitation::class)->findOneBy(['user' => $bob->getId()]);
        self::assertNotNull($invitation);
        self::assertNull($invitation->invitedBy);
        self::assertFalse($invitation->invitedByPackagistAdmin);

        $this->expectException(MaintainerChangeException::class);
        $this->expectExceptionMessage('This invitation is no longer valid');
        $this->packageManager->acceptMaintainerInvitation($invitation);
    }

    public function testSendMaintainerInvitationsEmailSendsOneEmailForManyPackages(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $first = self::createPackage('vendor/first', 'https://github.com/vendor/first', maintainers: [$alice]);
        $second = self::createPackage('vendor/second', 'https://github.com/vendor/second', maintainers: [$alice]);
        $invitations = [new MaintainerInvitation($second, $bob, null, invitedByPackagistAdmin: true), new MaintainerInvitation($first, $bob, null, invitedByPackagistAdmin: true)];
        $this->store($alice, $bob, $first, $second, ...$invitations);

        self::assertTrue($this->packageManager->sendMaintainerInvitationsEmail($bob, $invitations));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage(0);
        self::assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'bob@example.org');
        $this->assertEmailHeaderSame($email, 'Subject', 'You have been invited to maintain 2 packages');
        $this->assertEmailTextBodyContains($email, "- vendor/first\n- vendor/second");
        $this->assertEmailTextBodyContains($email, '/profile/');
    }

    /**
     * @param array<string> $oldMaintainers
     * @param array<string> $newMaintainers
     */
    private function assertAuditLogWasCreated(Package $package, array $oldMaintainers, array $newMaintainers, ?User $actor = null): void
    {
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PackageTransferred->value,
            'packageId' => $package->getId(),
            'actorId' => $actor?->getId(),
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
