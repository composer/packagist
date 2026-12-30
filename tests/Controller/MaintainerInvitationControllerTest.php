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

namespace App\Tests\Controller;

use App\Entity\AuditRecord;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Log\AuditLogEventType;
use App\Tests\IntegrationTestCase;

class MaintainerInvitationControllerTest extends IntegrationTestCase
{
    public function testOpeningTheEmailLinkChangesNothing(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('You have been invited to become a maintainer of', $crawler->text());
        self::assertCount(1, $crawler->selectButton('Accept invitation'));
        self::assertCount(1, $crawler->selectButton('Decline'));
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testTheEmailLinkAsksAnonymousVisitorsToLogIn(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();

        $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testAcceptingMakesTheUserAMaintainer(): void
    {
        [$package, $alice, $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        $this->client->submit($crawler->selectButton('Accept invitation')->form());

        self::assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('You are now a maintainer of test/pkg.', $crawler->filter('.flash-container')->text());

        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $bob = $em->getRepository(User::class)->find($bob->getId());
        self::assertTrue($package->isMaintainer($bob));
        self::assertNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob));
        // bob accepts in this request, so the record names bob as the actor next to bob's IP.
        $record = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerAdded->value,
            'packageId' => $package->getId(),
            'actorId' => $bob->getId(),
            'userId' => $bob->getId(),
        ]);
        self::assertNotNull($record);
        self::assertSame(['id' => $alice->getId(), 'username' => 'alice'], $record->attributes['invited_by']);
    }

    public function testDecliningRemovesTheInvitation(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        $this->client->submit($crawler->selectButton('Decline')->form());

        self::assertResponseRedirects('/packages/test/pkg');

        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $bob = $em->getRepository(User::class)->find($bob->getId());
        self::assertFalse($package->isMaintainer($bob));
        self::assertNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $bob));
        self::assertNotNull($em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerInvitationDeclined->value,
            'packageId' => $package->getId(),
            'actorId' => $bob->getId(),
        ]));
    }

    public function testAcceptingWithoutAValidCsrfTokenIsRefused(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $this->client->request('POST', '/packages/test/pkg/maintainer-invitation/accept', ['token' => 'invalid']);

        self::assertResponseRedirects('/packages/test/pkg/maintainer-invitation');
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testOtherUsersCanNotAcceptTheInvitation(): void
    {
        [$package, $alice, $bob] = $this->packageWithInvitation();
        $mallory = self::createUser('mallory', 'mallory@example.org');
        // mallory's own invitation to another package gives her a valid CSRF token
        $other = self::createPackage('test/other', 'https://example.com/test/other', maintainers: [$alice]);
        $this->store($mallory, $other, new MaintainerInvitation($other, $mallory, $alice));

        $this->client->loginUser($mallory);
        $token = $this->invitationToken('test/other');
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('You have no open invitation to maintain', $crawler->text());
        self::assertCount(0, $crawler->selectButton('Accept invitation'));

        $this->client->request('POST', '/packages/test/pkg/maintainer-invitation/accept', ['token' => $token]);
        self::assertResponseRedirects('/packages/test/pkg/maintainer-invitation');

        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        self::assertFalse($package->isMaintainer($em->getRepository(User::class)->find($mallory->getId())));
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testExpiredInvitationsCanNotBeAccepted(): void
    {
        [$package, , $bob, $invitation] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        // the page is opened before the invitation expires, and the form is sent after
        $token = $this->invitationToken('test/pkg');
        self::getEM()->getConnection()->executeStatement(
            'UPDATE maintainer_invitation SET expiresAt = :expiresAt WHERE id = :id',
            ['expiresAt' => new \DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'), 'id' => $invitation->id],
        );

        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        self::assertStringContainsString('has expired', $crawler->text());
        self::assertCount(0, $crawler->selectButton('Accept invitation'));

        $this->client->request('POST', '/packages/test/pkg/maintainer-invitation/accept', ['token' => $token]);
        self::assertResponseRedirects('/packages/test/pkg/maintainer-invitation');

        $em = self::getEM();
        $em->clear();
        self::assertFalse($em->getRepository(Package::class)->find($package->getId())->isMaintainer($em->getRepository(User::class)->find($bob->getId())));
    }

    public function testInvitationsFromAFrozenInviterAreNotOffered(): void
    {
        [$package, $alice, $bob] = $this->packageWithInvitation();
        $alice->freeze(UserFreezeReason::Spam);
        self::getEM()->flush();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        self::assertStringContainsString('is no longer valid', $crawler->text());
        self::assertCount(0, $crawler->selectButton('Accept invitation'));

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertCount(0, $crawler->filter('.maintainer-invitation'));

        $crawler = $this->client->request('GET', '/profile/');
        self::assertCount(0, $crawler->filter('.maintainer-invitations'));
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testInvitationsToFrozenPackagesCanNotBeAccepted(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();
        $package->freeze(PackageFreezeReason::Spam);
        self::getEM()->flush();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        $this->client->submit($crawler->selectButton('Accept invitation')->form());

        self::assertResponseRedirects('/packages/test/pkg/maintainer-invitation');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('This package is frozen', $crawler->filter('.flash-container')->text());
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testThePackagePageOffersTheInvitation(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.maintainer-invitation'));

        $this->client->submit($crawler->filter('.maintainer-invitation')->selectButton('Accept invitation')->form());
        self::assertResponseRedirects('/packages/test/pkg');

        $em = self::getEM();
        $em->clear();
        self::assertTrue($em->getRepository(Package::class)->find($package->getId())->isMaintainer($em->getRepository(User::class)->find($bob->getId())));
    }

    public function testTheProfileListsOpenInvitations(): void
    {
        [, , $bob] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        self::assertSame('/packages/test/pkg/maintainer-invitation', $crawler->filter('.maintainer-invitations a')->attr('href'));
    }

    public function testTheProfileAcceptsAllInvitationsByDefault(): void
    {
        [$first, $alice, $bob] = $this->packageWithInvitation();
        $second = self::createPackage('test/second', 'https://example.com/test/second', maintainers: [$alice]);
        $this->store($second, new MaintainerInvitation($second, $bob, $alice));

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/profile/');
        $this->client->submit($crawler->selectButton('Accept selected invitations')->form());

        self::assertResponseRedirects('/profile/');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('You are now a maintainer of test/pkg, test/second.', $crawler->filter('.flash-container')->text());
        self::assertCount(0, $crawler->filter('.maintainer-invitations'));

        $em = self::getEM();
        $em->clear();
        $bob = $em->getRepository(User::class)->find($bob->getId());
        self::assertTrue($em->getRepository(Package::class)->find($first->getId())->isMaintainer($bob));
        self::assertTrue($em->getRepository(Package::class)->find($second->getId())->isMaintainer($bob));
    }

    public function testTheProfileDoesNotSelectTransfersByDefault(): void
    {
        [$first, $alice, $bob, $firstInvitation] = $this->packageWithInvitation();
        $second = self::createPackage('test/second', 'https://example.com/test/second', maintainers: [$alice]);
        $transfer = new MaintainerInvitation($second, $bob, $alice);
        $transfer->setMaintainersToRemove([$alice]);
        $this->store($second, $transfer);

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/profile/');
        self::assertNotNull($crawler->filter('#maintainer-invitation-'.$firstInvitation->id)->attr('checked'));
        self::assertNull($crawler->filter('#maintainer-invitation-'.$transfer->id)->attr('checked'), 'accepting removes alice, so bob must select it');
        self::assertStringContainsString('Accepting removes the current maintainers: alice', $crawler->filter('.pending-transfer')->text());
    }

    public function testTheProfileAcceptsOnlyTheSelectedInvitations(): void
    {
        [$first, $alice, $bob] = $this->packageWithInvitation();
        $second = self::createPackage('test/second', 'https://example.com/test/second', maintainers: [$alice]);
        $this->store($second, new MaintainerInvitation($second, $bob, $alice));

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/profile/');
        $form = $crawler->selectButton('Accept selected invitations')->form();
        $firstInvitation = self::getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($first, $bob);
        self::assertNotNull($firstInvitation);
        $crawler->filter('#maintainer-invitation-'.$firstInvitation->id)->getNode(0)?->removeAttribute('checked');
        $form = $crawler->selectButton('Accept selected invitations')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/profile/');
        $this->assertInvitationIsOpen($first, $bob);
        $em = self::getEM();
        $bob = $em->getRepository(User::class)->find($bob->getId());
        self::assertTrue($em->getRepository(Package::class)->find($second->getId())->isMaintainer($bob));
    }

    public function testAcceptingFromTheProfileIgnoresInvitationsOfOtherUsers(): void
    {
        [$package, $alice, $bob, $invitation] = $this->packageWithInvitation();
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $other = self::createPackage('test/other', 'https://example.com/test/other', maintainers: [$alice]);
        $this->store($mallory, $other, new MaintainerInvitation($other, $mallory, $alice));

        // mallory has an invitation of her own, so her profile page has the form and its token
        $this->client->loginUser($mallory);
        $crawler = $this->client->request('GET', '/profile/');
        $token = (string) $crawler->filter('.maintainer-invitations-form input[name="token"]')->attr('value');
        $this->client->request('POST', '/profile/maintainer-invitations/accept', [
            'token' => $token,
            'invitations' => [(string) $invitation->id],
        ]);

        self::assertResponseRedirects('/profile/');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Select at least one invitation to accept.', $crawler->filter('.flash-container')->text());
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testAcceptingFromTheProfileWithoutAValidCsrfTokenIsRefused(): void
    {
        [$package, , $bob, $invitation] = $this->packageWithInvitation();

        $this->client->loginUser($bob);
        $this->client->request('POST', '/profile/maintainer-invitations/accept', [
            'token' => 'invalid',
            'invitations' => [(string) $invitation->id],
        ]);

        self::assertResponseRedirects('/profile/');
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testMaintainersCanCancelAnInvitation(): void
    {
        [$package, $alice, $bob] = $this->packageWithInvitation();

        $this->client->loginUser($alice);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertStringContainsString('bob', $crawler->filter('.pending-maintainer-invitations')->text());
        $this->client->submit($crawler->filter('.pending-maintainer-invitations')->selectButton('Cancel')->form());

        self::assertResponseRedirects('/packages/test/pkg');

        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        self::assertNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $em->getRepository(User::class)->find($bob->getId())));
        self::assertNotNull($em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerInvitationCancelled->value,
            'packageId' => $package->getId(),
            'actorId' => $alice->getId(),
        ]));
    }

    public function testNonMaintainersCanNotCancelAnInvitation(): void
    {
        [$package, , $bob, $invitation] = $this->packageWithInvitation();
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $this->store($mallory);

        $this->client->loginUser($mallory);
        $this->client->request('POST', '/packages/test/pkg/maintainer-invitations/'.$invitation->id.'/cancel', ['token' => 'any']);

        self::assertResponseStatusCodeSame(403);
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testMaintainersOfAnotherPackageCanNotCancelAnInvitation(): void
    {
        [$package, , $bob, $invitation] = $this->packageWithInvitation();
        $mallory = self::createUser('mallory', 'mallory@example.org');
        $otherPackage = self::createPackage('test/other', 'https://example.com/test/other', maintainers: [$mallory]);
        $this->store($mallory, $otherPackage);

        $this->client->loginUser($mallory);
        $this->client->request('POST', '/packages/test/other/maintainer-invitations/'.$invitation->id.'/cancel', ['token' => 'any']);

        self::assertResponseStatusCodeSame(404);
        $this->assertInvitationIsOpen($package, $bob);
    }

    public function testAcceptingNeedsARecentConfirmationOnAProtectedAccount(): void
    {
        [$package, , $bob, $invitation] = $this->packageWithInvitation();
        $this->loginWithAdvancedAccountProtection($bob);
        $this->proveRecentConfirmation($bob, hardware: false);
        $token = $this->invitationToken('test/pkg');

        foreach ([
            '/packages/test/pkg/maintainer-invitation/accept' => ['token' => $token],
            '/profile/maintainer-invitations/accept' => ['token' => $token, 'invitations' => [$invitation->id]],
        ] as $path => $parameters) {
            $this->client->request('POST', $path, $parameters);
            self::assertResponseRedirects();
            self::assertStringContainsString('/confirm', (string) $this->client->getResponse()->headers->get('Location'), $path);
            $this->assertInvitationIsOpen($package, $bob);
        }

        $this->proveRecentConfirmation($bob);
        $this->client->request('POST', '/packages/test/pkg/maintainer-invitation/accept', ['token' => $token]);

        self::assertResponseRedirects('/packages/test/pkg');
        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        self::assertTrue($package->isMaintainer($em->getRepository(User::class)->find($bob->getId())));
    }

    public function testDecliningNeedsNoConfirmationOnAProtectedAccount(): void
    {
        [$package, , $bob] = $this->packageWithInvitation();
        $this->loginWithAdvancedAccountProtection($bob);
        $this->proveRecentConfirmation($bob, hardware: false);

        $this->client->request('POST', '/packages/test/pkg/maintainer-invitation/decline', ['token' => $this->invitationToken('test/pkg')]);

        self::assertResponseRedirects('/packages/test/pkg');
        $em = self::getEM();
        $em->clear();
        self::assertNull($em->getRepository(MaintainerInvitation::class)->findOneBy(['package' => $package->getId()]));
    }

    public function testAProtectedMaintainerSeesInvitationsButNeedsAConfirmationToCancelThem(): void
    {
        [$package, $alice, $bob] = $this->packageWithInvitation();
        $this->loginWithAdvancedAccountProtection($alice);
        $this->proveRecentConfirmation($alice, hardware: false);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertStringContainsString('bob', $crawler->filter('.pending-maintainer-invitations')->text());
        $this->client->submit($crawler->filter('.pending-maintainer-invitations')->selectButton('Cancel')->form());

        self::assertResponseRedirects();
        self::assertStringContainsString('/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertInvitationIsOpen($package, $bob);
    }

    /**
     * @return array{Package, User, User, MaintainerInvitation}
     */
    private function packageWithInvitation(): array
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$alice]);
        $invitation = new MaintainerInvitation($package, $bob, $alice);
        $this->store($alice, $bob, $package, $invitation);

        return [$package, $alice, $bob, $invitation];
    }

    private function assertInvitationIsOpen(Package $package, User $invitee): void
    {
        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $invitee = $em->getRepository(User::class)->find($invitee->getId());
        self::assertFalse($package->isMaintainer($invitee));
        self::assertNotNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $invitee));
    }

    /**
     * Reads the accept/decline CSRF token of the logged-in client from an invitation page that
     * shows the buttons.
     */
    private function invitationToken(string $packageName): string
    {
        $crawler = $this->client->request('GET', '/packages/'.$packageName.'/maintainer-invitation');

        return (string) $crawler->filter('input[name="token"]')->attr('value');
    }
}
