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
use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Log\AuditLogEventType;
use App\Security\TwoFactorAuthRateLimiter;
use App\Tests\IntegrationTestCase;
use App\Tests\Mock\TotpAuthenticatorStub;
use App\Validator\RateLimitingRecaptcha;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\TwoFactorAuthenticator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class ResetPasswordControllerTest extends IntegrationTestCase
{
    public function testRequestPasswordReset(): void
    {
        $user = self::createUser();
        $this->store($user);

        $crawler = $this->client->request('GET', '/reset-password');
        $this->assertResponseStatusCodeSame(200);

        $form = $crawler->selectButton('Send password reset email')->form();
        $form->setValues([
            'reset_password_request_form[email]' => $user->getEmail(),
        ]);

        $this->client->submit($form);

        $this->assertResponseRedirects('/reset-password/check-email');

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', $user->getEmail());
        $this->assertEmailHeaderSame($email, 'Subject', 'Your password reset request');

        $em = self::getEM();
        $em->clear();
        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertNotNull($user->getConfirmationToken(), 'Confirmation token should be set');
        $this->assertNotNull($user->getPasswordRequestedAt(), 'Password requested at should be set');

        $auditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PasswordResetRequested,
            'userId' => $user->getId(),
        ]);
        $this->assertInstanceOf(AuditRecord::class, $auditRecord);
        $this->assertSame($user->getUsernameCanonical(), $auditRecord->attributes['user']['username'] ?? null);
    }

    public function testResetPassword(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(false);
        $oldPassword = $user->getPassword();
        self::redisCache()->set('2fa-failures:'.$user->getUserIdentifier(), (string) TwoFactorAuthRateLimiter::MAX_ATTEMPTS);

        $crawler = $this->client->request('GET', '/reset-password/reset/'.$user->getConfirmationToken());
        $this->assertResponseStatusCodeSame(200);

        $this->submitPasswordResetFormAndAsserStatusCode($crawler, 'new-password', 302);
        $this->assertUserHasNewPassword($user, $oldPassword);
        $this->assertPasswordResetAuditRecordCreated($user);
    }

    public function testResetPasswordWithTwoFactor(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(true);
        $oldPassword = $user->getPassword();

        $crawler = $this->client->request('GET', '/reset-password/reset/'.$user->getConfirmationToken());
        $this->assertResponseStatusCodeSame(200);

        $this->submitPasswordResetFormAndAsserStatusCode($crawler, 'new-password', 422);
        $this->submitPasswordResetFormAndAsserStatusCode($crawler, 'new-password', 302, TotpAuthenticatorStub::MOCKED_VALID_CODE);
        $this->assertUserHasNewPassword($user, $oldPassword);

        $this->assertTrue(self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getAttribute(TwoFactorAuthenticator::FLAG_2FA_COMPLETE));
        $this->assertPasswordResetAuditRecordCreated($user);
    }

    public function testResetPasswordToProhibited(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(false);
        $oldPassword = $user->getPassword();

        $crawler = $this->client->request('GET', '/reset-password/reset/'.$user->getConfirmationToken());
        $this->assertResponseStatusCodeSame(200);

        $this->submitPasswordResetFormAndAsserStatusCode($crawler, newPassword: $user->getEmail(), expectedStatusCode: 422);
        $this->assertUserHasUnchangedPassword($user, $oldPassword);
    }

    public function testResetTotpSharesTheAccountLimitAcrossIps(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(true);
        $url = '/reset-password/reset/'.$user->getConfirmationToken();
        $oldPassword = $user->getPassword();
        $limiter = self::getService(TwoFactorAuthRateLimiter::class);
        $limiter->recordFailure($user->getUserIdentifier());

        for ($attempt = 1; $attempt < TwoFactorAuthRateLimiter::MAX_ATTEMPTS; ++$attempt) {
            $form = $this->client->request('GET', $url)->selectButton('Reset password')->form();
            $this->client->submit($form, [
                'reset_password_form[plainPassword]' => 'new-password',
                'reset_password_form[twoFactorCode]' => '123456',
            ], ['REMOTE_ADDR' => '192.0.2.'.$attempt]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('#reset_password', 'Invalid authenticator code');
        }

        $this->client->restart();
        $form = $this->client->request('GET', $url)->selectButton('Reset password')->form();
        $this->client->submit($form, [
            'reset_password_form[plainPassword]' => 'new-password',
            'reset_password_form[twoFactorCode]' => TotpAuthenticatorStub::MOCKED_VALID_CODE,
        ], ['REMOTE_ADDR' => '192.0.2.100']);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHeaderSame('Retry-After', (string) (TwoFactorAuthRateLimiter::RATE_LIMIT_DURATION * 60));
        $this->assertUserHasUnchangedPassword($user, $oldPassword);
    }

    #[WithEnvironmentVariable('APP_RECAPTCHA_ENABLED', 'true')]
    public function testMissingCaptchaPreventsResetTotpValidation(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(true);
        $url = '/reset-password/reset/'.$user->getConfirmationToken();
        $form = $this->client->request('GET', $url)->selectButton('Reset password')->form();
        $ip = '192.0.2.10';
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->client->submit($form, [
                'reset_password_form[plainPassword]' => 'new-password',
                'reset_password_form[twoFactorCode]' => '123456',
            ], ['REMOTE_ADDR' => $ip]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('#reset_password', 'Invalid authenticator code');
        }

        foreach (['123456', TotpAuthenticatorStub::MOCKED_VALID_CODE] as $code) {
            $this->client->submit($form, [
                'reset_password_form[plainPassword]' => 'new-password',
                'reset_password_form[twoFactorCode]' => $code,
            ], ['REMOTE_ADDR' => $ip]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('#reset_password', RateLimitingRecaptcha::MISSING_RECAPTCHA_MESSAGE);
            self::assertSame('3', self::redisCache()->get('2fa-failures:'.$user->getUserIdentifier()));
            self::assertSame('3', self::redisCache()->get('bf:login:ip:'.$ip));
        }
    }

    public function testFrozenUserGetsNoResetEmail(): void
    {
        $user = self::createUser();
        $user->freeze(UserFreezeReason::Spam);
        $this->store($user);

        $crawler = $this->client->request('GET', '/reset-password');
        $form = $crawler->selectButton('Send password reset email')->form();
        $form->setValues(['reset_password_request_form[email]' => $user->getEmail()]);
        $this->client->submit($form);

        // Same "check your email" redirect as for an unknown account, but no mail is sent.
        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(0);
    }

    public function testFrozenUserCannotResetPassword(): void
    {
        // Regression guard: a disabled (frozen) account must not regain access via a reset link.
        $user = $this->setupUserWithPasswordResetRequest(false);
        $oldPassword = $user->getPassword();
        $user->freeze(UserFreezeReason::Spam);
        self::getEM()->flush();

        $this->client->request('GET', '/reset-password/reset/'.$user->getConfirmationToken());
        $this->assertResponseRedirects('/reset-password');

        $this->assertUserHasUnchangedPassword($user, $oldPassword);
    }

    public function testRequestingAgainAfterAnHourResendsAWorkingLink(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(false, new \DateTimeImmutable('-2 hours'));
        $token = $user->getConfirmationToken();

        self::assertStringContainsString('/reset-password/reset/'.$token, $this->requestResetEmail($user));

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testExpiredResetLinkCanBeReplacedByRequestingAgain(): void
    {
        $user = $this->setupUserWithPasswordResetRequest(false, new \DateTimeImmutable('-25 hours'));
        $oldToken = $user->getConfirmationToken();

        $this->client->request('GET', '/reset-password/reset/'.$oldToken);
        $this->assertResponseRedirects('/reset-password');

        $body = $this->requestResetEmail($user);
        $newToken = self::getEM()->getRepository(User::class)->find($user->getId())?->getConfirmationToken();
        self::assertNotNull($newToken);
        self::assertNotSame($oldToken, $newToken);
        self::assertStringContainsString('/reset-password/reset/'.$newToken, $body);

        $this->client->request('GET', '/reset-password/reset/'.$newToken);
        $this->assertResponseStatusCodeSame(200);
    }

    public function testUnconfirmedAccountCanBeActivatedThroughPasswordReset(): void
    {
        $user = self::createUser(enabled: false);
        $this->store($user);

        $this->requestResetEmail($user);
        $token = self::getEM()->getRepository(User::class)->find($user->getId())?->getConfirmationToken();
        self::assertNotNull($token);

        $crawler = $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->submitPasswordResetFormAndAsserStatusCode($crawler, 'new-password', 302);

        $em = self::getEM();
        $em->clear();
        self::assertTrue($em->getRepository(User::class)->find($user->getId())?->isEnabled());
    }

    private function requestResetEmail(User $user): string
    {
        $before = \count(self::getMailerMessages());
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->selectButton('Send password reset email')->form([
            'reset_password_request_form[email]' => $user->getEmail(),
        ]));
        $this->assertResponseRedirects('/reset-password/check-email');

        $emails = self::mailerMessagesSince($before);
        self::assertCount(1, $emails);
        self::assertInstanceOf(Email::class, $emails[0]);

        return (string) $emails[0]->getTextBody();
    }

    private function setupUserWithPasswordResetRequest(bool $withTwoFactor, \DateTimeImmutable $requestedAt = new \DateTimeImmutable()): User
    {
        $user = self::createUser();
        $user->initializeConfirmationToken();
        $user->setPasswordRequestedAt($requestedAt);

        if ($withTwoFactor) {
            $user->setTotpSecret('secret');
        }

        $this->store($user);

        return $user;
    }

    private function submitPasswordResetFormAndAsserStatusCode(Crawler $crawler, string $newPassword, int $expectedStatusCode, ?string $mfaCode = null): void
    {
        $form = $crawler->selectButton('Reset password')->form();
        $form->setValues(array_filter([
            'reset_password_form[plainPassword]' => $newPassword,
            'reset_password_form[twoFactorCode]' => $mfaCode,
        ]));

        $this->client->submit($form);
        $this->assertResponseStatusCodeSame($expectedStatusCode);
    }

    private function assertUserHasNewPassword(User $user, ?string $oldPassword): void
    {
        $em = self::getEM();
        $em->clear();

        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertNotSame($oldPassword, $user->getPassword());
    }

    private function assertUserHasUnchangedPassword(User $user, ?string $oldPassword): void
    {
        $em = self::getEM();
        $em->clear();

        $user = $em->getRepository(User::class)->find($user->getId());
        $this->assertNotNull($user);
        $this->assertSame($oldPassword, $user->getPassword());
    }

    private function assertPasswordResetAuditRecordCreated(User $user): void
    {
        $record = self::getEM()->getRepository(AuditRecord::class)->findOneBy([
            'userId' => $user->getId(),
            'type' => AuditLogEventType::PasswordReset->value,
        ]);

        $this->assertNotNull($record, 'No audit record was created');
        $this->assertSame($user->getUsernameCanonical(), $record->attributes['user']['username'] ?? null);
    }
}
