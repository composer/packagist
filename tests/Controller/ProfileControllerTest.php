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
use App\Entity\PackageFreezeReason;
use App\Entity\User;
use App\Log\AuditLogEventType;
use App\Security\EmailChangeRateLimiter;
use App\Tests\IntegrationTestCase;
use App\User\DateDisplay;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class ProfileControllerTest extends IntegrationTestCase
{
    public function testEditProfile(): void
    {
        $user = self::createUser();
        $oldEmail = $user->getEmail();
        $oldUsername = $user->getUsername();
        $this->store($user);

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');

        $failureNotifications = $crawler->filter('.failure-notifications');
        $this->assertCount(1, $failureNotifications->filter('input[type="checkbox"].form-check-input'));
        $this->assertSame(
            'Notify me of package update failures',
            trim($failureNotifications->filter('label.form-check-label')->text()),
            'the failure-notifications checkbox must render its label (set on ProfileFormType)',
        );

        $form = $crawler->selectButton('Update')->form();
        $this->client->submit($form, [
            'packagist_user_profile[email]' => $newEmail = 'new-email@example.org',
            'packagist_user_profile[username]' => $newUsername = 'newusername',
        ]);

        $this->assertResponseStatusCodeSame(302);

        $recipients = array_map(static fn (Email $mail) => $mail->getTo()[0]->getAddress(), $this->getMailerMessages());
        $this->assertEqualsCanonicalizing([$oldEmail, $newEmail, $newEmail], $recipients, 'Notification should have been sent to both old and new email, and a confirmation link to the new one');

        $em = self::getEM();
        $em->clear();
        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertSame($newEmail, $user->getEmail());
        $this->assertSame($newUsername, $user->getUsername());
        $this->assertNull($user->getPasswordRequestedAt());
        $this->assertNull($user->getConfirmationToken());
        $this->assertFalse($user->isEmailVerified(), 'a new address is unconfirmed until its link is followed');

        $emailAuditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::EmailChanged,
            'userId' => $user->getId(),
        ]);
        $this->assertInstanceOf(AuditRecord::class, $emailAuditRecord);
        $this->assertSame($oldEmail, $emailAuditRecord->attributes['email_from'] ?? null);
        $this->assertSame($newEmail, $emailAuditRecord->attributes['email_to'] ?? null);
        $this->assertSame($user->getUsernameCanonical(), $emailAuditRecord->attributes['user']['username'] ?? null);
        $this->assertSame($user->getUsernameCanonical(), $emailAuditRecord->attributes['actor']['username'] ?? null);

        $usernameAuditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::UsernameChanged,
            'userId' => $user->getId(),
        ]);
        $this->assertInstanceOf(AuditRecord::class, $usernameAuditRecord);
        $this->assertSame($oldUsername, $usernameAuditRecord->attributes['username_from'] ?? null);
        $this->assertSame($user->getUsernameCanonical(), $usernameAuditRecord->attributes['username_to'] ?? null);
        $this->assertSame($user->getUsernameCanonical(), $usernameAuditRecord->attributes['actor']['username'] ?? null);
    }

    public function testDateDisplayPreference(): void
    {
        $user = self::createUser();
        $this->store($user);

        $crawler = $this->client->request('GET', '/');
        self::assertNull($crawler->filter('html')->attr('data-date-display'), 'anonymous visitors get the client-side default');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/profile/edit');
        self::assertSame('relative_utc', $crawler->filter('html')->attr('data-date-display'));
        self::assertSame('relative_utc', $crawler->filter('select[name="packagist_user_profile[dateDisplay]"] option[selected]')->attr('value'));

        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[dateDisplay]' => 'utc',
        ]);
        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame(DateDisplay::Utc, $reloaded->dateDisplay);

        $this->client->loginUser($reloaded);
        $crawler = $this->client->request('GET', '/profile/edit');
        self::assertSame('utc', $crawler->filter('html')->attr('data-date-display'));
    }

    public function testInvalidDateDisplayIsRejected(): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $form = $crawler->selectButton('Update')->form();
        $form['packagist_user_profile[dateDisplay]']->disableValidation()->setValue('bogus');
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame(DateDisplay::RelativeUtc, $reloaded->dateDisplay);
    }

    public function testMemberSinceIsMarkedForClientSideFormatting(): void
    {
        $user = self::createUser();
        $this->store($user);
        $expected = $user->getCreatedAt()->setTimezone(new \DateTimeZone('UTC'));

        foreach (['/users/test/', '/users/test/packages/', '/users/test/favorites/'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $date = $crawler->filter('time.js-date[data-date-short]');
            self::assertCount(1, $date, $url);
            self::assertSame($expected->format('Y-m-d\\TH:i:s\\Z'), $date->attr('datetime'));
            self::assertSame($expected->format('M d, Y'), $date->text());
        }
    }

    public function testAChangedEmailIsConfirmedThroughTheEmailedLink(): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'new-email@example.org',
        ]);
        self::assertResponseRedirects('/profile/');
        // Read the link now: the test client only keeps the emails of the last request.
        $link = $this->confirmationLink('new-email@example.org');

        $crawler = $this->client->request('GET', '/profile/edit');
        self::assertSame('Not confirmed', trim($crawler->filter('.email-confirmation-status')->text()));
        self::assertCount(1, $crawler->selectButton('Send a confirmation link'));

        $this->client->request('GET', $link);
        self::assertResponseRedirects('/profile/edit');

        $crawler = $this->client->request('GET', '/profile/edit');
        self::assertSame('Confirmed', trim($crawler->filter('.email-confirmation-status')->text()));

        self::assertTrue($this->reloadUser($user)->isEmailVerified());
    }

    public function testAProfileSaveThatKeepsTheAddressKeepsItConfirmed(): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);

        // Only the letter case is different, so it is the same address.
        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'Test@Example.org',
            'packagist_user_profile[username]' => 'renamed',
        ]);
        self::assertResponseRedirects('/profile/');

        self::assertTrue($this->reloadUser($user)->isEmailVerified());
        foreach ($this->getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            self::assertNotSame('Please confirm your email', $mail->getSubject());
        }
    }

    public function testAProfileSaveWithoutANewAddressSendsNoConfirmationLink(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[username]' => 'renamed',
        ]);
        self::assertResponseRedirects('/profile/');

        self::assertFalse($this->reloadUser($user)->isEmailVerified());
        foreach ($this->getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            self::assertNotSame('Please confirm your email', $mail->getSubject());
        }
    }

    public function testAnInvalidAddressChangeKeepsShowingTheAddressAsConfirmed(): void
    {
        $user = self::createUser();
        $other = self::createUser('other', 'other@example.org');
        $this->store($user, $other);
        $this->client->loginUser($user);

        // The address belongs to another account, so the form is not valid and nothing is saved.
        $crawler = $this->client->request('GET', '/profile/edit');
        $crawler = $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'other@example.org',
        ]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame('Confirmed', trim($crawler->filter('.email-confirmation-status')->text()));
        self::assertCount(0, $crawler->filter('#send-email-confirmation'));
        self::assertTrue($this->reloadUser($user)->isEmailVerified());
    }

    public function testAnUnconfirmedUserCanRequestAConfirmationLink(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        self::assertResponseRedirects('/profile/edit');

        $this->client->request('GET', $this->confirmationLink('test@example.org'));
        self::assertTrue($this->reloadUser($user)->isEmailVerified());
    }

    public function testASecondConfirmationLinkIsNotSentWithinTheWaitTime(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        self::assertEmailCount(1);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        self::assertResponseRedirects('/profile/edit');
        self::assertEmailCount(1);

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Please wait before you request another link.', $crawler->filter('.flash-container')->text());
    }

    public function testAnAddressChangeWithinTheWaitTimeIsSavedWithoutAConfirmationLink(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());

        $crawler = $this->client->request('GET', '/profile/edit');
        $before = \count(self::getMailerMessages());
        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'new-email@example.org',
        ]);
        self::assertResponseRedirects('/profile/');

        self::assertSame('new-email@example.org', $this->reloadUser($user)->getEmail());
        foreach (self::mailerMessagesSince($before) as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            self::assertNotSame('Please confirm your email', $mail->getSubject());
        }
    }

    public function testTooManyEmailChangesAreRefused(): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);

        for ($i = 1; $i <= EmailChangeRateLimiter::MAX_PER_HOUR; ++$i) {
            $crawler = $this->client->request('GET', '/profile/edit');
            $this->client->submit($crawler->selectButton('Update')->form(), [
                'packagist_user_profile[email]' => 'change'.$i.'@example.org',
            ]);
            self::assertResponseRedirects('/profile/');
        }

        $crawler = $this->client->request('GET', '/profile/edit');
        $before = \count(self::getMailerMessages());
        $crawler = $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'one-too-many@example.org',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('You changed your email address too often.', $crawler->text());
        self::assertSame([], self::mailerMessagesSince($before));
        self::assertSame('change'.EmailChangeRateLimiter::MAX_PER_HOUR.'@example.org', $this->reloadUser($user)->getEmail());
    }

    public function testAnAdminEmailChangeSendsAConfirmationLink(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $user = self::createUser('johndoe', 'john@example.org');
        $this->store($admin, $user);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->changeEmailAsAdmin('johndoe', 'john@example.com');

        $mails = [];
        foreach ($this->getMailerMessages() as $mail) {
            self::assertInstanceOf(Email::class, $mail);
            $mails[] = [$mail->getTo()[0]->getAddress(), $mail->getSubject()];
        }
        self::assertContains(['john@example.org', 'A change has been made to your Packagist.org account'], $mails);
        self::assertContains(['john@example.com', 'A change has been made to your Packagist.org account'], $mails);
        $link = $this->confirmationLink('john@example.com');

        $reloaded = $this->reloadUser($user);
        self::assertSame('john@example.com', $reloaded->getEmail());
        self::assertFalse($reloaded->isEmailVerified());

        $this->client->loginUser($reloaded);
        $this->client->request('GET', $link);
        self::assertTrue($this->reloadUser($user)->isEmailVerified());
    }

    public function testAnAdminEmailChangeOfANeverEnabledAccountSendsALinkThatEnablesIt(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $user = self::createUser('johndoe', 'typo@example.org', enabled: false);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'testtest'));
        $this->store($admin, $user);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->changeEmailAsAdmin('johndoe', 'john@example.org');
        $link = $this->confirmationLink('john@example.org', '/register/verify');

        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->reloadUser($user)->isEnabled(), 'opening the link must not be enough without the password');

        $this->client->submit($crawler->filter('form[name="confirm_email_form"]')->form(), ['confirm_email_form[password]' => 'testtest']);
        self::assertResponseRedirects('/');

        $reloaded = $this->reloadUser($user);
        self::assertTrue($reloaded->isEnabled());
        self::assertTrue($reloaded->isEmailVerified());
    }

    public function testAnAdminEmailChangeIsNotRateLimited(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $user = self::createUser('johndoe', 'john@example.org', emailVerified: false);
        $this->store($admin, $user);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        self::assertEmailCount(1);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->changeEmailAsAdmin('johndoe', 'john@example.com');

        $this->confirmationLink('john@example.com');
    }

    public function testAConfirmationLinkIsNotSentWithoutAValidToken(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/email/send-confirmation', ['token' => 'invalid']);
        self::assertResponseRedirects('/profile/edit');

        self::assertEmailCount(0);
    }

    public function testAConfirmationLinkStopsWorkingOnceTheAddressChanges(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        $link = $this->confirmationLink('test@example.org');

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->selectButton('Update')->form(), [
            'packagist_user_profile[email]' => 'other@example.org',
        ]);

        // The link was sent to test@example.org, which is no longer the address on the account.
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/profile/edit');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('The link to confirm your email address is invalid.', $crawler->filter('.flash-container')->text());
        self::assertFalse($this->reloadUser($user)->isEmailVerified());
    }

    public function testAConfirmationLinkOpenedTwiceSaysTheAddressWasAlreadyConfirmed(): void
    {
        $user = self::createUser(emailVerified: false);
        $this->store($user);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        $link = $this->confirmationLink('test@example.org');

        $this->client->request('GET', $link);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Your email address test@example.org is confirmed.', $crawler->filter('.flash-container')->text());

        $this->client->request('GET', $link);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Your email address test@example.org was already confirmed.', $crawler->filter('.flash-container')->text());
    }

    public function testAConfirmationLinkOnlyWorksForTheAccountItWasSentFor(): void
    {
        $owner = self::createUser('owner', 'owner@example.org', emailVerified: false);
        $other = self::createUser('other', 'other@example.org', emailVerified: false);
        $this->store($owner, $other);

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/profile/edit');
        $this->client->submit($crawler->filter('#send-email-confirmation')->form());
        $link = $this->confirmationLink('owner@example.org');

        $this->client->loginUser($other);
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/profile/edit');

        self::assertFalse($this->reloadUser($other)->isEmailVerified());
        self::assertFalse($this->reloadUser($owner)->isEmailVerified());
    }

    private function changeEmailAsAdmin(string $username, string $email): void
    {
        $crawler = $this->client->request('GET', '/users/'.$username.'/');
        $this->client->submit($crawler->selectButton('Update Email')->form(), [
            'admin_update_email_form[email]' => $email,
        ]);
        self::assertResponseRedirects('/users/'.$username.'/');
    }

    private function confirmationLink(string $address, string $path = '/profile/email/confirm'): string
    {
        foreach ($this->getMailerMessages() as $mail) {
            if (!$mail instanceof Email || $mail->getSubject() !== 'Please confirm your email' || $mail->getTo()[0]->getAddress() !== $address) {
                continue;
            }

            self::assertSame(1, preg_match('{'.$path.'\?\S+}', $mail->getTextBody() ?? '', $match), 'The mail carries a confirmation link');

            return $match[0];
        }

        self::fail('No confirmation link was sent to '.$address);
    }

    private function reloadUser(User $user): User
    {
        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(User::class)->find($user->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    public function testPublicProfileLinksToAuditLog(): void
    {
        $user = self::createUser();
        $this->store($user);

        $crawler = $this->client->request('GET', '/users/test/');
        self::assertResponseIsSuccessful();

        $auditLink = $crawler->filter('a[href*="transparency-log"]');
        self::assertCount(1, $auditLink);
        // by account id, so entries from before a rename are also found
        self::assertStringContainsString('user_id='.$user->getId(), (string) $auditLink->attr('href'));
        self::assertStringContainsString('noindex', (string) $auditLink->attr('rel'));
    }

    public function testAdminSeesAccountEnabledAndEmailConfirmedOnProfile(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $disabled = self::createUser('bob', 'bob@example.org', enabled: false, emailVerified: false);
        $disabled->setLastLogin(new \DateTimeImmutable('2026-03-04 05:06:07', new \DateTimeZone('UTC')));
        // Enabled, but the current address is not confirmed, for example after an address change.
        $unconfirmed = self::createUser('johndoe', 'john@example.org', emailVerified: false);
        $confirmed = self::createUser('jane', 'jane@example.org');
        $this->store($admin, $disabled, $unconfirmed, $confirmed);

        $this->client->loginUser($admin);

        foreach (['bob' => ['No', 'No'], 'johndoe' => ['Yes', 'No'], 'jane' => ['Yes', 'Yes']] as $username => [$enabled, $emailConfirmed]) {
            $crawler = $this->client->request('GET', '/users/'.$username.'/');
            self::assertResponseIsSuccessful();
            self::assertSame($enabled, trim($crawler->filter('.account-enabled')->text()), $username);
            self::assertSame($emailConfirmed, trim($crawler->filter('.email-confirmed')->text()), $username);
        }

        // created and last login use the full date display, unlike the short "member since"
        $metadata = $this->client->request('GET', '/users/bob/')->filter('.dl-horizontal');
        self::assertCount(2, $metadata->filter('time.js-date:not([data-date-short])'));
        self::assertSame('2026-03-04 05:06:07 UTC', $metadata->filter('time.js-date[datetime="2026-03-04T05:06:07Z"]')->text());
    }

    public function testEmailConfirmedFlagHiddenFromNonAdmins(): void
    {
        $this->store(self::createUser('bob', 'bob@example.org'));

        $crawler = $this->client->request('GET', '/users/bob/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Account Enabled:', $crawler->html());
        self::assertStringNotContainsString('Email Confirmed:', $crawler->html());
    }

    public function testFrozenPackagesListedForPackageModeratorsOnly(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $bob = self::createUser('bob', 'bob@example.org');
        // Malware passes the repository's SQL filter; spam is excluded there — both must surface for
        // a moderator (macro + query relaxed) yet stay hidden from the public.
        $malware = self::createPackage('test/malwarepkg', 'https://example.org/malwarepkg', maintainers: [$bob]);
        $malware->freeze(PackageFreezeReason::Malware);
        $spam = self::createPackage('test/spampkg', 'https://example.org/spampkg', maintainers: [$bob]);
        $spam->freeze(PackageFreezeReason::Spam);
        $this->store($mod, $bob, $malware, $spam);

        // A regular visitor sees neither suppressed package.
        $crawler = $this->client->request('GET', '/users/bob/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('test/malwarepkg', $crawler->html());
        self::assertStringNotContainsString('test/spampkg', $crawler->html());

        // A package moderator sees both, each flagged as frozen.
        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/users/bob/');
        self::assertResponseIsSuccessful();
        $listing = $crawler->html();
        self::assertStringContainsString('test/malwarepkg', $listing);
        self::assertStringContainsString('[FROZEN: malware]', $listing);
        self::assertStringContainsString('test/spampkg', $listing);
        self::assertStringContainsString('[FROZEN: spam]', $listing);
    }

    public function testFrozenPackagesStayHiddenOnBrowseListingsForModerators(): void
    {
        // Browse/search/vendor listings never opt into showFrozen, so a moderator does not see
        // suppressed packages there even though they would on a user profile.
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $good = self::createPackage('somevendor/good', 'https://example.org/somevendor/good');
        $spam = self::createPackage('somevendor/bad', 'https://example.org/somevendor/bad');
        $spam->freeze(PackageFreezeReason::Spam);
        $this->store($mod, $good, $spam);

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/packages/somevendor/');
        self::assertResponseIsSuccessful();
        $html = $crawler->html();
        self::assertStringContainsString('somevendor/good', $html);
        self::assertStringNotContainsString('somevendor/bad', $html);
        self::assertStringNotContainsString('[FROZEN', $html);
    }

    public function testTokenRotate(): void
    {
        $user = self::createUser();
        $this->store($user);

        $token = $user->getApiToken();
        $safeToken = $user->getSafeApiToken();

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/');
        $this->assertEquals($token, $crawler->filter('.api-token')->first()->attr('data-api-token'));
        $this->assertEquals($safeToken, $crawler->filter('.api-token')->last()->attr('data-api-token'));

        $form = $crawler->selectButton('Rotate API Tokens')->form();
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertNotEquals($token, $user->getApiToken());
        $this->assertNotEquals($safeToken, $user->getSafeApiToken());
    }

    public function testTokenRotateWithInvalidCsrfTokenKeepsTokensAndShowsError(): void
    {
        $user = self::createUser();
        $this->store($user);

        $token = $user->getApiToken();
        $safeToken = $user->getSafeApiToken();

        $this->client->loginUser($user);
        $this->client->request('POST', '/profile/token/rotate', ['token' => 'invalid']);
        $this->assertResponseRedirects('/profile/');

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert', 'Invalid csrf token, try again.');

        $em = self::getEM();
        $em->clear();
        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertSame($token, $user->getApiToken());
        $this->assertSame($safeToken, $user->getSafeApiToken());
    }
}
