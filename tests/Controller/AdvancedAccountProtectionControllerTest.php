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
use App\Entity\WebAuthnCredential;
use App\Log\AuditLogEventType;
use App\Security\WebAuthn\AttestationPolicy;
use App\Security\WebAuthn\AttestationRejectedException;
use App\Security\WebAuthn\FidoMetadataUnavailableException;
use App\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Webauthn\CredentialRecord;

class AdvancedAccountProtectionControllerTest extends IntegrationTestCase
{
    /** @var list<string> credential IDs that current FIDO metadata rejects */
    private array $rejectedKeys = [];
    /** @var list<string> credential IDs whose FIDO metadata is unavailable */
    private array $unavailableKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The test keys have no real attestation, so FIDO metadata accepts them unless listed as rejected
        $attestation = $this->createStub(AttestationPolicy::class);
        $attestation->method('verify')->willReturnCallback(fn (CredentialRecord $record): string => match (true) {
            \in_array($record->publicKeyCredentialId, $this->rejectedKeys, true) => throw new AttestationRejectedException('Rejected by current FIDO metadata'),
            \in_array($record->publicKeyCredentialId, $this->unavailableKeys, true) => throw new FidoMetadataUnavailableException('FIDO metadata is unavailable'),
            default => 'Test key',
        });
        self::getContainer()->set(AttestationPolicy::class, $attestation);
    }

    public function testSensitiveActionOnProtectedAccountRequiresARecentConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $token = $this->rotateCsrfToken();

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('api-token', $this->freshUser($user)->getApiToken());

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-webauthn="verify"][data-options$="hardware=1"]');

        $this->prove($user);
        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    #[TestWith([601, true])]
    #[TestWith([0, false])]
    public function testExpiredOrRegularPasskeyProofDoesNotCount(int $age, bool $hardware): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $token = $this->rotateCsrfToken();
        $this->prove($user, age: $age, hardware: $hardware);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testUnprotectedAccountIsNotAffected(): void
    {
        $user = $this->createAccount(protected: false);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testRequiredAccountIsSentToTurnItOn(): void
    {
        $admin = $this->createAccount(protected: false, roles: ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $token = $this->rotateCsrfToken();
        // Even a recent confirmation does not help while the mode is off
        $this->prove($admin);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertSame('api-token', $this->freshUser($admin)->getApiToken());

        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.alert-warning', 'Advanced Account Protection is required for your account.');
        self::assertAnySelectorTextContains('.alert', 'Turn it on to continue.');
        self::assertSelectorExists('form[action="/profile/security/advanced-account-protection/enable"]');
    }

    public function testRequiredAccountGetsAJsonErrorPointingToTurningItOn(): void
    {
        $admin = $this->createAccount(protected: false, roles: ['ROLE_ADMIN']);
        $this->client->loginUser($admin);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('/profile/security/advanced-account-protection', $data['redirect']);
        self::assertSame('Advanced Account Protection is required for your account. Turn it on to continue.', $data['message']);
    }

    #[TestWith(['ROLE_ADMIN'])]
    #[TestWith(['ROLE_DISABLE_PACKAGES'])]
    #[TestWith(['ROLE_AUDITOR'])]
    public function testElevatedRolesRequireTheModeForEverySensitiveAction(string $role): void
    {
        $user = $this->createAccount(protected: false, roles: [$role, 'ROLE_BETA_USER']);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testElevatedRolesWithoutTheBetaRoleDoNotRequireTheModeYet(): void
    {
        $user = $this->createAccount(protected: false, roles: ['ROLE_DISABLE_PACKAGES']);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testBetaRolesDoNotRequireTheMode(): void
    {
        $user = $this->createAccount(protected: false, roles: ['ROLE_BETA_USER']);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testAMissingPermissionIsReportedBeforeAMissingConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $target = self::createUser('target', 'target@example.org', apiToken: 'target-token', safeApiToken: 'target-safe-token', githubId: '999');
        $this->store($target);
        $this->client->loginUser($user);

        $this->client->request('POST', '/users/target/freeze', ['reason' => 'spam']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->freshUser($target)->isFrozen());
    }

    public function testActionsThatNeedAConfirmationStayOnThePage(): void
    {
        $user = $this->createAccount(protected: true);
        $package = self::createPackage('acme/package', 'https://github.com/acme/package', maintainers: [$user]);
        $this->store($package);
        $this->client->loginUser($user);

        $this->client->request('GET', '/packages/acme/package');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/packages/acme/package/edit"]');

        // Opening the form is part of the action, so the confirmation comes before any input
        $this->client->request('GET', '/packages/acme/package/edit');
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/profile/security/confirm?return_to=/packages/acme/package/edit', $location);

        $this->prove($user);
        $this->client->request('GET', '/packages/acme/package/edit');
        self::assertResponseIsSuccessful();
    }

    public function testActionsTheUserCannotPerformAreNotShown(): void
    {
        $user = $this->createAccount(protected: true);
        $package = self::createPackage('acme/package', 'https://github.com/acme/package');
        $this->store($package);
        $this->client->loginUser($user);

        $this->client->request('GET', '/packages/acme/package');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/packages/acme/package/edit"]');
    }

    public function testActionsMarkedNotSensitiveDoNotRequireAConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $package = self::createPackage('acme/package', 'https://github.com/acme/package');
        $this->store($package);
        $this->client->loginUser($user);

        $this->client->request('POST', '/users/protected/favorites/', ['package' => 'acme/package'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    public function testChangesReturnToThePageTheyCameFrom(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => 'whatever'], server: ['HTTP_REFERER' => 'http://localhost/profile/']);
        self::assertResponseRedirects();
        $returnTo = $this->confirmationReturnTo();
        self::assertStringStartsWith('/profile/?', $returnTo);
        self::assertTrue(self::getContainer()->get('uri_signer')->check($returnTo));

        // Anything else falls back to the confirmation page's default
        $this->client->request('POST', '/profile/token/rotate', ['token' => 'whatever'], server: ['HTTP_REFERER' => 'https://example.org/profile/']);
        self::assertResponseRedirects('/profile/security/confirm');
        $this->client->request('POST', '/profile/token/rotate', ['token' => 'whatever'], server: ['HTTP_REFERER' => '']);
        self::assertResponseRedirects('/profile/security/confirm');
    }

    public function testThePageReachedAfterConfirmingCanAskAgain(): void
    {
        $user = $this->createAccount(protected: true);
        $package = self::createPackage('acme/package', 'https://github.com/acme/package', maintainers: [$user]);
        $this->store($package);
        $this->client->loginUser($user);

        $this->client->request('GET', '/packages/acme/package/edit');
        $signedPage = $this->confirmationReturnTo();
        self::assertStringStartsWith('/packages/acme/package/edit?', $signedPage);
        self::assertTrue(self::getContainer()->get('uri_signer')->check($signedPage));

        // Refreshing it, or sending a form from it, once the confirmation has expired
        $this->prove($user, age: 601);
        $this->client->request('GET', $signedPage);
        self::assertResponseRedirects();
        self::assertSame($signedPage, $this->confirmationReturnTo());
        $this->client->request('POST', '/profile/token/rotate', ['token' => 'whatever'], server: ['HTTP_REFERER' => 'http://localhost'.$signedPage]);
        self::assertSame($signedPage, $this->confirmationReturnTo());

        // A signature that does not match cannot be signed again, so the confirmation page picks its default
        $this->client->request('GET', '/packages/acme/package/edit?_hash=forged');
        self::assertResponseRedirects('/profile/security/confirm');
    }

    public function testTheMainApiTokenIsOnlyShownAfterAConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-api-token="api-token"]');
        self::assertStringStartsWith('/profile/security/confirm?return_to=/profile/', (string) $crawler->selectLink('Confirm to show Main API Token')->attr('href'));

        $this->prove($user);
        $this->client->request('GET', '/profile/');
        self::assertSelectorExists('[data-api-token="api-token"]');
    }

    public function testPasskeyChangesNeedAConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $this->prove($user);
        $csrf = $this->formToken('/profile/security/keys', 'form[data-webauthn="register"]');

        // A regular passkey proof counts for second-factor checks, but not for protected accounts
        $this->prove($user, hardware: false);
        $crawler = $this->client->request('GET', '/profile/security/keys');
        self::assertCount(0, $crawler->filter('form[data-webauthn="register"]'));
        $this->client->request('POST', '/profile/security/keys/options', ['_token' => $csrf, 'name' => 'Phone', 'kind' => 'regular']);
        self::assertResponseStatusCodeSame(403);

        $this->prove($user);
        $this->client->request('POST', '/profile/security/keys/options', ['_token' => $csrf, 'name' => 'Phone', 'kind' => 'regular']);
        self::assertResponseIsSuccessful();
    }

    public function testJsonRequestsGetAJsonError(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => 'whatever'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['status', 'message', 'redirect'], array_keys($body));
        self::assertStringStartsWith('/profile/security/confirm', $body['redirect']);
    }

    public function testRememberedUsersAreSentToTheConfirmationToo(): void
    {
        $user = $this->createAccount(protected: true);
        $this->signInWithRememberMeCookieOnly($user);
        $token = $this->rotateCsrfToken();
        self::assertInstanceOf(RememberMeToken::class, self::getContainer()->get('security.token_storage')->getToken());

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('api-token', $this->freshUser($user)->getApiToken());

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertStringStartsWith('/profile/security/confirm', $body['redirect']);

        $this->prove($user);
        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testRememberedUsersOfRequiredAccountsAreSentToTurnItOn(): void
    {
        $admin = $this->createAccount(protected: false, roles: ['ROLE_ADMIN']);
        $this->signInWithRememberMeCookieOnly($admin);
        $token = $this->rotateCsrfToken();
        self::assertInstanceOf(RememberMeToken::class, self::getContainer()->get('security.token_storage')->getToken());

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertSame('api-token', $this->freshUser($admin)->getApiToken());

        $this->client->request('POST', '/profile/token/rotate', ['token' => $token], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('/profile/security/advanced-account-protection', $body['redirect']);
    }

    public function testRememberedUsersOfUnprotectedAccountsAreNotAffected(): void
    {
        $user = $this->createAccount(protected: false);
        $this->signInWithRememberMeCookieOnly($user);

        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects('/profile/');
        self::assertNotSame('api-token', $this->freshUser($user)->getApiToken());
    }

    public function testApiTokenRequestsAreNotAffected(): void
    {
        $user = $this->createAccount(protected: true);
        $package = self::createPackage('acme/package', 'https://github.com/acme/package', maintainers: [$user]);
        $this->store($package);

        $this->client->request('POST', '/api/update-package', ['payload' => json_encode(['repository' => 'https://github.com/acme/package'])], server: ['HTTP_Authorization' => 'Bearer protected:api-token']);
        self::assertResponseStatusCodeSame(202);
    }

    public function testEnableRemovesTotpAndBackupCodeAndSignsOutOtherSessions(): void
    {
        $user = $this->createAccount(protected: false);
        $user->setTotpSecret('secret');
        $user->setBackupCode('12345678');
        $this->store($user);
        $sessionBuster = $user->getSessionBuster();
        $this->client->loginUser($user);
        $this->prove($user);

        $crawler = $this->client->request('GET', '/profile/security/advanced-account-protection');
        $this->client->submit($crawler->filter('form[action="/profile/security/advanced-account-protection/enable"]')->form());
        self::assertResponseRedirects('/profile/security/advanced-account-protection');

        $user = $this->freshUser($user);
        self::assertTrue($user->hasAdvancedAccountProtection());
        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertFalse($user->isBackupCode('12345678'));
        self::assertNotSame($sessionBuster, $user->getSessionBuster());
        self::assertCount(1, $this->auditRecords($user, AuditLogEventType::AdvancedAccountProtectionEnabled));
        self::assertCount(1, $this->auditRecords($user, AuditLogEventType::TotpAuthenticationDeactivated));
        $subjects = array_map(static fn (Email $mail): ?string => $mail->getSubject(), $this->getMailerMessages());
        self::assertContains('Advanced Account Protection turned on for your Packagist.org account', $subjects);

        // Earlier proofs belong to the signed out sessions, so the next sensitive action needs a new confirmation
        $this->client->request('POST', '/profile/token/rotate', ['token' => $this->rotateCsrfToken()]);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testEnableRequiresAKeyThatVerifiesNow(): void
    {
        $user = $this->createAccount(protected: false);
        $user->setTotpSecret('secret');
        $this->store($user);
        $this->unavailableKeys[] = $user->getWebAuthnCredentials()[0]->toCredentialRecord()->publicKeyCredentialId;
        $this->client->loginUser($user);
        $this->prove($user);

        $crawler = $this->client->request('GET', '/profile/security/advanced-account-protection');
        $this->client->submit($crawler->filter('form[action="/profile/security/advanced-account-protection/enable"]')->form());
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger, .alert-error', 'temporarily unavailable');

        $user = $this->freshUser($user);
        self::assertFalse($user->hasAdvancedAccountProtection());
        self::assertTrue($user->isTotpAuthenticationEnabled());
    }

    public function testEnableRequiresARecentConfirmation(): void
    {
        $user = $this->createAccount(protected: false);
        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/profile/security/advanced-account-protection');
        $this->client->submit($crawler->filter('form[action="/profile/security/advanced-account-protection/enable"]')->form());
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm?return_to=', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertFalse($this->freshUser($user)->hasAdvancedAccountProtection());
    }

    public function testDisableIsRefusedWhileARuleRequiresTheMode(): void
    {
        $admin = $this->createAccount(protected: true, roles: ['ROLE_ADMIN']);
        $this->client->loginUser($admin);
        $this->prove($admin);

        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('.alert-info', 'Advanced Account Protection is required for your account.');
        self::assertSelectorNotExists('form[action="/profile/security/advanced-account-protection/disable"]');
    }

    public function testDisableIsRefusedWhenARuleStartsToApply(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $this->prove($user);
        $token = $this->formToken('/profile/security/advanced-account-protection', 'form[action="/profile/security/advanced-account-protection/disable"]');

        $user = $this->freshUser($user);
        $user->setRoles(['ROLE_BETA_USER', 'ROLE_DISABLE_PACKAGES']);
        $this->store($user);
        $this->client->loginUser($user);
        $this->prove($user);

        $this->client->request('POST', '/profile/security/advanced-account-protection/disable', ['_token' => $token]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertTrue($this->freshUser($user)->hasAdvancedAccountProtection());
        self::assertCount(0, $this->auditRecords($user, AuditLogEventType::AdvancedAccountProtectionDisabled));
    }

    public function testOnlyAvailableWithItsBetaRole(): void
    {
        $user = $this->createAccount(protected: false, roles: [], hardwareKeys: 0);
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/profile/security');
        self::assertSelectorNotExists('#advanced-account-protection-heading');
        self::assertSelectorNotExists('nav[aria-label="Account settings"] a[href="/profile/security/advanced-account-protection"]');

        // The passkeys beta alone is not enough, but this beta includes passkeys, which it needs
        $passkeysOnly = $this->createAccount(protected: false, roles: ['ROLE_BETA_MFA'], hardwareKeys: 0, username: 'passkeys');
        $this->client->loginUser($passkeysOnly);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertResponseStatusCodeSame(404);

        $tester = $this->createAccount(protected: false, roles: ['ROLE_BETA_AAP'], hardwareKeys: 0, username: 'tester');
        $this->client->loginUser($tester);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/profile/security/keys');
        self::assertResponseIsSuccessful();
    }

    public function testAProtectedAccountWithoutTheBetaRoleCanStillTurnItOff(): void
    {
        $user = $this->createAccount(protected: true, roles: []);
        $this->client->loginUser($user);

        $this->client->request('GET', '/profile/security');
        self::assertSelectorExists('#advanced-account-protection-heading');
        $token = $this->formToken('/profile/security/advanced-account-protection', 'form[action="/profile/security/advanced-account-protection/disable"]');
        self::assertResponseIsSuccessful();

        $this->prove($user);
        $this->client->request('POST', '/profile/security/advanced-account-protection/disable', ['_token' => $token]);
        self::assertResponseRedirects('/profile/security');
        self::assertFalse($this->freshUser($user)->hasAdvancedAccountProtection());
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-success', 'Advanced Account Protection is off.');
    }

    public function testAProtectedAccountWithoutTheBetaRolesCanReplaceItsKeysAfterASupportReset(): void
    {
        // A support reset removed every key, and protection stays on
        $user = $this->createAccount(protected: true, roles: [], hardwareKeys: 0);
        $this->client->loginUser($user);

        $this->client->request('GET', '/profile/security/keys');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-webauthn="register"]');
    }

    public function testRecoveryAdviceMatchesWhatTheAccountCanDo(): void
    {
        // No key left at all, for example after a support reset: a new one can be added
        $user = $this->createAccount(protected: true, hardwareKeys: 0);
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorExists('.alert-danger a[href="/profile/security/keys"]');
        $this->client->request('GET', '/profile/security/confirm');
        self::assertSelectorExists('.alert-warning a[href="/profile/security/keys"]');

        // Enrolled keys that can no longer confirm still need a confirmation to add another, so only a reset helps
        $user = $this->createAccount(protected: true, username: 'rejected');
        foreach ($user->getWebAuthnCredentials() as $key) {
            $this->rejectedKeys[] = $key->toCredentialRecord()->publicKeyCredentialId;
        }
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorTextContains('.alert-danger', 'request a support reset');
        self::assertSelectorNotExists('.alert-danger a[href="/profile/security/keys"]');
        $this->client->request('GET', '/profile/security/confirm');
        self::assertSelectorTextContains('.alert-warning', 'request a support reset');
        self::assertSelectorNotExists('.alert-warning a[href="/profile/security/keys"]');
    }

    #[TestWith([0, 'Add them to your account first.'])]
    #[TestWith([1, 'Add a second key to your account first.'])]
    public function testEnableRequiresTwoHardwareKeys(int $hardwareKeys, string $advice): void
    {
        $user = $this->createAccount(protected: false, hardwareKeys: $hardwareKeys);
        $this->client->loginUser($user);

        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorNotExists('form[action="/profile/security/advanced-account-protection/enable"]');
        self::assertSelectorTextContains('#advanced-account-protection-enable + p + ul + p', $advice);
        self::assertSelectorExists('a.btn[href="/profile/security/keys"]');
    }

    public function testEnableIsRefusedWhenAKeyStopsQualifying(): void
    {
        $user = $this->createAccount(protected: false);
        $this->client->loginUser($user);
        $this->prove($user);
        $token = $this->formToken('/profile/security/advanced-account-protection', 'form[action="/profile/security/advanced-account-protection/enable"]');
        $this->rejectedKeys[] = $user->getWebAuthnCredentials()[0]->toCredentialRecord()->publicKeyCredentialId;

        $this->client->request('POST', '/profile/security/advanced-account-protection/enable', ['_token' => $token]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertFalse($this->freshUser($user)->hasAdvancedAccountProtection());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger, .alert-error', 'requires at least two verified hardware security keys');
    }

    public function testOnlyOneHardwareKeyShowsAPermanentWarning(): void
    {
        $user = $this->createAccount(protected: true, hardwareKeys: 1);
        $this->client->loginUser($user);

        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorTextContains('.alert-warning', 'only one verified hardware security key');

        $user = $this->createAccount(protected: true, hardwareKeys: 2, username: 'twokeys');
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorNotExists('.alert-warning');
    }

    public function testFewerThanTwoKeysShowASiteWideWarning(): void
    {
        $user = $this->createAccount(protected: true, hardwareKeys: 1);
        $this->client->loginUser($user);
        $this->client->request('GET', '/profile/security');
        self::assertSelectorTextContains('.banner.alert-warning', 'Only one security key left.');
        self::assertSelectorExists('.banner.alert-warning a[href="/profile/security/advanced-account-protection"]');

        // These pages have their own, more detailed advice
        foreach (['/profile/security/advanced-account-protection', '/profile/security/confirm'] as $page) {
            $this->client->request('GET', $page);
            self::assertSelectorNotExists('.banner');
        }

        $this->rejectedKeys[] = $user->getWebAuthnCredentials()[0]->toCredentialRecord()->publicKeyCredentialId;
        $this->client->request('GET', '/profile/security');
        self::assertSelectorTextContains('.banner.alert-warning', 'No usable security key left.');

        foreach ([$this->createAccount(protected: true, username: 'twokeys'), $this->createAccount(protected: false, hardwareKeys: 1, username: 'unprotected')] as $user) {
            $this->client->loginUser($user);
            $this->client->request('GET', '/profile/security');
            self::assertSelectorNotExists('.banner');
        }
    }

    public function testDisableRequiresARecentConfirmation(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $token = $this->formToken('/profile/security/advanced-account-protection', 'form[action="/profile/security/advanced-account-protection/disable"]');

        $this->client->request('POST', '/profile/security/advanced-account-protection/disable', ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertTrue($this->freshUser($user)->hasAdvancedAccountProtection());

        $this->prove($user);
        $this->client->request('POST', '/profile/security/advanced-account-protection/disable', ['_token' => $token]);
        self::assertResponseRedirects('/profile/security/advanced-account-protection');
        self::assertFalse($this->freshUser($user)->hasAdvancedAccountProtection());
        self::assertCount(1, $this->auditRecords($user, AuditLogEventType::AdvancedAccountProtectionDisabled));
        $subjects = array_map(static fn (Email $mail): ?string => $mail->getSubject(), $this->getMailerMessages());
        self::assertContains('Advanced Account Protection turned off for your Packagist.org account', $subjects);
    }

    public function testTurningItOnOrOffRefusesAnInvalidCsrfToken(): void
    {
        $user = $this->createAccount(protected: false);
        $this->client->loginUser($user);
        $this->prove($user);

        foreach (['invalid', null] as $token) {
            $this->client->request('POST', '/profile/security/advanced-account-protection/enable', $token === null ? [] : ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertFalse($this->freshUser($user)->hasAdvancedAccountProtection());

        $protected = $this->createAccount(protected: true, username: 'other');
        $this->client->loginUser($protected);
        $this->prove($protected);

        foreach (['invalid', null] as $token) {
            $this->client->request('POST', '/profile/security/advanced-account-protection/disable', $token === null ? [] : ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertTrue($this->freshUser($protected)->hasAdvancedAccountProtection());
    }

    public function testKeysCanBeRemovedDownToTheLastOne(): void
    {
        $user = $this->createAccount(protected: true);
        [$first, $last] = $user->getWebAuthnCredentials();
        $this->client->loginUser($user);
        $this->prove($user);
        $token = $this->formToken('/profile/security/keys', 'form[action$="/edit"]');

        // Two keys are only required for turning it on
        $this->client->request('POST', '/profile/security/keys/'.$first->id.'/edit', ['_token' => $token, 'action' => 'remove']);
        self::assertResponseRedirects();
        self::getEM()->clear();
        self::assertNotNull(self::getEM()->find(WebAuthnCredential::class, $first->id)?->revokedAt);
        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorTextContains('.alert-warning', 'only one verified hardware security key');

        // Removing a key asks for a new confirmation before the next change
        $this->prove($user);
        $this->client->request('POST', '/profile/security/keys/'.$last->id.'/edit', ['_token' => $token, 'action' => 'remove']);
        self::assertResponseRedirects();
        self::getEM()->clear();
        self::assertNull(self::getEM()->find(WebAuthnCredential::class, $last->id)?->revokedAt);
        $session = $this->client->getSession();
        self::assertNotNull($session);
        self::assertSame(['You cannot remove this key while Advanced Account Protection is on, as no other hardware security key on your account can confirm right now.'], $session->getFlashBag()->peek('error'));
    }

    public function testAKeyRejectedByCurrentFidoMetadataDoesNotCount(): void
    {
        $user = $this->createAccount(protected: true, hardwareKeys: 2);
        [$working, $spare] = $user->getWebAuthnCredentials();
        $this->rejectedKeys[] = $spare->toCredentialRecord()->publicKeyCredentialId;
        $this->client->loginUser($user);
        $this->prove($user);

        $this->client->request('GET', '/profile/security/advanced-account-protection');
        self::assertSelectorTextContains('.alert-warning', 'only one verified hardware security key');

        $token = $this->formToken('/profile/security/keys', 'form[action$="/edit"]');
        $this->client->request('POST', '/profile/security/keys/'.$working->id.'/edit', ['_token' => $token, 'action' => 'remove']);
        self::assertResponseRedirects();
        self::getEM()->clear();
        self::assertNull(self::getEM()->find(WebAuthnCredential::class, $working->id)?->revokedAt);

        $this->client->request('POST', '/profile/security/keys/'.$spare->id.'/edit', ['_token' => $token, 'action' => 'remove']);
        self::assertResponseRedirects();
        self::getEM()->clear();
        self::assertNotNull(self::getEM()->find(WebAuthnCredential::class, $spare->id)?->revokedAt);
    }

    public function testAuthenticatorAppCannotBeAdded(): void
    {
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($user);
        $this->prove($user);

        $this->client->request('GET', '/users/protected/totp/enable');
        self::assertResponseRedirects('/profile/security/authenticator');
        self::assertFalse($this->freshUser($user)->isTotpAuthenticationEnabled());
    }

    public function testPasswordResetDoesNotSignIn(): void
    {
        $user = $this->createAccount(protected: true);
        $user->initializeConfirmationToken();
        $user->setPasswordRequestedAt(new \DateTimeImmutable());
        $this->store($user);

        $crawler = $this->client->request('GET', '/reset-password/reset/'.$user->getConfirmationToken());
        $form = $crawler->selectButton('Reset password')->form();
        $this->client->submit($form, [
            'reset_password_form[plainPassword]' => 'a-new-long-password-123',
        ]);
        self::assertResponseRedirects('/login/');

        $this->client->request('GET', '/profile/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAdminChangingAnEmailNeedsARecentConfirmation(): void
    {
        $admin = $this->createAccount(protected: true, roles: ['ROLE_ADMIN'], username: 'admin');
        $user = $this->createAccount(protected: true);
        $this->client->loginUser($admin);

        // The form stays on the page, submitting it leads to the confirmation
        $crawler = $this->client->request('GET', '/users/protected/');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Update Email')->form(['admin_update_email_form[email]' => 'new@example.org']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('protected@example.org', $this->freshUser($user)->getEmail());

        $this->prove($admin);
        $this->client->submit($form);
        self::assertResponseRedirects('/users/protected/');
        self::assertSame('new@example.org', $this->freshUser($user)->getEmail());
        $recipients = array_map(static fn (Email $mail): string => $mail->getTo()[0]->getAddress(), $this->getMailerMessages());
        self::assertContains('protected@example.org', $recipients);
        self::assertContains('new@example.org', $recipients);
        self::assertCount(1, $this->auditRecords($user, AuditLogEventType::EmailChanged));
    }

    /**
     * @param list<string> $roles Beta users by default, as Advanced Account Protection is behind ROLE_BETA_AAP
     */
    private function createAccount(bool $protected, array $roles = ['ROLE_BETA_USER'], int $hardwareKeys = 2, string $username = 'protected'): User
    {
        $user = self::createUser($username, $username.'@example.org', apiToken: 'api-token', safeApiToken: 'safe-api-token', githubId: (string) random_int(1000, 999999), roles: $roles);
        $this->store($user);

        for ($i = 0; $i < $hardwareKeys; ++$i) {
            $this->addHardwareKey($user, 'Key '.$i);
        }

        if ($protected) {
            $user->enableAdvancedAccountProtection(new \DateTimeImmutable());
        }

        $this->store($user);

        return $user;
    }

    private function confirmationReturnTo(): string
    {
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['return_to'] ?? null);

        return $query['return_to'];
    }

    private function prove(User $user, int $age = 0, bool $hardware = true): void
    {
        $this->proveRecentConfirmation($this->freshUser($user), $age, $hardware);
    }

    /**
     * A remember-me sign-in is never fully authenticated, which the firewall handles apart from a regular one.
     */
    private function signInWithRememberMeCookieOnly(User $user): void
    {
        $expires = time() + 3600;
        $hasher = self::getContainer()->get('security.authenticator.remember_me_signature_hasher.main');
        self::assertInstanceOf(SignatureHasher::class, $hasher);
        $details = new RememberMeDetails($user->getUserIdentifier(), $expires, $hasher->computeSignatureHash($user, $expires));

        $this->client->restart();
        $this->client->getCookieJar()->set(new Cookie('pauth', $details->toString()));
    }

    private function rotateCsrfToken(): string
    {
        $crawler = $this->client->request('GET', '/profile/');

        return (string) $crawler->filter('form.rotate input[name="token"]')->attr('value');
    }

    private function formToken(string $page, string $form): string
    {
        $crawler = $this->client->request('GET', $page);

        return (string) $crawler->filter($form.' input[name="_token"]')->attr('value');
    }

    private function freshUser(User $user): User
    {
        self::getEM()->clear();
        $fresh = self::getEM()->find(User::class, $user->getId());
        self::assertNotNull($fresh);

        return $fresh;
    }

    /**
     * @return list<AuditRecord>
     */
    private function auditRecords(User $user, AuditLogEventType $type): array
    {
        return array_values(self::getEM()->getRepository(AuditRecord::class)->findBy(['type' => $type, 'userId' => $user->getId()]));
    }
}
