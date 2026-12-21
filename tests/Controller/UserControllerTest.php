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
use App\Entity\Job;
use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Log\AuditLogEventType;
use App\Tests\IntegrationTestCase;
use App\Tests\Mock\TotpAuthenticatorStub;
use PHPUnit\Framework\Attributes\TestWith;

class UserControllerTest extends IntegrationTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testEnableTwoFactorCode(bool $admin): void
    {
        $user = self::createUser(roles: $admin ? ['ROLE_ADMIN'] : []);
        $this->store($user);

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', \sprintf('/users/%s/totp/enable', $user->getUsername()));
        if ($admin) {
            // Elevated accounts must turn on Advanced Account Protection, which replaces authenticator apps
            $this->assertResponseRedirects('/profile/security/advanced-account-protection');
            self::getEM()->clear();
            self::assertFalse(self::getEM()->getRepository(User::class)->find($user->getId())?->isTotpAuthenticationEnabled());

            return;
        }

        $form = $crawler->selectButton('Enable authenticator app')->form();
        $form->setValues([
            'enable_totp_auth[code]' => 123456,
        ]);

        $crawler = $this->client->submit($form);
        $this->assertResponseStatusCodeSame(422);

        $form = $crawler->selectButton('Enable authenticator app')->form();
        $form->setValues([
            'enable_totp_auth[code]' => TotpAuthenticatorStub::MOCKED_VALID_CODE,
        ]);

        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);
        $crawler = $this->client->followRedirect();
        $backupCode = $crawler->filter('.two-factor-backup-code');
        self::assertCount($admin ? 0 : 1, $backupCode);

        $em = self::getEM();
        $em->clear();
        $storedUser = $em->getRepository(User::class)->find($user->getId());
        self::assertNotNull($storedUser);
        self::assertTrue($storedUser->isTotpAuthenticationEnabled());
        if ($admin) {
            self::assertNull($em->getConnection()->fetchOne('SELECT backupCode FROM fos_user WHERE id = ?', [$storedUser->getId()]));
        } else {
            self::assertTrue($storedUser->isBackupCode($backupCode->text()));
        }

        $crawler = $this->client->request('GET', '/profile/security/verify-totp');
        $this->client->submit($crawler->selectButton('Confirm identity')->form(), ['verify_totp[code]' => TotpAuthenticatorStub::MOCKED_VALID_CODE]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="verify_totp"]', 'Invalid authenticator code');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDeleteUserAsAdmin(bool $deletedByAdmin): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $bob);

        $userId = $bob->getId();

        $actor = $deletedByAdmin ? $admin : $bob;
        $actorName = $actor->getUsernameCanonical();
        if ($deletedByAdmin) {
            $this->loginWithAdvancedAccountProtection($actor);
        } else {
            $this->client->loginUser($actor);
        }
        $crawler = $this->client->request('GET', '/users/bob/');
        $form = $crawler->selectButton('Delete Account Permanently')->form();

        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $deletedUser = $em->getRepository(User::class)->findOneBy(['username' => 'bob']);
        $this->assertNull($deletedUser);

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::UserDeleted->value, 'userId' => $userId]);
        $this->assertNotNull($record);
        $this->assertSame('bob', $record->attributes['user']['username'] ?? null);
        $this->assertSame($actorName, $record->attributes['actor']['username'] ?? null);
    }

    public function testFreezeAndUnfreezeUserAsAdmin(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $bob);
        $userId = $bob->getId();

        $this->loginWithAdvancedAccountProtection($admin);

        // Freeze
        $crawler = $this->client->request('GET', '/users/bob/');

        $freezePackagesLabel = $crawler->filter('#freeze-user-modal label[for="freeze_freezePackages"]');
        $this->assertCount(1, $freezePackagesLabel, 'admins may act on packages, so the checkbox should render');
        $this->assertSame(
            "Also act on the user's packages",
            trim($freezePackagesLabel->text()),
            'the freezePackages checkbox must render its label (set on FreezeType)',
        );

        $form = $crawler->filter('#freeze-user-modal form')->form();
        $form['freeze[reason]'] = 'bad_actor';
        $form['freeze[reasonText]'] = 'malware author';
        $form['freeze[internalReason]'] = 'ticket #99';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $bob = $em->getRepository(User::class)->find($userId);
        $this->assertSame(UserFreezeReason::BadActor, $bob->getFreezeReason());

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::UserFrozen->value, 'userId' => $userId]);
        $this->assertNotNull($record);
        $this->assertSame('bad_actor', $record->attributes['reason'] ?? null);
        $this->assertSame('malware author', $record->attributes['reasonText'] ?? null);
        $this->assertSame('ticket #99', $record->attributes['internalReason'] ?? null);
        $this->assertSame('admin', $record->attributes['actor']['username'] ?? null);

        // Unfreeze
        $crawler = $this->client->request('GET', '/users/bob/');
        $form = $crawler->filter('#unfreeze-user-modal form')->form();
        $form['unfreeze[reasonText]'] = 'appeal accepted';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);

        $em->clear();
        $bob = $em->getRepository(User::class)->find($userId);
        $this->assertFalse($bob->isFrozen());

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::UserUnfrozen->value, 'userId' => $userId]);
        $this->assertNotNull($record);
        $this->assertSame('appeal accepted', $record->attributes['reasonText'] ?? null);
    }

    public function testCannotFreezeSelf(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $this->store($admin);
        $adminId = $admin->getId();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/users/admin/');
        $form = $crawler->filter('#freeze-user-modal form')->form();
        $form['freeze[reason]'] = 'spam';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $admin = $em->getRepository(User::class)->find($adminId);
        $this->assertFalse($admin->isFrozen());
    }

    public function testFreezeAsSpamWithPurgeSchedulesPackagePurge(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_USERS', 'ROLE_DISABLE_PACKAGES']);
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/bobpkg', 'https://example.org/bobpkg', maintainers: [$bob]);
        $this->store($mod, $bob, $package);
        $userId = $bob->getId();

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/users/bob/');
        $form = $crawler->filter('#freeze-user-modal form')->form();
        $form['freeze[reason]'] = 'spam';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $this->assertSame(UserFreezeReason::Spam, $em->getRepository(User::class)->find($userId)->getFreezeReason());

        $job = $em->getRepository(Job::class)->findOneBy(['type' => 'package:purge']);
        $this->assertNotNull($job, 'a package:purge job should be scheduled');
        $this->assertSame('test/bobpkg', $job->getPayload()['name']);

        // Freezing the package must be recorded in the audit log (it goes through the entity so
        // PackageListener records the transition).
        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen->value]);
        $this->assertNotNull($record, 'a PackageFrozen audit record should be created');
        $this->assertSame('test/bobpkg', $record->attributes['name'] ?? null);
        $this->assertSame('spam', $record->attributes['reason'] ?? null);
    }

    public function testModeratorWithoutDisableUsersCannotFreeze(): void
    {
        // Freezing an account requires ROLE_DISABLE_USERS; a package-only moderator is denied.
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($mod, $bob);
        $userId = $bob->getId();

        $this->client->loginUser($mod);
        $this->client->request('POST', '/users/bob/freeze', ['freeze' => ['_token' => 'x', 'reason' => 'spam']]);
        $this->assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        $this->assertFalse(self::getEM()->getRepository(User::class)->find($userId)->isFrozen());
    }

    public function testModeratorWithoutDisableUsersCannotUnfreeze(): void
    {
        // Unfreezing an account requires ROLE_DISABLE_USERS; a package-only moderator is denied.
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $bob = self::createUser('bob', 'bob@example.org');
        $bob->freeze(UserFreezeReason::BadActor);
        $this->store($mod, $bob);
        $userId = $bob->getId();

        $this->client->loginUser($mod);
        // The permission is enforced by the IsGranted attribute, so a bare POST is enough for the 403.
        $this->client->request('POST', '/users/bob/unfreeze', ['unfreeze' => ['_token' => 'x']]);
        $this->assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        $this->assertTrue(self::getEM()->getRepository(User::class)->find($userId)->isFrozen());
    }

    public function testGrantAndRemoveBetaAccessAsAdmin(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $bob);
        $userId = $bob->getId();

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/users/bob/');
        $this->client->submit($crawler->filter('[data-test="beta-access-form"]')->selectButton('Grant')->form());
        $this->assertResponseRedirects('/users/bob/');

        $em = self::getEM();
        $em->clear();
        $this->assertTrue($em->getRepository(User::class)->find($userId)->hasRole('ROLE_BETA_USER'));

        $crawler = $this->client->request('GET', '/users/bob/');
        $this->client->submit($crawler->filter('[data-test="beta-access-form"]')->selectButton('Remove')->form());
        $this->assertResponseRedirects('/users/bob/');

        $em->clear();
        $this->assertFalse($em->getRepository(User::class)->find($userId)->hasRole('ROLE_BETA_USER'));
    }

    public function testRemovingBetaRoleFromAdminSaysTheyKeepAccess(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $otherAdmin = self::createUser('otheradmin', 'otheradmin@example.org', roles: ['ROLE_ADMIN', 'ROLE_BETA_USER']);
        $this->store($admin, $otherAdmin);

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/users/otheradmin/');
        $this->client->submit($crawler->filter('[data-test="beta-access-form"]')->selectButton('Remove')->form());
        $this->assertResponseRedirects('/users/otheradmin/');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('body', 'who still has beta access through their other roles');
        $this->assertSelectorTextContains('[data-test="beta-access-badge"]', 'Yes');

        self::getEM()->clear();
        $this->assertFalse(self::getEM()->getRepository(User::class)->find($otherAdmin->getId())->hasRole('ROLE_BETA_USER'));
    }

    public function testInheritedBetaAccessShowsBadgeWithoutToggle(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $otherAdmin = self::createUser('otheradmin', 'otheradmin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $otherAdmin, $bob);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->client->request('GET', '/users/otheradmin/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-test="beta-access-badge"]', 'Yes');
        $this->assertSelectorNotExists('[data-test="beta-access-form"]');

        // Granting the role directly would change nothing, so it is refused
        $crawler = $this->client->request('GET', '/users/bob/');
        $this->assertSelectorTextContains('[data-test="beta-access-badge"]', 'No');
        $token = $crawler->filter('[data-test="beta-access-form"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/users/otheradmin/beta-access', ['_token' => $token, 'grant' => '1']);
        $this->assertResponseRedirects('/users/otheradmin/');

        $em = self::getEM();
        $em->clear();
        $this->assertFalse($em->getRepository(User::class)->find($otherAdmin->getId())->hasRole('ROLE_BETA_USER'));
    }

    public function testBetaAccessRejectsInvalidCsrfToken(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $bob);
        $userId = $bob->getId();

        $this->loginWithAdvancedAccountProtection($admin);
        $this->client->request('POST', '/users/bob/beta-access', ['_token' => 'x', 'grant' => '1']);
        $this->assertResponseRedirects('/users/bob/');

        $em = self::getEM();
        $em->clear();
        $this->assertFalse($em->getRepository(User::class)->find($userId)->hasRole('ROLE_BETA_USER'));
    }

    public function testAdminWithoutAdvancedAccountProtectionCannotManageBetaAccess(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($admin, $bob);
        $userId = $bob->getId();

        $this->client->loginUser($admin);
        $this->client->request('POST', '/users/bob/beta-access', ['_token' => 'x', 'grant' => '1']);
        $this->assertResponseRedirects();
        self::assertStringNotContainsString('/users/bob/', (string) $this->client->getResponse()->headers->get('Location'));

        self::getEM()->clear();
        $this->assertFalse(self::getEM()->getRepository(User::class)->find($userId)->hasRole('ROLE_BETA_USER'));
    }

    public function testNonAdminCannotManageBetaAccess(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_USERS']);
        $bob = self::createUser('bob', 'bob@example.org');
        $this->store($mod, $bob);
        $userId = $bob->getId();

        $this->client->loginUser($mod);
        $this->client->request('GET', '/users/bob/');
        $this->assertSelectorNotExists('[data-test="beta-access-form"]');

        $this->client->request('POST', '/users/bob/beta-access', ['_token' => 'x', 'grant' => '1']);
        $this->assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        $this->assertFalse(self::getEM()->getRepository(User::class)->find($userId)->hasRole('ROLE_BETA_USER'));
    }

    public function testMarkSpammerRouteIsGone(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $this->store($admin);

        $this->client->loginUser($admin);
        $this->client->request('POST', '/spammers/bob/');
        $this->assertResponseStatusCodeSame(404);
    }
}
