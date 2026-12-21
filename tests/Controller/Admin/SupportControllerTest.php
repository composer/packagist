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

namespace App\Tests\Controller\Admin;

use App\Entity\AuditRecord;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SupportRequest;
use App\Entity\SupportRequestMessage;
use App\Entity\SupportRequestRepository;
use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Event\SecondFactorsResetEvent;
use App\Log\AuditLogEventType;
use App\Model\PackageManager;
use App\Service\IpGeolocator;
use App\Support\Attributes\AccountDeletionAttributes;
use App\Support\Attributes\LostTotpAttributes;
use App\Support\Attributes\PackageDeletionAttributes;
use App\Support\Attributes\PackageTransferAttributes;
use App\Support\Attributes\PackageUnfreezeAttributes;
use App\Support\Attributes\PackageUrlChange;
use App\Support\Attributes\PackageUrlChangeAttributes;
use App\Support\Attributes\VendorClaimAttributes;
use App\Support\PackageDisposition;
use App\Support\SupportRequestStatus;
use App\Tests\IntegrationTestCase;
use App\Util\IpAddress;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

class SupportControllerTest extends IntegrationTestCase
{
    public function testQueueDeniedWithoutAnyActionableType(): void
    {
        // Reaches /admin/, but cannot action any kind of support request.
        $mod = self::createUser('listmod', 'listmod@example.org', roles: ['ROLE_ADMIN_FILTER_LISTS']);
        $this->store($mod);

        $this->client->loginUser($mod);
        $this->client->request('GET', '/admin/support/');

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testQueueShowsOnlyTheTypesTheAdminCanAction(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $transfer = SupportRequest::create($requester, 'Please move it.', new PackageTransferAttributes(['acme/thing']));
        $lostTotp = SupportRequest::create($requester, null, LostTotpAttributes::fromCancelToken('token', null));
        $this->store($transfer, $lostTotp);

        $this->client->loginUser($admin);
        $html = $this->client->request('GET', '/admin/support/')->html();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString($transfer->publicId, $html);
        self::assertStringNotContainsString($lostTotp->publicId, $html);
    }

    public function testAdminMenuShowsNoCountWithoutOpenRequests(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($admin);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');
        $link = $crawler->filter('ul.nav-tabs a[href="/admin/support/"]');
        self::assertSame('Support', $link->text());
        self::assertCount(1, $link->filter('span.icon-megaphone[aria-hidden="true"]'));
        self::assertCount(0, $link->filter('.badge'));
    }

    public function testAdminMenuShowsTheOpenRequestCount(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $otherRequester = self::createUser('other', 'other@example.org');
        $this->store($admin, $requester, $otherRequester);
        $this->store(
            SupportRequest::create($requester, 'Please move it.', new PackageTransferAttributes(['acme/thing'])),
            SupportRequest::create($otherRequester, 'And this one.', new PackageTransferAttributes(['acme/other'])),
        );

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');
        self::assertSame('Support 2', $crawler->filter('ul.nav-tabs a[href="/admin/support/"]')->text());
        self::assertSame('2', $crawler->filter('ul.nav-tabs a[href="/admin/support/"] .badge.bg-warning')->text());
    }

    public function testDetailOfAnUnactionableTypeIsDenied(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $lostTotp = SupportRequest::create($requester, null, LostTotpAttributes::fromCancelToken('token', null));
        $this->store($lostTotp);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/support/'.$lostTotp->publicId);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testRequestDatesAreMarkedForClientSideFormatting(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $createdAt = $request->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');
        self::assertCount(1, $crawler->filter('tr:contains("'.$request->publicId.'") time.js-date[datetime="'.$createdAt.'"]'));

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();
        $filed = $crawler->filter('p:contains("filed") time.js-date');
        self::assertSame($createdAt, $filed->first()->attr('datetime'));
    }

    public function testInternalNoteIsStoredAndNeverEmailed(): void
    {
        [$admin, $request] = $this->givenTransferRequest();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $form = $crawler->selectButton('Add note')->form();
        $form->setValues(['contents' => 'Checked the repo, looks legit.']);

        $this->client->enableProfiler();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $this->assertEmailCount(0);

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertTrue($message->internal);
        self::assertSame('Checked the repo, looks legit.', $message->contents);
    }

    public function testReplyIsStoredAndEmailedToTheRequester(): void
    {
        [$admin, $request, $requester] = $this->givenTransferRequest();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $form = $crawler->selectButton('Send reply')->form();
        $form->setValues(['contents' => 'All three packages are yours now.']);

        $this->client->enableProfiler();
        $this->client->submit($form);

        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        self::assertNotNull($mail);
        $this->assertEmailHeaderSame($mail, 'To', $requester->getEmail());
        self::assertStringContainsString('All three packages are yours now.', $mail->getTextBody());

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertFalse($message->internal);
    }

    /** Confirming on send would throw away what was typed, while the actions that change things still ask. */
    public function testNotesAndRepliesNeedNoRecentConfirmation(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        $this->proveRecentConfirmation($admin, age: 3600);

        $this->client->submit($crawler->selectButton('Send reply')->form(['contents' => 'All three packages are yours now.']));
        self::assertResponseRedirects('/admin/support/'.$request->publicId);
        $this->client->submit($crawler->selectButton('Add note')->form(['contents' => 'Checked the vendor.']));
        self::assertResponseRedirects('/admin/support/'.$request->publicId);

        self::getEM()->clear();
        $messages = self::getEM()->getRepository(SupportRequestMessage::class)->findBy(['request' => $request->id->toBinary()]);
        self::assertSame(['All three packages are yours now.', 'Checked the vendor.'], array_map(static fn (SupportRequestMessage $m): string => $m->contents, $messages));

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/status', [
            'token' => $this->csrfTokenFor($request),
            'status' => 'resolved',
        ]);
        self::assertStringContainsString('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(SupportRequestStatus::Open, $this->reload($request)->status);
    }

    public function testResolveThenReopen(): void
    {
        [$admin, $request] = $this->givenTransferRequest();

        $this->client->loginUser($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/status', [
            'token' => $this->csrfTokenFor($request),
            'status' => 'resolved',
        ]);
        self::assertSame(SupportRequestStatus::Resolved, $this->reload($request)->status);

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/status', [
            'token' => $this->csrfTokenFor($request),
            'status' => 'open',
        ]);

        $reopened = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reopened->status);
        self::assertNull($reopened->resolvedAt);
    }

    public function testGrantingASecondFactorResetRequiresTheDisableSecondFactorRole(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = $this->twoFactorUser();
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, null, LostTotpAttributes::fromCancelToken('token', null));
        $this->store($request);

        $this->client->loginUser($admin);
        // Denied before the token is even looked at, so its value does not matter here.
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => 'irrelevant']);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertTrue($this->reload($request)->user->isTotpAuthenticationEnabled());
    }

    #[TestWith(['grant-second-factor-reset'])]
    #[TestWith(['grant-totp-reset'])]
    public function testGrantDisablesTwoFactorResolvesAndNotifiesTheUser(string $action): void
    {
        [$admin, $request, $requester] = $this->givenTwoFactorRequest();

        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);

        $this->client->enableProfiler();
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/'.$action, ['token' => $token]);

        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Resolved, $reloaded->status);
        self::assertNotNull($reloaded->resolvedAt);
        self::assertFalse($reloaded->user->isTotpAuthenticationEnabled());

        // The security alert and the support reply serve different purposes
        $this->assertEmailCount(2);
        foreach ($this->getMailerMessages() as $mail) {
            $this->assertEmailHeaderSame($mail, 'To', $requester->getEmail());
        }
        self::assertEmailTextBodyContains(self::getMailerMessage(), 'Username: '.$requester->getUsername());
        self::assertEmailTextBodyContains(self::getMailerMessage(), 'Time:');

        $audit = self::getEM()->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::TotpAuthenticationDeactivated->value,
            'userId' => $requester->getId(),
        ]);
        self::assertNotNull($audit, 'the deactivation must be attributable to the affected user, not just the actor');
        self::assertSame($admin->getId(), $audit->actorId);
        self::assertStringContainsString($request->publicId, (string) $audit->attributes['reason']);
    }

    public function testGrantResolvesWithoutNotifyingWhenNoFactorsRemain(): void
    {
        [$admin, $request, $requester] = $this->givenTwoFactorRequest();
        $requester->setTotpSecret(null);
        self::getEM()->flush();
        $this->client->loginUser($admin);

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $this->csrfTokenFor($request)]);
        self::assertResponseRedirects('/admin/support/'.$request->publicId);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-info', 'Two-factor authentication was already off');
        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Resolved, $reloaded->status);
        self::assertNull($this->firstMessage($reloaded));
        self::assertEmailCount(0);
    }

    public function testGrantDoesNotOverwriteAConcurrentOwnerCancellation(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $dispatcher = self::getService(EventDispatcherInterface::class);

        $cancel = static function () use ($request): void {
            $repository = self::getService(SupportRequestRepository::class);
            $loaded = $repository->findOneByPublicId($request->publicId);
            self::assertNotNull($loaded);
            self::assertTrue($loaded->isOpen());
            self::assertTrue($repository->transitionOpenRequest($loaded, SupportRequestStatus::Closed, new \DateTimeImmutable()));
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $cancel);

        try {
            $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $token]);
            self::assertResponseRedirects('/admin/support/'.$request->publicId);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $cancel);
        }

        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Closed, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
        self::assertNull($this->firstMessage($reloaded));
        self::assertEmailCount(0);
    }

    public function testGrantShowsARetryMessageWhenTheAccountChanges(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $dispatcher = self::getService(EventDispatcherInterface::class);

        $change = static function () use ($request): void {
            $loaded = self::getService(SupportRequestRepository::class)->findOneByPublicId($request->publicId);
            self::assertNotNull($loaded);
            self::getEM()->getConnection()->update('fos_user', [
                'sessionBuster' => $loaded->user->getSessionBuster() + 1,
            ], ['id' => $loaded->user->getId()]);
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $change);

        try {
            $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $token]);
            self::assertResponseRedirects('/admin/support/'.$request->publicId);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $change);
        }

        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Review the request and try again.');
        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
    }

    public function testGrantClaimRollsBackIfFactorRemovalFails(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $dispatcher = self::getService(EventDispatcherInterface::class);

        $failure = new \RuntimeException('Factor removal failed');
        $fail = static function (SecondFactorsResetEvent $event) use ($failure): never {
            self::assertFalse($event->user->hasSecondFactorAuthenticationEnabled());
            self::getEM()->flush();

            throw $failure;
        };
        $dispatcher->addListener(SecondFactorsResetEvent::class, $fail, -100);
        $this->client->catchExceptions(false);

        try {
            $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $token]);
            self::fail('Expected factor removal to fail');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        } finally {
            $dispatcher->removeListener(SecondFactorsResetEvent::class, $fail);
        }

        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
        self::assertNull($this->firstMessage($reloaded));
        self::assertEmailCount(0);
    }

    public function testGrantIsRefusedWhileTheCoolingOffPeriodRuns(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest(approvableAt: new \DateTimeImmutable('+24 hours'));

        $this->client->loginUser($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $this->csrfTokenFor($request)]);

        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
    }

    /** Freezing between the request and the approval must not leave a way back into the account. */
    public function testGrantIsRefusedForAFrozenAccount(): void
    {
        [$admin, $request, $requester] = $this->givenTwoFactorRequest();

        $requester->freeze(UserFreezeReason::BadActor);
        self::getEM()->flush();

        $this->client->loginUser($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $this->csrfTokenFor($request)]);

        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
    }

    public function testGrantRefusesAnAccountFrozenAfterItWasLoaded(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $dispatcher = self::getService(EventDispatcherInterface::class);

        $freeze = static function () use ($request): void {
            $loaded = self::getService(SupportRequestRepository::class)->findOneByPublicId($request->publicId);
            self::assertNotNull($loaded);
            self::assertFalse($loaded->user->isFrozen());
            self::getEM()->getConnection()->update('fos_user', [
                'frozen' => UserFreezeReason::BadActor->value,
            ], ['id' => $loaded->user->getId()]);
        };
        $dispatcher->addListener(KernelEvents::CONTROLLER, $freeze);

        try {
            $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $token]);
            self::assertResponseRedirects('/admin/support/'.$request->publicId);
        } finally {
            $dispatcher->removeListener(KernelEvents::CONTROLLER, $freeze);
        }

        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'This account is frozen');
        $reloaded = $this->reload($request);
        self::assertSame(SupportRequestStatus::Open, $reloaded->status);
        self::assertTrue($reloaded->user->isTotpAuthenticationEnabled());
    }

    public function testGrantIsRejectedForOtherRequestTypes(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, 'Please move it.', new PackageTransferAttributes(['acme/thing']));
        $this->store($request);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/grant-second-factor-reset', ['token' => $this->csrfTokenFor($request)]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testActionsRequireACsrfToken(): void
    {
        [$admin, $request] = $this->givenTransferRequest();

        $this->client->loginUser($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/status', ['status' => 'closed']);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame(SupportRequestStatus::Open, $this->reload($request)->status);
    }

    /**
     * The count comes from a grouped query rather than the message collection, so it is the kind of
     * thing that can silently come back empty while every row still renders a plausible "0".
     */
    public function testRequesterWithAdvancedAccountProtectionIsMarked(): void
    {
        [$admin, $request, $requester] = $this->givenTransferRequest();
        $requester->enableAdvancedAccountProtection(new \DateTimeImmutable());
        $this->store($requester);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');
        self::assertCount(1, $crawler->filter('tbody tr')->first()->filter('[data-test="aap-badge"]'));

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(1, $crawler->filter('.package-header [data-test="aap-badge"]'));
    }

    public function testRequesterWithoutAdvancedAccountProtectionIsNotMarked(): void
    {
        [$admin, $request] = $this->givenTransferRequest();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');
        self::assertCount(1, $crawler->filter('tbody tr'));
        self::assertCount(0, $crawler->filter('[data-test="aap-badge"]'));

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-test="aap-badge"]'));
    }

    public function testQueueShowsTheRealNoteCountPerRow(): void
    {
        [$admin, $request] = $this->givenTransferRequest();

        $this->store(
            SupportRequestMessage::internalNote($request, 'Checked the repo.', $admin),
            SupportRequestMessage::reply($request, 'Asked them to confirm.', $admin),
        );

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');

        self::assertResponseIsSuccessful();
        self::assertSame('2', trim($crawler->filter('tbody tr')->first()->filter('td')->eq(4)->text()));
    }

    /**
     * Both halves matter: an unescaped % matches every row, and escaping it with the wrong character
     * matches none. Only a literal % passes both assertions.
     */
    public function testQueueSearchTreatsWildcardsAsLiteralText(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $odd = self::createUser('oddone', 'oddone@example.org');
        $plain = self::createUser('plainone', 'plainone@example.org');
        $this->store($admin, $odd, $plain);

        $withWildcard = SupportRequest::create($odd, 'Please move it.', new PackageTransferAttributes(['acme/th%ing']));
        $withoutWildcard = SupportRequest::create($plain, 'Please move it.', new PackageTransferAttributes(['acme/thing']));
        $this->store($withWildcard, $withoutWildcard);

        $this->client->loginUser($admin);

        $html = $this->client->request('GET', '/admin/support/?search=%25')->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($withWildcard->publicId, $html, 'a literal % should still find the row containing one');
        self::assertStringNotContainsString($withoutWildcard->publicId, $html, '% must not act as a wildcard');

        // An ordinary term keeps working.
        $html = $this->client->request('GET', '/admin/support/?search=plainone')->html();
        self::assertStringContainsString($withoutWildcard->publicId, $html);
        self::assertStringNotContainsString($withWildcard->publicId, $html);
    }

    public function testQueueSearchFindsUrlChangeRequestsByPackageName(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $mover = self::createUser('mover', 'mover@example.org');
        $this->store($admin, $mover);
        $request = SupportRequest::create($mover, 'It moved.', new PackageUrlChangeAttributes([new PackageUrlChange('acme/console', 'https://example.org/acme/console')]));
        $this->store($request);

        $this->client->loginUser($admin);

        $html = $this->client->request('GET', '/admin/support/?search=acme/console')->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($request->publicId, $html);

        $html = $this->client->request('GET', '/admin/support/?search=acme/other')->html();
        self::assertStringNotContainsString($request->publicId, $html);
    }

    /**
     * js/search.js runs on every page and reads `q`, `query`, `type` and `tags` straight off the
     * query string: it redirects to /search/ when it sees a filter without a query, and otherwise
     * un-hides the package search over whatever page you are on. Neither shows up in a server-side
     * assertion, so this guards the filter form's names instead.
     */
    public function testQueueFilterNamesDoNotCollideWithTheGlobalSearch(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($admin);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/support/');
        self::assertResponseIsSuccessful();

        // Scoped to the queue's own form: the layout's package search box legitimately owns `query`,
        // which is the whole reason these two namespaces must not overlap.
        $filters = $crawler->filter('form[action="/admin/support/"]');
        self::assertCount(1, $filters);

        foreach (['q', 'query', 'type', 'tags'] as $reserved) {
            self::assertCount(0, $filters->filter('[name="'.$reserved.'"]'), $reserved.' is read by js/search.js and must not name a support queue filter');
        }
        self::assertCount(1, $filters->filter('[name="search"]'));
        self::assertCount(1, $filters->filter('[name="requestType"]'));
    }

    public function testInviteButtonHandsThePackageToTheRequesterOnceTheyAccept(): void
    {
        [$admin, $request, $requester] = $this->givenTransferRequest();
        $previous = self::createUser('goneaway', 'goneaway@example.org');
        $this->store($previous);
        $one = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$previous]);
        $two = self::createPackage('acme/two', 'https://example.org/acme/two', maintainers: [$previous]);
        $this->store($one, $two);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->client->enableProfiler();
        $this->client->submit($crawler->selectButton('Invite requester')->form());
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        // Only the requester is mailed. The previous maintainer is told when the requester accepts.
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage(0);
        self::assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'requester@example.org');

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'acme/one']);
        self::assertNotNull($reloaded);
        self::assertSame(['goneaway'], array_map(static fn (User $u): string => $u->getUsername(), $reloaded->getMaintainers()->toArray()));

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertTrue($message->internal);
        self::assertSame('Invited requester to take over acme/one. The current maintainers are removed when requester accepts.', $message->contents);

        // The row now reports the invitation. The button stays, so that the admin can still remove
        // the current maintainers.
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        $rows = $crawler->filter('table tbody tr');
        self::assertCount(1, $rows->eq(0)->filter('.badge:contains("Invited")'));
        self::assertCount(1, $rows->eq(0)->filter('button'));
        self::assertCount(0, $rows->eq(1)->filter('.badge:contains("Invited")'));
        self::assertCount(1, $rows->eq(1)->filter('button'));

        // Accepting hands the package over: the maintainer the request was filed about is gone.
        $em = self::getEM();
        $invitation = $em->getRepository(MaintainerInvitation::class)->findOneBy(['package' => $reloaded->getId()]);
        self::assertNotNull($invitation);
        self::getContainer()->get(PackageManager::class)->acceptMaintainerInvitation($invitation);
        $em->flush();
        self::assertSame(['requester'], array_values(array_map(static fn (User $u): string => $u->getUsername(), $invitation->package->getMaintainers()->toArray())));

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(1, $crawler->filter('table tbody tr')->eq(0)->filter('.badge:contains("Transferred")'));
    }

    public function testRemoveNowTakesThePackageFromTheCurrentMaintainersAtOnce(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $hijacker = self::createUser('hijacker', 'hijacker@example.org');
        $this->store($hijacker);
        $one = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$hijacker]);
        $this->store($one);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        $form = $crawler->selectButton('Invite requester')->form();
        $form['removeCurrentMaintainersNow']->tick();
        $this->client->enableProfiler();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        // The requester gets the invitation, the removed maintainer the removal notice.
        $this->assertEmailCount(2);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'acme/one']);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->getMaintainers()->isEmpty(), 'the hijacker can no longer cancel the invitation');
        $invitation = $em->getRepository(MaintainerInvitation::class)->findOneBy(['package' => $reloaded->getId()]);
        self::assertNotNull($invitation);
        self::assertFalse($invitation->completesTransfer());

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertSame('Removed the maintainers of acme/one and invited requester to maintain it.', $message->contents);
    }

    public function testCurrentMaintainersCanStillBeRemovedAfterTheInvitation(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $hijacker = self::createUser('hijacker', 'hijacker@example.org');
        $this->store($hijacker);
        $one = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$hijacker]);
        $this->store($one);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        $this->client->submit($crawler->selectButton('Invite requester')->form());

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        $form = $crawler->selectButton('Invite requester')->form();
        $form['removeCurrentMaintainersNow']->tick();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'acme/one']);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->getMaintainers()->isEmpty());
        $invitation = $em->getRepository(MaintainerInvitation::class)->findOneBy(['package' => $reloaded->getId()]);
        self::assertNotNull($invitation, 'the invitation stays open');
        self::assertFalse($invitation->completesTransfer());

        // Nobody is left to remove, so the row only reports the invitation.
        $row = $this->client->request('GET', '/admin/support/'.$request->publicId)->filter('table tbody tr')->eq(0);
        self::assertCount(1, $row->filter('.badge:contains("Invited")'));
        self::assertCount(0, $row->filter('button'));
    }

    public function testRepeatedTransferAddsNoSecondNote(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $previous = self::createUser('goneaway', 'goneaway@example.org');
        $this->store($previous);
        $one = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$previous]);
        $this->store($one);

        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/transfer-package', ['token' => $token, 'package' => 'acme/one']);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/transfer-package', ['token' => $token, 'package' => 'acme/one']);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('requester has already been invited to maintain acme/one.', $crawler->filter('.flash-container')->text());
        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(SupportRequest::class)->findOneByPublicId($request->publicId);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->messages->filter(static fn (SupportRequestMessage $message) => $message->internal));
    }

    /**
     * The queue's role can transfer any package from the package page, so this is not a privilege
     * boundary -- it stops a support action touching a package the request never mentioned.
     */
    public function testTransferRejectsAPackageTheRequestDoesNotList(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $unrelated = self::createUser('bystander', 'bystander@example.org');
        $this->store($unrelated);
        $package = self::createPackage('acme/unrelated', 'https://example.org/acme/unrelated', maintainers: [$unrelated]);
        $this->store($package);

        $this->client->loginUser($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/transfer-package', [
            'token' => $this->csrfTokenFor($request),
            'package' => 'acme/unrelated',
        ]);
        $this->assertResponseStatusCodeSame(400);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'acme/unrelated']);
        self::assertNotNull($reloaded);
        self::assertSame(['bystander'], array_map(static fn (User $u): string => $u->getUsername(), $reloaded->getMaintainers()->toArray()));
    }

    public function testTransferIsNotOfferedOnceTheRequestIsDealtWith(): void
    {
        [$admin, $request] = $this->givenTransferRequest();
        $package = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$admin]);
        $request->resolve(new \DateTimeImmutable());
        $this->store($package, $request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(0, $crawler->filter('button:contains("Invite requester")'));

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/transfer-package', [
            'token' => $this->csrfTokenFor($request),
            'package' => 'acme/one',
        ]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'acme/one']);
        self::assertNotNull($reloaded);
        self::assertSame(['pkgadmin'], array_map(static fn (User $u): string => $u->getUsername(), $reloaded->getMaintainers()->toArray()));
    }

    public function testPackageTransferShowsEveryVendorTheRequestReachesInto(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $incumbent = self::createUser('incumbent', 'incumbent@example.org');
        $this->store($admin, $requester, $incumbent);

        $asked = self::createPackage('acme/console', 'https://example.org/acme/console', maintainers: [$incumbent]);
        // Not asked for, but the same namespace, which is the context the panel exists to give.
        $sibling = self::createPackage('acme/sibling', 'https://example.org/acme/sibling', maintainers: [$incumbent]);
        $otherVendor = self::createPackage('widgets/thing', 'https://example.org/widgets/thing', maintainers: [$incumbent]);
        $elsewhere = self::createPackage('unrelated/thing', 'https://example.org/unrelated/thing', maintainers: [$incumbent]);

        $request = SupportRequest::create($requester, 'Both please.', new PackageTransferAttributes(['acme/console', 'widgets/thing']));
        $this->store($asked, $sibling, $otherVendor, $elsewhere, $request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();

        // One panel per distinct vendor in the request, and none for a vendor it never mentions.
        self::assertCount(2, $crawler->filter('[id^="vendor-packages-"]'));

        $acme = $crawler->filter('#vendor-packages-1');
        self::assertStringContainsString('acme/sibling', $acme->html());
        self::assertStringNotContainsString('unrelated/thing', $acme->html());
        // Exactly one badge: acme/console is in the request, acme/sibling is only context.
        $badged = $acme->filter('tbody tr')->reduce(static fn ($row): bool => $row->filter('.badge:contains("requested")')->count() > 0);
        self::assertCount(1, $badged);
        self::assertStringContainsString('acme/console', $badged->text());

        self::assertStringContainsString('widgets/thing', $crawler->filter('#vendor-packages-2')->html());
    }

    public function testPackageTransferAsksAboutEachVendorOnlyOnce(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $one = self::createPackage('acme/one', 'https://example.org/acme/one', maintainers: [$requester]);
        $two = self::createPackage('acme/two', 'https://example.org/acme/two', maintainers: [$requester]);
        $request = SupportRequest::create($requester, 'Both.', new PackageTransferAttributes(['acme/one', 'acme/two']));
        $this->store($one, $two, $request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[id^="vendor-packages-"]'));
    }

    public function testVendorClaimShowsWhoAlreadyPublishesUnderTheVendor(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $claimant = self::createUser('claimant', 'claimant@example.org');
        $incumbent = self::createUser('incumbent', 'incumbent@example.org');
        $this->store($admin, $claimant, $incumbent);

        $mine = self::createPackage('acme/console', 'https://example.org/acme/console', maintainers: [$incumbent]);
        // Same maintainer, different namespace: it must not leak into the acme context.
        $other = self::createPackage('other/thing', 'https://example.org/other/thing', maintainers: [$incumbent]);
        $request = SupportRequest::create($claimant, 'The acme name is mine.', new VendorClaimAttributes('acme'));
        $this->store($mine, $other, $request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();

        $panel = $crawler->filter('#vendor-packages');
        self::assertCount(1, $panel);
        self::assertStringContainsString('acme/console', $panel->html());
        self::assertStringContainsString('incumbent', $panel->html());
        self::assertStringNotContainsString('other/thing', $panel->html());
    }

    public function testVendorClaimSaysSoWhenTheNamespaceIsUnused(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $claimant = self::createUser('claimant', 'claimant@example.org');
        $this->store($admin, $claimant);

        $request = SupportRequest::create($claimant, 'Nobody uses it.', new VendorClaimAttributes('freename'));
        $this->store($request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertResponseIsSuccessful();

        self::assertStringContainsString('nothing is published under it', $crawler->filter('body')->html());
        self::assertCount(0, $crawler->filter('#vendor-packages'));
    }

    public function testAuditorSeesTheIpOfRecentSecurityEvents(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $admin->addRole('ROLE_AUDITOR');
        $this->store($admin);
        $this->givenSecurityEventFrom($request->user, '203.0.113.7');

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        self::assertResponseIsSuccessful();
        self::assertSame('203.0.113.7', trim($crawler->filter('td.audit-log-ip')->text()));
    }

    public function testModeratorWithoutAuditorRoleDoesNotSeeTheIpOfRecentSecurityEvents(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest();
        $this->givenSecurityEventFrom($request->user, '203.0.113.7');

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-test="log-type"]'));
        self::assertStringNotContainsString('203.0.113.7', (string) $this->client->getResponse()->getContent());
    }

    public function testAuditorSeesTheCountryOfTheRequestIp(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest(ip: '203.0.113.7');
        $admin->addRole('ROLE_AUDITOR');
        $this->store($admin);
        $this->givenIpinfoResponse(['country_code' => 'DE', 'country' => 'Germany', 'asn' => 'AS64500', 'as_name' => 'Example Hosting']);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        self::assertResponseIsSuccessful();
        $line = $crawler->filterXPath('//li[contains(., "Requested from")]');
        self::assertSame('Requested from 203.0.113.7 (Germany, Example Hosting)', preg_replace('{\s+}', ' ', trim($line->text())));
    }

    public function testModeratorWithoutAuditorRoleDoesNotTriggerAnIpLookup(): void
    {
        [$admin, $request] = $this->givenTwoFactorRequest(ip: '203.0.113.7');
        $ipinfo = $this->givenIpinfoResponse(['country_code' => 'DE', 'country' => 'Germany']);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/admin/support/'.$request->publicId);

        self::assertResponseIsSuccessful();
        self::assertSame(0, $ipinfo->getRequestsCount());
        self::assertStringNotContainsString('Germany', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $body
     */
    private function givenIpinfoResponse(array $body): MockHttpClient
    {
        $client = new MockHttpClient(new MockResponse((string) json_encode($body)));
        self::getContainer()->set(IpGeolocator::class, new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret'));

        return $client;
    }

    public function testDeleteAccountDeletesTheUserAndTheRequestAndNotifiesThem(): void
    {
        [$admin, $request, $requester] = $this->givenAccountDeletionRequest();
        $requesterId = $requester->getId();
        $this->store(SupportRequestMessage::internalNote($request, 'Checked their packages.', $admin));

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->client->enableProfiler();
        $this->client->submit($crawler->selectButton('Delete account')->form());
        $this->assertResponseRedirects('/admin/support/');

        $this->assertEmailCount(1);
        $mail = $this->getMailerMessage();
        self::assertNotNull($mail);
        $this->assertEmailHeaderSame($mail, 'To', 'requester@example.org');
        self::assertStringContainsString($request->publicId, $mail->getTextBody());

        $em = self::getEM();
        $em->clear();
        self::assertNull($em->getRepository(User::class)->find($requesterId));
        self::assertNull($em->getRepository(SupportRequest::class)->findOneByPublicId($request->publicId));
        self::assertSame([], $em->getRepository(SupportRequestMessage::class)->findAll());

        $audit = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::UserDeleted->value]);
        self::assertNotNull($audit);
        self::assertSame($admin->getId(), $audit->actorId);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Account requester deleted');
    }

    public function testDeleteAccountIsRefusedWhileTheUserMaintainsPackages(): void
    {
        [$admin, $request, $requester] = $this->givenAccountDeletionRequest();
        $this->store(self::createPackage('acme/kept', 'https://example.org/acme/kept', maintainers: [$requester]));

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(0, $crawler->selectButton('Delete account'));

        $this->client->enableProfiler();
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-account', ['token' => $this->csrfTokenFor($request)]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);
        $this->assertEmailCount(0);

        self::assertSame(SupportRequestStatus::Open, $this->reload($request)->status);
        self::assertNotNull(self::getEM()->getRepository(User::class)->find($requester->getId()));
    }

    public function testDeleteAccountIsRefusedOnceTheRequestIsDealtWith(): void
    {
        [$admin, $request, $requester] = $this->givenAccountDeletionRequest();
        $request->close(new \DateTimeImmutable());
        $this->store($request);

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(0, $crawler->selectButton('Delete account'));

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-account', ['token' => $this->csrfTokenFor($request)]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        self::getEM()->clear();
        self::assertNotNull(self::getEM()->getRepository(User::class)->find($requester->getId()));
    }

    public function testDeleteAccountIsRejectedForOtherRequestTypes(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, 'Please move it.', new PackageTransferAttributes(['acme/thing']));
        $this->store($request);

        $this->loginWithAdvancedAccountProtection($admin);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-account', ['token' => $this->csrfTokenFor($request)]);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::getEM()->clear();
        self::assertNotNull(self::getEM()->getRepository(User::class)->find($requester->getId()));
    }

    public function testDeleteAccountRequiresTheAdminRole(): void
    {
        [, $request, $requester] = $this->givenAccountDeletionRequest();
        $moderator = self::createUser('moderator', 'moderator@example.org', roles: ['ROLE_EDIT_PACKAGES', 'ROLE_DISABLE_2FA']);
        $this->store($moderator);

        $this->client->loginUser($moderator);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-account', ['token' => $this->plantCsrfToken()]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::getEM()->clear();
        self::assertNotNull(self::getEM()->getRepository(User::class)->find($requester->getId()));
    }

    /**
     * @return array{User, SupportRequest, User}
     */
    private function givenAccountDeletionRequest(): array
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, 'Please delete my account.', new AccountDeletionAttributes(PackageDisposition::Undecided, null));
        $this->store($request);

        return [$admin, $request, $requester];
    }

    /**
     * @return array{User, SupportRequest, User}
     */
    /**
     * @return array{User, SupportRequest, User}
     */
    private function givenUnfreezeRequest(): array
    {
        $admin = self::createUser('pkgmod', 'pkgmod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        foreach (['frosty/one', 'frosty/two'] as $name) {
            $package = self::createPackage($name, 'https://example.org/'.$name, maintainers: [$requester]);
            $package->freeze(PackageFreezeReason::Gone);
            $this->store($package);
        }

        $request = SupportRequest::create($requester, 'They are back up.', new PackageUnfreezeAttributes(['frosty/one', 'frosty/two']));
        $this->store($request);

        return [$admin, $request, $requester];
    }

    /**
     * @return array{User, SupportRequest, User}
     */
    private function givenDeletionRequest(): array
    {
        $admin = self::createUser('deleter', 'deleter@example.org', roles: ['ROLE_DELETE_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        foreach (['owner/one', 'owner/two'] as $name) {
            $this->store(self::createPackage($name, 'https://example.org/'.$name, maintainers: [$requester]));
        }

        $request = SupportRequest::create($requester, 'These duplicate another package.', new PackageDeletionAttributes(['owner/one', 'owner/two']));
        $this->store($request);

        return [$admin, $request, $requester];
    }

    public function testUnfreezeButtonLiftsTheFreeze(): void
    {
        [$admin, $request] = $this->givenUnfreezeRequest();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->client->submit($crawler->filter('form[action*="unfreeze-package"]')->first()->selectButton('Unfreeze')->form());
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em = self::getEM();
        $em->clear();
        $one = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/one']);
        self::assertNotNull($one);
        self::assertFalse($one->isFrozen());
        // The second stays frozen, so this cannot pass by the table simply losing every button.
        $two = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/two']);
        self::assertNotNull($two);
        self::assertTrue($two->isFrozen());

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertTrue($message->internal);
        self::assertSame('Unfroze frosty/one.', $message->contents);
    }

    /**
     * A package frozen as spam since the request was filed is a moderation decision, and this queue
     * must not be the way it gets quietly undone.
     */
    public function testUnfreezeRefusesAPackageSuppressedSinceTheRequest(): void
    {
        [$admin, $request] = $this->givenUnfreezeRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);

        $em = self::getEM();
        $package = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/one']);
        self::assertNotNull($package);
        $package->freeze(PackageFreezeReason::Spam);
        $em->flush();

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/unfreeze-package', [
            'token' => $token,
            'package' => 'frosty/one',
        ]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/one']);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isFrozen());
    }

    /** Unfreezing a remote_id freeze hands over the repo identity, so only to a current maintainer. */
    public function testUnfreezeRefusesAPackageTheRequesterNoLongerMaintains(): void
    {
        [$admin, $request] = $this->givenUnfreezeRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);

        $em = self::getEM();
        $package = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/one']);
        self::assertNotNull($package);
        $newOwner = self::createUser('newowner', 'newowner@example.org');
        $this->store($newOwner);
        $package->getMaintainers()->clear();
        $package->addMaintainer($newOwner);
        $em->flush();

        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);
        self::assertCount(1, $crawler->filter('form[action*="unfreeze-package"]'), 'only frosty/two keeps its button');

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/unfreeze-package', [
            'token' => $token,
            'package' => 'frosty/one',
        ]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'frosty/one']);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isFrozen());
    }

    public function testUnfreezeRejectsAPackageTheRequestDoesNotList(): void
    {
        [$admin, $request] = $this->givenUnfreezeRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $this->store(self::createPackage('other/thing', 'https://example.org/other/thing'));

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/unfreeze-package', [
            'token' => $token,
            'package' => 'other/thing',
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testUnfreezeRequiresTheDisablePackagesRole(): void
    {
        [, $request] = $this->givenUnfreezeRequest();
        $intruder = self::createUser('editor', 'editor@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($intruder);

        $this->client->loginUser($intruder);
        $this->client->request('POST', '/admin/support/'.$request->publicId.'/unfreeze-package', ['package' => 'frosty/one', 'token' => $this->plantCsrfToken()]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testDeleteButtonRemovesThePackage(): void
    {
        [$admin, $request] = $this->givenDeletionRequest();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->client->submit($crawler->filter('form[action*="delete-package"]')->first()->selectButton('Delete')->form());
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em = self::getEM();
        $em->clear();
        self::assertNull($em->getRepository(Package::class)->findOneBy(['name' => 'owner/one']));
        self::assertNotNull($em->getRepository(Package::class)->findOneBy(['name' => 'owner/two']));

        $message = $this->firstMessage($request);
        self::assertNotNull($message);
        self::assertSame('Deleted owner/one.', $message->contents);
    }

    /**
     * The picker made this true at filing time, but maintainership can change before an admin gets
     * to it, and deletion does not come back.
     */
    public function testDeleteRefusesAPackageTheRequesterNoLongerMaintains(): void
    {
        [$admin, $request] = $this->givenDeletionRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);

        $em = self::getEM();
        $package = $em->getRepository(Package::class)->findOneBy(['name' => 'owner/one']);
        self::assertNotNull($package);
        $newOwner = self::createUser('newowner', 'newowner@example.org');
        $this->store($newOwner);
        $package->getMaintainers()->clear();
        $package->addMaintainer($newOwner);
        $em->flush();

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-package', [
            'token' => $token,
            'package' => 'owner/one',
        ]);
        $this->assertResponseRedirects('/admin/support/'.$request->publicId);

        $em->clear();
        self::assertNotNull($em->getRepository(Package::class)->findOneBy(['name' => 'owner/one']));
    }

    public function testDeleteRejectsAPackageTheRequestDoesNotList(): void
    {
        [$admin, $request] = $this->givenDeletionRequest();
        $this->client->loginUser($admin);
        $token = $this->csrfTokenFor($request);
        $this->store(self::createPackage('other/thing', 'https://example.org/other/thing'));

        $this->client->request('POST', '/admin/support/'.$request->publicId.'/delete-package', [
            'token' => $token,
            'package' => 'other/thing',
        ]);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testDeleteQueueIsScopedToTheDeletePackagesRole(): void
    {
        [$admin, $deletion] = $this->givenDeletionRequest();
        $transfer = SupportRequest::create(
            self::createUser('other', 'other@example.org'),
            'Move it.',
            new PackageTransferAttributes(['acme/one']),
        );
        $this->store($transfer->user, $transfer);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString($deletion->publicId, $crawler->html());
        self::assertStringNotContainsString($transfer->publicId, $crawler->html());

        // And the one they cannot action is not readable either.
        $this->client->request('GET', '/admin/support/'.$transfer->publicId);
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * The URL change workflow deliberately has no mutation route: the admin applies it from the
     * package's own edit form, which is what re-runs the repository validation.
     */
    public function testUrlChangePanelLinksToThePrefilledEditForm(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);
        $this->store(self::createPackage('mover/thing', 'https://example.org/mover/thing', maintainers: [$requester]));

        $request = SupportRequest::create($requester, 'The org was renamed.', new PackageUrlChangeAttributes([
            new PackageUrlChange('mover/thing', 'https://example.org/moved/thing'),
        ]));
        $this->store($request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->assertResponseIsSuccessful();
        // Shown verbatim next to the link, so the admin reads the URL before following it.
        self::assertStringContainsString('https://example.org/moved/thing', $crawler->filter('table')->html());

        $link = $crawler->filter('table a[href*="/packages/"][href*="/edit"]')->first()->attr('href');
        // path() leaves : and / unencoded in a query value, which is legal, so compare after decoding
        self::assertStringContainsString('repository=https://example.org/moved/thing', urldecode((string) $link));
        self::assertStringContainsString('supportRequest='.$request->publicId, (string) $link);
    }

    public function testUrlChangePanelReadsTheHostOfAnScpUrl(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);
        $this->store(self::createPackage('mover/thing', 'https://git.example.org/mover/thing', maintainers: [$requester]));

        $request = SupportRequest::create($requester, 'Switching to ssh.', new PackageUrlChangeAttributes([
            new PackageUrlChange('mover/thing', 'git@git.example.org:mover/thing.git'),
        ]));
        $this->store($request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('different host', $crawler->filter('table')->text());
    }

    public function testUrlChangePanelShowsAppliedOnceTheRepositoryMatches(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);
        $this->store(self::createPackage('mover/thing', 'https://github.com/moved/thing', maintainers: [$requester]));

        $request = SupportRequest::create($requester, 'The org was renamed.', new PackageUrlChangeAttributes([
            new PackageUrlChange('mover/thing', 'https://github.com/moved/thing'),
        ]));
        $this->store($request);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('table .badge.bg-success'));
    }

    private function givenTransferRequest(): array
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $requester = self::createUser('requester', 'requester@example.org');
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, 'Please move them.', new PackageTransferAttributes(['acme/one', 'acme/two']));
        $this->store($request);

        return [$admin, $request, $requester];
    }

    /**
     * @return array{User, SupportRequest, User}
     */
    private function givenTwoFactorRequest(?\DateTimeImmutable $approvableAt = null, ?string $ip = null): array
    {
        $admin = self::createUser('twofaadmin', 'twofaadmin@example.org', roles: ['ROLE_DISABLE_2FA']);
        $requester = $this->twoFactorUser();
        $this->store($admin, $requester);

        $request = SupportRequest::create($requester, 'I dropped my phone in a lake.', LostTotpAttributes::fromCancelToken('token', $approvableAt), $ip);
        $this->store($request);

        return [$admin, $request, $requester];
    }

    private function givenSecurityEventFrom(User $user, string $ip): void
    {
        $record = AuditRecord::passwordChanged($user, $user);
        self::getEM()->getRepository(AuditRecord::class)->insert($record);
        // insert() takes the IP from the current request, and a test has none.
        self::getService(Connection::class)->executeStatement(
            'UPDATE audit_log SET ip = ? WHERE id = ?',
            [IpAddress::stringToBinary($ip), $record->id->toBinary()],
        );
    }

    private function twoFactorUser(): User
    {
        $user = self::createUser('requester', 'requester@example.org');
        $user->setTotpSecret('JBSWY3DPEHPK3PXP');

        return $user;
    }

    /**
     * Reads the token out of the rendered form, the way a browser does. The token storage is
     * session-backed, so it cannot be minted outside a request.
     */
    /**
     * A valid token for users the request page shows no form to, so only their role can refuse the action.
     */
    private function plantCsrfToken(): string
    {
        $session = $this->client->getSession();
        self::assertNotNull($session);
        $session->set(SessionTokenStorage::SESSION_NAMESPACE.'/admin_support', 'planted-token');
        $session->save();

        return 'planted-token';
    }

    private function csrfTokenFor(SupportRequest $request): string
    {
        $crawler = $this->client->request('GET', '/admin/support/'.$request->publicId);

        return (string) $crawler->filter('input[name="token"]')->first()->attr('value');
    }

    private function reload(SupportRequest $request): SupportRequest
    {
        $em = self::getEM();
        $em->clear();

        $reloaded = $em->getRepository(SupportRequest::class)->findOneByPublicId($request->publicId);
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function firstMessage(SupportRequest $request): ?SupportRequestMessage
    {
        $em = self::getEM();
        $em->clear();

        $reloaded = $em->getRepository(SupportRequest::class)->findOneByPublicId($request->publicId);
        self::assertNotNull($reloaded);

        return $em->getRepository(SupportRequestMessage::class)->findOneBy(
            ['request' => $reloaded],
            ['createdAt' => 'ASC'],
        );
    }
}
