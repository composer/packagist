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

namespace App\Tests\Security;

use App\Entity\AuditRecord;
use App\Entity\User;
use App\Log\AuditLogEventType;
use App\Security\EmailVerifier;
use App\Tests\IntegrationTestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Exception\ExpiredSignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnsignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;
use Symfony\Component\HttpFoundation\Request;

class EmailVerifierTest extends IntegrationTestCase
{
    private EmailVerifier $emailVerifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emailVerifier = static::getContainer()->get(EmailVerifier::class);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());

        parent::tearDown();
    }

    public function testHandleEmailConfirmationSuccess(): void
    {
        $user = $this->createDisabledUser();

        $this->assertFalse($user->isEmailVerified());
        $this->assertTrue($this->emailVerifier->handleEmailConfirmation(Request::create($this->sendConfirmation($user)), $user));

        $this->assertTrue($user->isEnabled());
        $this->assertTrue($user->isEmailVerified());

        $em = self::getEM();
        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::UserVerified, 'userId' => $user->getId()]);
        $this->assertNotNull($record, 'No audit record was created');
        $this->assertSame('user', $record->attributes['user']['username']);
        $this->assertSame('user@example.org', $record->attributes['email']);
    }

    public function testReusedLinkDoesNotVerifyAgain(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        $this->assertTrue($this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user));
        $this->assertFalse($this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user));

        $records = self::getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::UserVerified, 'userId' => $user->getId()]);
        $this->assertCount(1, $records);
    }

    public function testLinkConfirmsTheAddressOfAnEnabledAccount(): void
    {
        // Enabled, but the address is not confirmed, for example after an address change.
        $user = self::createUser('user', 'user@example.org', emailVerified: false);
        $this->store($user);
        $signedUrl = $this->sendConfirmation($user);

        $this->assertTrue($this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user));
        $this->assertTrue($user->isEnabled());
        $this->assertTrue($user->isEmailVerified());

        $this->assertFalse($this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user));
        $records = self::getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::UserVerified, 'userId' => $user->getId()]);
        $this->assertCount(1, $records);
    }

    public function testInvalidLinkIsRejectedForVerifiedUser(): void
    {
        $user = self::createUser('user', 'user@example.org');
        $this->store($user);

        $this->expectException(UnsignedUriException::class);
        $this->emailVerifier->handleEmailConfirmation(Request::create('https://packagist.org/register/verify?id='.$user->getId()), $user);
    }

    public function testConfirmationEmailContainsSignedUrl(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        $this->assertEmailCount(1);
        $message = self::getMailerMessage();
        $this->assertInstanceOf(TemplatedEmail::class, $message);
        $this->assertStringContainsString($signedUrl, (string) $message->getTextBody());
        $this->assertStringContainsString('This link will expire in 1 hour.', (string) $message->getTextBody());
        $this->assertStringContainsString(htmlspecialchars($signedUrl), (string) $message->getHtmlBody());
    }

    public function testExpiredLinkIsRejected(): void
    {
        Clock::set($mockClock = new MockClock());

        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        $mockClock->sleep(3599);
        $this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user);
        $this->assertTrue($user->isEnabled());

        $user->setEnabled(false);
        $mockClock->sleep(1);

        try {
            $this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user);
            $this->fail('Expected the expired link to be rejected');
        } catch (ExpiredSignedUriException) {
            $this->assertFalse($user->isEnabled());
        }
    }

    public function testLinkWithTamperedUserIdIsRejected(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);
        $tamperedUrl = str_replace('id='.$user->getId(), 'id='.($user->getId() + 1), $signedUrl);
        $this->assertNotSame($signedUrl, $tamperedUrl);

        // verified against the same user, so only the id differs from what was signed
        $this->expectException(UnverifiedSignedUriException::class);
        $this->emailVerifier->handleEmailConfirmation(Request::create($tamperedUrl), $user);
    }

    public function testLinkIsRejectedAfterEmailChange(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        $user->setEmail('changed@example.org');

        try {
            $this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user);
            $this->fail('Expected the link sent to the previous address to be rejected');
        } catch (UnverifiedSignedUriException) {
            $this->assertFalse($user->isEnabled());
        }
    }

    public function testLinkIsRejectedIfAnotherRequestChangesTheEmail(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        // $user keeps the old address, like a request that loaded it before the change was saved
        $this->updateRow($user, ['email' => 'changed@example.org', 'email_canonical' => 'changed@example.org']);

        try {
            $this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user);
            $this->fail('Expected the link sent to the previous address to be rejected');
        } catch (UnverifiedSignedUriException) {
        }

        self::getEM()->clear();
        $user = self::getEM()->find(User::class, $user->getId());
        $this->assertNotNull($user);
        $this->assertSame('changed@example.org', $user->getEmail());
        $this->assertFalse($user->isEnabled());
        $this->assertFalse($user->isEmailVerified());
        $this->assertSame([], self::getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::UserVerified, 'userId' => $user->getId()]));
    }

    public function testLinkIsNotUsedTwiceIfAnotherRequestConfirmsTheEmail(): void
    {
        $user = $this->createDisabledUser();
        $signedUrl = $this->sendConfirmation($user);

        $this->updateRow($user, ['enabled' => 1, 'emailVerifiedAt' => '2026-01-01 00:00:00']);

        $this->assertFalse($this->emailVerifier->handleEmailConfirmation(Request::create($signedUrl), $user));
        $this->assertSame([], self::getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::UserVerified, 'userId' => $user->getId()]));
    }

    public function testEmailChangeClearsAConfirmationSavedByAnotherRequest(): void
    {
        $user = self::createUser('user', 'user@example.org', emailVerified: false);
        $this->store($user);

        $this->updateRow($user, ['emailVerifiedAt' => '2026-01-01 00:00:00']);
        $user->setEmail('changed@example.org');
        self::getEM()->flush();

        self::getEM()->clear();
        $user = self::getEM()->find(User::class, $user->getId());
        $this->assertNotNull($user);
        $this->assertSame('changed@example.org', $user->getEmail());
        $this->assertFalse($user->isEmailVerified());
    }

    public function testUnsignedLinkIsRejected(): void
    {
        $user = $this->createDisabledUser();

        $this->expectException(UnsignedUriException::class);
        $this->emailVerifier->handleEmailConfirmation(Request::create('https://packagist.org/register/verify?id='.$user->getId()), $user);
    }

    /**
     * @param array<string, string|int> $values
     */
    private function updateRow(User $user, array $values): void
    {
        self::getEM()->getConnection()->update('fos_user', $values, ['id' => $user->getId()]);
    }

    private function createDisabledUser(): User
    {
        $user = self::createUser('user', 'user@example.org', enabled: false);
        $this->store($user);

        return $user;
    }

    private function sendConfirmation(User $user): string
    {
        $email = new TemplatedEmail()
            ->from('noreply@example.org')
            ->to($user->getEmail())
            ->subject('Please confirm your email')
            ->htmlTemplate('registration/confirmation_email.html.twig')
            ->textTemplate('registration/confirmation_email.txt.twig');

        $this->emailVerifier->sendEmailConfirmation('register_confirm_email', $user, $email);

        $signedUrl = $email->getContext()['signedUrl'];
        $this->assertIsString($signedUrl);

        return $signedUrl;
    }
}
