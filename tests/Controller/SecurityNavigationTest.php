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

use App\Entity\User;
use App\Tests\IntegrationTestCase;
use App\Tests\Mock\TotpAuthenticatorStub;
use PHPUnit\Framework\Attributes\TestWith;

class SecurityNavigationTest extends IntegrationTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = self::createUser('alice', 'alice@example.org');
        $this->store($this->user);
        $this->client->loginUser($this->user);
    }

    public function testHamburgerTargetsTheMainMenuAndIncludesMobileAccountLinks(): void
    {
        $crawler = $this->client->request('GET', '/profile/security');
        $toggle = $crawler->filter('button.navbar-toggler');
        $target = $toggle->attr('aria-controls');
        self::assertSame('#'.$target, $toggle->attr('data-bs-target'));
        self::assertSame('false', $toggle->attr('aria-expanded'));
        self::assertCount(1, $crawler->filter('#'.$target));
        self::assertCount(1, $crawler->filter('header .mobile-account-menu a[href="/profile/security"]'));
        $this->client->restart();
        $crawler = $this->client->request('GET', '/login/');
        self::assertCount(0, $crawler->filter('header .mobile-account-menu'));
    }

    public function testAccountEntryUsesTheUsernameAndProfileIconOnDesktopAndMobile(): void
    {
        $this->user->setUsername('alice & bob');
        self::getEM()->flush();
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/profile/security/authenticator');
        $desktop = $crawler->filter('header .username-link');
        self::assertSame('alice & bob', $desktop->text());
        self::assertSame('button', $desktop->nodeName());
        self::assertSame('button', $desktop->attr('type'));
        self::assertSame('Account menu: alice & bob', $desktop->attr('aria-label'));
        self::assertSame('false', $desktop->attr('aria-expanded'));
        self::assertSame('nav-user-menu', $desktop->attr('aria-controls'));
        // the toggle no longer links to the profile, so the menu has to
        self::assertCount(1, $crawler->filter('header #nav-user-menu.nav-user-menu a[href="/profile/"]'));
        self::assertCount(1, $desktop->filter('.icon-user[aria-hidden="true"]'));

        $mobile = $crawler->filter('header .mobile-account-heading');
        self::assertSame('alice & bob', $mobile->text());
        self::assertStringContainsString('alice &amp; bob', $mobile->html());
        self::assertCount(1, $mobile->filter('.icon-user[aria-hidden="true"]'));
        foreach (['/profile/', '/profile/edit', '/profile/security'] as $href) {
            self::assertCount(1, $crawler->filter('header .mobile-account-menu a[href="'.$href.'"]'), $href);
        }
    }

    public function testMenuIconsAndDividerComeFromItemExtras(): void
    {
        $crawler = $this->client->request('GET', '/profile/');
        $sidebarProfile = $crawler->filter('ul.nav-tabs.flex-column a[href="/profile/"]');
        self::assertSame('Profile', $sidebarProfile->text());
        self::assertCount(1, $sidebarProfile->filter('span.icon-vcard[aria-hidden="true"]'));

        foreach (['header .nav-user-menu', 'header .mobile-account-menu'] as $headerMenu) {
            $menu = $crawler->filter($headerMenu);
            self::assertCount(1, $menu->filter('ul.list-unstyled > li > hr'), $headerMenu);
            self::assertCount(0, $menu->filter('span hr'), $headerMenu);
            self::assertCount(1, $menu->filter('li.menu-logout > a > span.icon-off[aria-hidden="true"]'), $headerMenu);
        }
    }

    public function testSecurityNavigationGroupsPasswordAndSecondFactorSettings(): void
    {
        $this->user->addRole('ROLE_BETA_USER');
        self::getEM()->flush();
        $this->client->loginUser($this->user);

        $pages = [
            '/profile/security' => 'Overview',
            '/profile/security/password' => 'Change password',
            '/profile/security/authenticator' => 'Authenticator app',
            '/profile/security/keys' => "Passkeys and security keys\u{a0}Beta",
            '/profile/security/advanced-account-protection' => "Advanced Account Protection\u{a0}Beta",
            '/profile/security/audit-log' => 'Audit log',
        ];
        foreach ($pages as $url => $label) {
            $crawler = $this->client->request('GET', $url);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            $sidebar = $crawler->filter('nav[aria-label="Account settings"]');
            self::assertSame('Security', $sidebar->filter('ul.flex-column > li.active > a')->text());
            self::assertSame(array_values(array_slice($pages, 1)), $sidebar->filter('ul.flex-column > li > ul > li > a')->each(static fn ($link) => $link->text()));
            $isOverview = '/profile/security' === $url;
            self::assertCount(1, $sidebar->filter('a[aria-current="page"]'));
            self::assertSame($isOverview ? 'Security' : $label, $sidebar->filter('a[aria-current="page"]')->text());
            self::assertCount($isOverview ? 0 : 1, $sidebar->filter('ul.flex-column > li > ul > li.active'));
            foreach (['header .mobile-account-menu' => 'mobile-account-menu', 'header .nav-user-menu' => 'nav-user-menu'] as $headerMenu => $prefix) {
                $menu = $crawler->filter($headerMenu);
                $toggle = $menu->filter('button.submenu-toggle');
                self::assertCount(1, $toggle, $headerMenu);
                self::assertSame('true', $toggle->attr('aria-expanded'), $headerMenu);
                self::assertSame('Security pages', $toggle->attr('aria-label'), $headerMenu);
                self::assertSame('#'.$prefix.'-security', $toggle->attr('data-bs-target'), $headerMenu);
                self::assertCount(1, $menu->filter('ul#'.$prefix.'-security.collapse.show'), $headerMenu);
                self::assertSame(array_values(array_slice($pages, 1)), $menu->filter('ul.list-unstyled > li > ul > li > a')->each(static fn ($link) => $link->text()), $headerMenu);
                self::assertCount(1, $menu->filter('a[aria-current="page"]'), $headerMenu);
                self::assertSame($isOverview ? 'Security' : $label, $menu->filter('a[aria-current="page"]')->text(), $headerMenu);
            }
        }
    }

    public function testBetaFeaturesAreMarkedAsBeta(): void
    {
        $this->user->addRole('ROLE_BETA_USER');
        self::getEM()->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile/security');
        foreach (['nav[aria-label="Account settings"]', 'header .nav-user-menu', 'header .mobile-account-menu'] as $menu) {
            $marked = $crawler->filter($menu.' a:has(.badge-beta)')->each(static fn ($link) => $link->attr('href'));
            sort($marked);
            self::assertSame(['/organizations', '/profile/security/advanced-account-protection', '/profile/security/keys'], $marked, $menu);
        }
        // The non-breaking space keeps the badge on the same line as the label's last word
        self::assertSame("My organizations\u{a0}Beta", $crawler->filter('nav[aria-label="Account settings"] a[href="/organizations"]')->text());
        self::assertSame("Passkeys and security keys\u{a0}Beta", $crawler->filter('#passkeys-heading')->text());
        self::assertSelectorExists('#passkeys-heading .badge-beta');
        self::assertSelectorExists('#advanced-account-protection-heading .badge-beta');
        self::assertSelectorNotExists('#authenticator-heading .badge-beta');
        self::assertSelectorNotExists('#password-heading .badge-beta');

        foreach (['/profile/security/keys' => 'h3', '/profile/security/advanced-account-protection' => 'h3', '/organizations' => 'h3'] as $url => $heading) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame($heading.' .badge-beta', 'Beta');
        }
        $this->client->request('GET', '/profile/security/authenticator');
        self::assertSelectorNotExists('.security-settings .badge-beta');

        // These pages render the profile menu with the default menu template
        foreach (['/profile/', '/users/alice/packages/', '/users/alice/favorites/'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertSame(['/organizations'], $crawler->filter('ul.nav-tabs.flex-column a:has(.badge-beta)')->each(static fn ($link) => $link->attr('href')), $url);
        }
    }

    public function testSecurityPagesAreCollapsedInHeaderMenusElsewhere(): void
    {
        foreach (['/profile/', '/profile/edit', '/users/alice/packages/', '/users/alice/favorites/'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('ul.nav-tabs.flex-column a[href="/profile/security"]'), $url);
            self::assertCount(0, $crawler->filter('ul.flex-column > li > ul'), $url);
            // The header menus keep the security pages reachable, collapsed
            foreach (['header .mobile-account-menu' => 'mobile-account-menu', 'header .nav-user-menu' => 'nav-user-menu'] as $headerMenu => $prefix) {
                $toggle = $crawler->filter($headerMenu.' button.submenu-toggle');
                self::assertSame('false', $toggle->attr('aria-expanded'), $url.' '.$headerMenu);
                self::assertStringContainsString('collapsed', (string) $toggle->attr('class'), $url.' '.$headerMenu);
                self::assertCount(1, $crawler->filter($headerMenu.' ul#'.$prefix.'-security.collapse:not(.show) a[href="/profile/security/password"]'), $url.' '.$headerMenu);
            }
            self::assertCount(2, $crawler->filter('a[href="/profile/security/password"]'), $url);
        }
    }

    public function testOverviewReflectsAuthenticatorStatus(): void
    {
        $crawler = $this->client->request('GET', '/profile/security');
        self::assertSame('Not set up', $crawler->filter('[aria-labelledby="authenticator-heading"] .badge')->text());
        self::assertCount(0, $crawler->filter('a[href="/users/alice/totp/disable"]'));
        $this->user->setTotpSecret('JBSWY3DPEHPK3PXP');
        self::getEM()->flush();
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/profile/security');
        self::assertSame('Enabled', $crawler->filter('[aria-labelledby="authenticator-heading"] .badge')->text());
        self::assertSame('/profile/security/authenticator', $crawler->selectLink('View authenticator app settings')->attr('href'));
        self::assertCount(0, $crawler->filter('a[href="/users/alice/totp/disable"]'));
    }

    public function testSecurityPagesRequireAuthentication(): void
    {
        $this->client->restart();
        foreach (['/profile/security', '/profile/security/authenticator', '/profile/security/password'] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(302, $this->client->getResponse()->getStatusCode());
            self::assertStringEndsWith('/login/', $this->client->getResponse()->headers->get('Location'));
        }
    }

    public function testAccountNavigationIsAvailableAtEveryWidth(): void
    {
        foreach (['/profile/', '/profile/security', '/users/alice/packages/', '/users/alice/favorites/'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('header .mobile-account-menu.d-md-none a[href="/profile/security"]'), $url);
            self::assertCount(1, $crawler->filter('header .nav-user.d-md-block .nav-user-menu a[href="/profile/security"]'), $url);
            // The sidebar only gets its own column from lg, below that it would stack above the content
            self::assertCount(1, $crawler->filter('.col-lg-3.d-none.d-lg-block > ul.nav-tabs.flex-column'), $url);
            self::assertCount(0, $crawler->filter('.d-md-block > ul.nav-tabs.flex-column'), $url);
        }
    }

    public function testLegacyChangePasswordUrlRedirects(): void
    {
        $this->client->request('GET', '/profile/change-password');
        self::assertResponseRedirects('/profile/security/password', 301);
    }

    public function testAuthenticatorSetupAndConfirmationKeepExistingBehavior(): void
    {
        $crawler = $this->client->request('GET', '/users/alice/totp/enable');
        self::assertStringStartsWith('Authenticator app - ', $crawler->filter('title')->text());
        self::assertSame('Authenticator app', $crawler->filter('nav[aria-label="Account settings"] a[aria-current="page"]')->text());
        $form = $crawler->selectButton('Enable authenticator app')->form();
        $form['enable_totp_auth[code]'] = '123456';
        $crawler = $this->client->submit($form);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $form = $crawler->selectButton('Enable authenticator app')->form();
        $form['enable_totp_auth[code]'] = TotpAuthenticatorStub::MOCKED_VALID_CODE;
        $this->client->submit($form);
        self::assertSame('/users/alice/totp/confirm', $this->client->getResponse()->headers->get('Location'));
        $crawler = $this->client->followRedirect();
        self::assertStringStartsWith('Authenticator app - ', $crawler->filter('title')->text());
        self::assertSame('Authenticator app', $crawler->filter('nav[aria-label="Account settings"] a[aria-current="page"]')->text());
        self::assertCount(1, $crawler->filter('.two-factor-backup-code'));
        $this->client->request('GET', '/users/alice/totp/confirm');
        self::assertSame('/profile/security', $this->client->getResponse()->headers->get('Location'));
    }

    public function testOwnTwoFactorUrlRedirectsToSecurityOverview(): void
    {
        $this->client->request('GET', '/users/alice/totp/');
        self::assertResponseRedirects('/profile/security');
    }

    public function testSecurityOverviewCannotBeViewedForAnotherUser(): void
    {
        $this->store(self::createUser('bob', 'bob@example.org'));
        $this->client->request('GET', '/users/bob/totp/');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testPasskeysTabIsHiddenForNonBetaUsersWithoutKeys(): void
    {
        $this->client->request('GET', '/profile/security');
        self::assertSelectorNotExists('nav[aria-label="Account settings"] a[href="/profile/security/keys"]');
        self::assertSelectorNotExists('[aria-labelledby="passkeys-heading"]');
    }

    #[TestWith(['ROLE_BETA_USER'])]
    #[TestWith(['ROLE_BETA_MFA'])]
    #[TestWith(['ROLE_ADMIN'])]
    public function testOverviewOffersPasskeySetupToBetaUsers(string $role): void
    {
        $this->user->addRole($role);
        self::getEM()->flush();
        $this->client->loginUser($this->user);

        $crawler = $this->client->request('GET', '/profile/security');
        self::assertSelectorTextContains('[aria-labelledby="passkeys-heading"] .badge:not(.badge-beta)', 'Not set up');
        self::assertSame('/profile/security/keys', $crawler->selectLink('Set up a passkey or security key')->attr('href'));
    }

    public function testSecurityTabsAreChildrenOfTheAccountMenuItem(): void
    {
        $this->client->request('GET', '/users/alice/totp/');
        $menu = self::getContainer()->get(\App\Menu\MenuBuilder::class)->createProfileMenu();
        $security = $menu->getChild('Security');
        self::assertNotNull($security);
        self::assertSame(['Change password', 'Authenticator app', 'Audit log'], array_keys($security->getChildren()));
        self::assertCount(1, $security->getExtra('routes'));
        self::assertSame('/profile/security/password', $security->getChild('Change password')->getUri());
    }

    public function testDisablingAuthenticatorReturnsToOwnSecurityOverview(): void
    {
        $this->user->setTotpSecret('JBSWY3DPEHPK3PXP');
        self::getEM()->flush();
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/profile/security/authenticator');
        $this->client->click($crawler->selectLink('Remove authenticator app')->link());
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/verify-totp?return_to=', (string) $this->client->getResponse()->headers->get('Location'));
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->selectButton('Confirm identity')->form(), ['verify_totp[code]' => TotpAuthenticatorStub::MOCKED_VALID_CODE]);
        $crawler = $this->client->followRedirect();
        self::assertSame('Authenticator app', $crawler->filter('nav[aria-label="Account settings"] a[aria-current="page"]')->text());
        self::assertTrue($this->user->isTotpAuthenticationEnabled());
        $crawler = $this->client->request('GET', '/users/alice/totp/disable?token=invalid');
        self::assertStringStartsWith('Authenticator app - ', $crawler->filter('title')->text());
        self::assertTrue($this->user->isTotpAuthenticationEnabled());
        self::assertSame('/profile/security/authenticator', $crawler->selectLink('Keep authenticator app')->attr('href'));
        $this->client->request('POST', '/users/alice/totp/disable', ['token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::getEM()->clear();
        self::assertTrue(self::getEM()->find(User::class, $this->user->getId())?->isTotpAuthenticationEnabled());
        $this->client->submit($crawler->selectButton('Remove authenticator app')->form());
        self::assertResponseRedirects('/users/alice/totp/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/profile/security');
        self::getEM()->clear();
        $updatedUser = self::getEM()->find(User::class, $this->user->getId());
        self::assertNotNull($updatedUser);
        self::assertFalse($updatedUser->isTotpAuthenticationEnabled());
    }

    public function testSupportCanStillInspectAndDisableAnotherUsersAuthenticator(): void
    {
        $this->user->addRole('ROLE_DISABLE_2FA');
        $other = self::createUser('bob', 'bob@example.org');
        $other->setTotpSecret('JBSWY3DPEHPK3PXP');
        $this->store($other);
        $this->client->loginUser($this->user);
        $crawler = $this->client->request('GET', '/users/bob/totp/');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('nav[aria-label="Account settings"]'));
        self::assertCount(0, $crawler->filter('.security-settings a[href="/profile/security/password"]'));
        self::assertCount(0, $crawler->filter('[aria-labelledby="password-heading"]'));
        self::assertStringNotContainsString('Manage your password', $crawler->text());
        self::assertCount(1, $crawler->filter('a[href="/users/bob/totp/disable"]'));
        $crawler = $this->client->click($crawler->selectLink('Remove authenticator app')->link());
        self::assertSame('/users/bob/totp/', $crawler->selectLink('Keep authenticator app')->attr('href'));
        $this->client->submit($crawler->selectButton('Remove authenticator app')->form());
        self::assertResponseRedirects('/users/bob/totp/');
        self::getEM()->clear();
        $updatedUser = self::getEM()->find(User::class, $other->getId());
        self::assertNotNull($updatedUser);
        self::assertFalse($updatedUser->isTotpAuthenticationEnabled());
    }
}
