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

namespace App\Controller\Admin;

use App\Controller\Controller;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SupportRequest;
use App\Entity\SupportRequestMessage;
use App\Entity\SupportRequestRepository;
use App\Entity\User;
use App\Log\Display\AuditLogDisplayFactory;
use App\Model\DownloadManager;
use App\Model\FavoriteManager;
use App\Model\MaintainerChangeException;
use App\Model\PackageManager;
use App\Security\SecondFactorManager;
use App\Security\Voter\AdminActions;
use App\Security\Voter\PackageActions;
use App\Service\IpGeolocator;
use App\Support\Attributes\LostTotpAttributes;
use App\Support\Attributes\PackageDeletionAttributes;
use App\Support\Attributes\PackageTransferAttributes;
use App\Support\Attributes\PackageUnfreezeAttributes;
use App\Support\Attributes\PackageUrlChange;
use App\Support\Attributes\PackageUrlChangeAttributes;
use App\Support\Attributes\VendorClaimAttributes;
use App\Support\SecondFactorResetOutcome;
use App\Support\SecondFactorResetResult;
use App\Support\SupportNotifier;
use App\Support\SupportQueueAccess;
use App\Support\SupportRequestStatus;
use App\Support\SupportRequestType;
use App\Support\SupportRiskAssessor;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The support task queue.
 *
 * Access is per request type rather than per controller, so a fine-grained moderator sees only the
 * kinds of request they can actually act on. {@see SupportQueueAccess} is the single place that
 * decides, and the admin menu asks it the same question.
 */
class SupportController extends Controller
{
    private const string CSRF_TOKEN_ID = 'admin_support';

    /**
     * Enough of a vendor namespace to judge a claim against. A vendor with more packages than this is
     * already answer enough -- it is plainly in use -- and the maintainer list below is computed over
     * all of them regardless of this cap.
     */
    private const int VENDOR_PACKAGE_LIMIT = 50;

    public function __construct(
        private readonly SupportRequestRepository $supportRequests,
        private readonly SupportQueueAccess $access,
        private readonly SupportNotifier $notifier,
    ) {
    }

    #[Route(path: '/admin/support/', name: 'admin_support_requests', methods: ['GET'])]
    public function index(Request $req): Response
    {
        $visibleTypes = $this->visibleTypes();

        // No status in the query means the default view (open only); an explicitly empty one means
        // "any status", which is how the filter dropdown clears itself.
        $statusFilter = $req->query->has('status') ? $req->query->getString('status') : SupportRequestStatus::Open->value;
        $status = $statusFilter === '' ? null : (SupportRequestStatus::tryFrom($statusFilter) ?? throw new BadRequestHttpException('Unknown status'));

        // Deliberately not `q`/`type`: js/search.js reads those two off the query string on every
        // page and would either redirect this one to /search/ or overlay the package search on it.
        $type = $this->enumFromQuery($req, 'requestType', SupportRequestType::class);
        if ($type !== null && !$this->access->canSee($type)) {
            throw $this->createAccessDeniedException();
        }

        $search = trim($req->query->getString('search'));

        $qb = $this->supportRequests->createQueueQueryBuilder($visibleTypes, $status, $type, $search);

        /** @var Pagerfanta<SupportRequest> $paginator */
        $paginator = new Pagerfanta(new QueryAdapter($qb, false, false));
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage(50);
        $paginator->setCurrentPage(max(1, $req->query->getInt('page', 1)));

        $rows = array_values(iterator_to_array($paginator));
        $now = new \DateTimeImmutable();

        return $this->render('admin/support/index.html.twig', [
            'paginator' => $paginator,
            'noteCounts' => $this->supportRequests->countMessagesFor($rows),
            // Resolved here rather than in Twig, whose date() hands back a DateTime, so the queue
            // and the detail page agree on what is still held.
            'heldIds' => array_values(array_map(
                static fn (SupportRequest $r): string => $r->publicId,
                array_filter($rows, static function (SupportRequest $r) use ($now): bool {
                    $attributes = $r->attributes;

                    return $r->isOpen() && $attributes instanceof LostTotpAttributes && !$attributes->isApprovable($now);
                }),
            )),
            'visibleTypes' => $visibleTypes,
            'statuses' => SupportRequestStatus::cases(),
            'filters' => [
                'status' => $statusFilter,
                'requestType' => $type?->value,
                'search' => $search,
            ],
        ]);
    }

    #[Route(path: '/admin/support/{publicId}', name: 'admin_support_request', methods: ['GET'])]
    public function show(SupportRiskAssessor $riskAssessor, AuditLogDisplayFactory $displayFactory, FavoriteManager $favMgr, DownloadManager $dlMgr, IpGeolocator $geolocator, string $publicId): Response
    {
        $request = $this->findRequest($publicId);

        $context = [
            'supportRequest' => $request,
            'csrfTokenId' => self::CSRF_TOKEN_ID,
            'suggestedReply' => $this->hasReply($request) ? null : $request->type->suggestedReply($request),
        ];

        if ($request->type === SupportRequestType::PackageTransfer) {
            $names = $request->attributesOf(PackageTransferAttributes::class)->packageNames;
            $context['resolvedPackages'] = $this->resolvePackages($names, $request->user, $favMgr, $dlMgr);
            $context['vendors'] = $this->resolveRequestVendors($names, $favMgr, $dlMgr);
        }

        if ($request->type === SupportRequestType::PackageUnfreeze) {
            $context['resolvedPackages'] = $this->resolvePackages(
                $request->attributesOf(PackageUnfreezeAttributes::class)->packageNames,
                $request->user,
                $favMgr,
                $dlMgr,
            );
        }

        if ($request->type === SupportRequestType::PackageDeletion) {
            $context['resolvedPackages'] = $this->resolvePackages(
                $request->attributesOf(PackageDeletionAttributes::class)->packageNames,
                $request->user,
                $favMgr,
                $dlMgr,
            );
        }

        if ($request->type === SupportRequestType::PackageUrlChange) {
            $attributes = $request->attributesOf(PackageUrlChangeAttributes::class);
            $resolved = $this->resolvePackages($attributes->names(), $request->user, $favMgr, $dlMgr);
            $rows = [];
            foreach ($attributes->changes as $i => $change) {
                $row = $resolved[$i];
                $package = $row['package'];
                $rows[] = [...$row,
                    'requestedUrl' => $change->repository,
                    'currentUrl' => $package?->getRepository(),
                    // Shown side by side so a move to another host reads as the unusual thing it is.
                    'requestedHost' => PackageUrlChange::hostOf($change->repository),
                    'currentHost' => $package !== null ? PackageUrlChange::hostOf($package->getRepository()) : null,
                    'remoteId' => $package?->getRemoteId(),
                    'applied' => $package !== null && $package->getRepository() === $change->repository,
                ];
            }
            $context['urlChanges'] = $rows;
        }

        if ($request->type === SupportRequestType::LostTotp) {
            $profile = $riskAssessor->assess($request->user);
            $context['risk'] = $profile;
            $context['riskAuditDisplays'] = $displayFactory->build($profile->recentSecurityEvents);
            $context['previousRequests'] = $this->supportRequests->findPreviousTwoFactorRequests($request);
            if ($this->isGranted('ROLE_AUDITOR')) {
                $context['ipLocation'] = $geolocator->locate($request->ip);
            }
            // Resolved here rather than in Twig, whose date() hands back a DateTime.
            $context['coolingOffElapsed'] = $request->attributesOf(LostTotpAttributes::class)->isApprovable(new \DateTimeImmutable());
        }

        if ($request->type === SupportRequestType::VendorClaim) {
            $context['vendor'] = $this->resolveVendor($request->attributesOf(VendorClaimAttributes::class)->vendorName, $favMgr, $dlMgr);
        }

        if ($request->type === SupportRequestType::AccountDeletion) {
            $context['requesterPackages'] = $this->resolveOwnPackages($request->user, $favMgr, $dlMgr);
        }

        return $this->render('admin/support/show.html.twig', $context);
    }

    #[IsGranted(AdminActions::WriteSupportMessages->value)]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/note', name: 'admin_support_request_note', methods: ['POST'])]
    public function addNote(Request $req, string $publicId, #[CurrentUser] User $actor): RedirectResponse
    {
        $request = $this->findRequest($publicId);

        $contents = trim($req->request->getString('contents'));
        if ($contents === '') {
            $this->addFlash('warning', 'The note was empty, nothing was saved.');

            return $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);
        }

        $note = SupportRequestMessage::internalNote($request, $contents, $actor);
        $request->touch(new \DateTimeImmutable());

        $em = $this->getEM();
        $em->persist($note);
        $em->flush();

        $this->addFlash('success', 'Note added.');

        return $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);
    }

    #[IsGranted(AdminActions::WriteSupportMessages->value)]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/reply', name: 'admin_support_request_reply', methods: ['POST'])]
    public function reply(Request $req, string $publicId, #[CurrentUser] User $actor): RedirectResponse
    {
        $request = $this->findRequest($publicId);

        $contents = trim($req->request->getString('contents'));
        if ($contents === '') {
            $this->addFlash('warning', 'The reply was empty, nothing was sent.');

            return $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);
        }

        $reply = SupportRequestMessage::reply($request, $contents, $actor);
        $request->touch(new \DateTimeImmutable());

        $em = $this->getEM();
        $em->persist($reply);
        $em->flush();

        $this->notifier->notifyUserOfReply($request, $reply);

        $this->addFlash('success', 'Reply sent to '.$request->user->getEmail().'.');

        return $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);
    }

    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/status', name: 'admin_support_request_status', methods: ['POST'])]
    public function changeStatus(Request $req, string $publicId, #[CurrentUser] User $actor): RedirectResponse
    {
        $request = $this->findRequest($publicId);

        $status = SupportRequestStatus::tryFrom($req->request->getString('status'));
        if ($status === null) {
            throw new BadRequestHttpException('Unknown status');
        }

        $now = new \DateTimeImmutable();
        match ($status) {
            SupportRequestStatus::Open => $request->reopen($now),
            SupportRequestStatus::Resolved => $request->resolve($now),
            SupportRequestStatus::Closed => $request->close($now),
        };

        $em = $this->getEM();
        // Recorded on the thread so the status carries an actor, the way notes and replies do.
        $em->persist(SupportRequestMessage::internalNote($request, 'Marked as '.$status->label().'.', $actor));
        $em->flush();
        $this->addFlash('success', 'Request marked as '.$status->label().'.');

        return $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);
    }

    /**
     * Hands one of the requested packages to the requester, making them its sole maintainer, which is
     * what a transfer request asks for. The package page's own form stays the route for anything more
     * nuanced, such as keeping an existing maintainer on.
     */
    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/transfer-package', name: 'admin_support_request_transfer_package', methods: ['POST'])]
    public function transferPackage(Request $req, string $publicId, #[CurrentUser] User $actor, PackageManager $packageManager): RedirectResponse
    {
        $request = $this->findRequest($publicId);
        $redirect = $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);

        if ($request->type !== SupportRequestType::PackageTransfer) {
            throw new BadRequestHttpException('Not a package transfer request');
        }

        if (!$request->isOpen()) {
            $this->addFlash('warning', 'This request has already been dealt with.');

            return $redirect;
        }

        // Restricted to the names the requester actually listed. The role behind this queue can
        // transfer any package from the package page anyway, so this is not the security boundary --
        // it keeps a support action inside the request it is filed against, and off the audit trail
        // of packages nobody asked about.
        $name = $req->request->getString('package');
        if (!\in_array($name, $request->attributesOf(PackageTransferAttributes::class)->packageNames, true)) {
            throw new BadRequestHttpException('Package is not part of this request');
        }

        $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
        if ($package === null) {
            $this->addFlash('error', $name.' no longer exists.');

            return $redirect;
        }

        // The same gate the package page's transfer form uses, asked of this admin and this package.
        $this->denyAccessUnlessGranted(PackageActions::TransferPackage->value, $package);

        // Current maintainers can cancel the invitation until it is accepted. With
        // removeCurrentMaintainersNow, the admin removes them first.
        $removeCurrentMaintainersNow = $req->request->getBoolean('removeCurrentMaintainersNow');
        $openInvitation = $this->getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $request->user);
        $transferAlreadyPending = $openInvitation !== null && $openInvitation->isAcceptable() && $openInvitation->completesTransfer();
        try {
            $result = $packageManager->transferPackageByInvitation($actor, $package, [$request->user], $removeCurrentMaintainersNow);
        } catch (MaintainerChangeException $e) {
            $this->addFlash('error', $e->getMessage().'.');

            return $redirect;
        }

        $transferStarted = $result['removalPending'] && !$transferAlreadyPending;
        $nothingChanged = !$result['invited'] && !$result['removed'] && !$result['cancelled'] && !$transferStarted;
        if ($nothingChanged) {
            $this->addFlash('warning', $package->isMaintainer($request->user)
                ? $request->user->getUsername().' already maintains '.$name.' alone.'
                : $request->user->getUsername().' has already been invited to maintain '.$name.'.');

            return $redirect;
        }

        $username = $request->user->getUsername();
        $note = match (true) {
            $package->isMaintainer($request->user) => "Transferred {$name} to {$username}.",
            $result['removalPending'] !== [] => "Invited {$username} to take over {$name}. The current maintainers are removed when {$username} accepts.",
            $result['removed'] !== [] => "Removed the maintainers of {$name} and invited {$username} to maintain it.",
            default => "Invited {$username} to maintain {$name}.",
        };

        $em = $this->getEM();
        // On the thread rather than only in audit_log, so the next admin to open the task can see
        // which of the requested packages have already been handed over.
        $em->persist(SupportRequestMessage::internalNote($request, $note, $actor));
        $request->touch(new \DateTimeImmutable());
        $em->flush();
        foreach ($result['invitations'] as $invitation) {
            $packageManager->sendMaintainerInvitationEmail($invitation);
        }

        $this->addFlash('success', $note);

        return $redirect;
    }

    /** Role-gated like the package page's unfreeze route, as there is no PackageActions case for it. */
    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    #[IsGranted('ROLE_DISABLE_PACKAGES')]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/unfreeze-package', name: 'admin_support_request_unfreeze_package', methods: ['POST'])]
    public function unfreezePackage(Request $req, string $publicId, #[CurrentUser] User $actor, PackageManager $packageManager): RedirectResponse
    {
        $request = $this->findRequest($publicId);
        $redirect = $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);

        if ($request->type !== SupportRequestType::PackageUnfreeze) {
            throw new BadRequestHttpException('Not a package unfreeze request');
        }

        if (!$request->isOpen()) {
            $this->addFlash('warning', 'This request has already been dealt with.');

            return $redirect;
        }

        $name = $req->request->getString('package');
        if (!\in_array($name, $request->attributesOf(PackageUnfreezeAttributes::class)->packageNames, true)) {
            throw new BadRequestHttpException('Package is not part of this request');
        }

        $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
        if ($package === null) {
            $this->addFlash('error', $name.' no longer exists.');

            return $redirect;
        }

        if (!$package->isFrozen()) {
            $this->addFlash('warning', $name.' is not frozen any more.');

            return $redirect;
        }

        // Approving a remote_id appeal hands over the repo identity, so only to a current maintainer.
        if (!$package->isMaintainer($request->user)) {
            $this->addFlash('error', $request->user->getUsername().' does not maintain '.$name.' any more, so this request is no longer theirs to make.');

            return $redirect;
        }

        // Re-read rather than trusted from filing time: a package frozen as spam or malware since
        // the request was filed is a moderation decision this queue must not quietly undo.
        if ($package->getFreezeReason()?->suppressesPackage()) {
            $this->addFlash('error', $name.' has since been frozen as '.$package->getFreezeReason()->value.'. Unfreeze it from the package page if that is really what you want.');

            return $redirect;
        }

        $packageManager->unfreeze($package, 'support request '.$request->publicId);

        $em = $this->getEM();
        $em->persist(SupportRequestMessage::internalNote($request, 'Unfroze '.$name.'.', $actor));
        $request->touch(new \DateTimeImmutable());
        $em->flush();

        $this->addFlash('success', $name.' was unfrozen.');

        return $redirect;
    }

    /** Irreversible, so everything is re-checked here rather than trusted from filing time. */
    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/delete-package', name: 'admin_support_request_delete_package', methods: ['POST'])]
    public function deletePackage(Request $req, string $publicId, #[CurrentUser] User $actor, PackageManager $packageManager): RedirectResponse
    {
        $request = $this->findRequest($publicId);
        $redirect = $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);

        if ($request->type !== SupportRequestType::PackageDeletion) {
            throw new BadRequestHttpException('Not a package deletion request');
        }

        if (!$request->isOpen()) {
            $this->addFlash('warning', 'This request has already been dealt with.');

            return $redirect;
        }

        $name = $req->request->getString('package');
        if (!\in_array($name, $request->attributesOf(PackageDeletionAttributes::class)->packageNames, true)) {
            throw new BadRequestHttpException('Package is not part of this request');
        }

        $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
        if ($package === null) {
            $this->addFlash('error', $name.' no longer exists.');

            return $redirect;
        }

        // The picker made this true when the request was filed, but maintainership can change in
        // between and this path does not come back.
        if (!$package->isMaintainer($request->user)) {
            $this->addFlash('error', $request->user->getUsername().' does not maintain '.$name.' any more, so this request is no longer theirs to make.');

            return $redirect;
        }

        // The same gate the package page's delete form uses, asked of this admin and this package.
        $this->denyAccessUnlessGranted(PackageActions::Delete->value, $package);

        // Built before the call: deletePackage() removes the entity and flushes.
        $note = SupportRequestMessage::internalNote($request, 'Deleted '.$name.'.', $actor);
        $packageManager->deletePackage($package, null, 'Support request '.$request->publicId);

        $em = $this->getEM();
        $em->persist($note);
        $request->touch(new \DateTimeImmutable());
        $em->flush();

        $this->addFlash('success', $name.' was deleted.');

        return $redirect;
    }

    /**
     * Disables all second factors, tells the requester it was granted, and closes the task in
     * one POST.
     */
    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    // Seeing the queue is not enough; this is the capability that actually hands out access.
    // Declared before the token check so a missing role reports as denied rather than as a bad token.
    #[IsGranted('ROLE_DISABLE_2FA')]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    // Keep existing admin forms usable across deployment
    #[Route(path: '/admin/support/{publicId}/grant-totp-reset', name: 'admin_support_request_grant_totp_reset_legacy', methods: ['POST'])]
    #[Route(path: '/admin/support/{publicId}/grant-second-factor-reset', name: 'admin_support_request_grant_second_factor_reset', methods: ['POST'])]
    public function grantSecondFactorReset(Request $req, string $publicId, #[CurrentUser] User $actor, SecondFactorManager $secondFactors): RedirectResponse
    {
        $request = $this->findRequest($publicId);
        $redirect = $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);

        if ($request->type !== SupportRequestType::LostTotp) {
            throw new BadRequestHttpException('Not a two-factor reset request');
        }

        if (!$request->isOpen()) {
            $this->addFlash('warning', 'This request has already been dealt with.');

            return $redirect;
        }

        $now = new \DateTimeImmutable();
        $attributes = $request->attributesOf(LostTotpAttributes::class);
        if (!$attributes->isApprovable($now)) {
            $this->addFlash('warning', 'This request is held until '.$attributes->approvableAt?->format('Y-m-d H:i').' UTC so the account owner has time to object.');

            return $redirect;
        }

        try {
            $result = $this->approveSecondFactorReset($request, $actor, $secondFactors);
        } catch (BadCredentialsException|ServiceUnavailableHttpException) {
            $this->addFlash('warning', 'Account security settings are being updated or have changed. Review the request and try again.');

            return $redirect;
        }

        $this->reportSecondFactorReset($request, $result, $secondFactors);

        return $redirect;
    }

    private function reportSecondFactorReset(SupportRequest $request, SecondFactorResetResult $result, SecondFactorManager $secondFactors): void
    {
        if ($result->outcome === SecondFactorResetOutcome::Reset) {
            $secondFactors->notifySupportReset($request->user);
            $this->notifier->notifyUserOfReply($request, $result->reply());
        }

        [$type, $message] = match ($result->outcome) {
            SecondFactorResetOutcome::Reset => ['success', 'Two-factor authentication disabled and request '.$request->publicId.' resolved.'],
            SecondFactorResetOutcome::AlreadyHandled => ['warning', 'This request has already been dealt with.'],
            SecondFactorResetOutcome::NoFactors => ['info', 'Two-factor authentication was already off on this account, so the request has been resolved.'],
            SecondFactorResetOutcome::Frozen => ['error', 'This account is frozen, so its two-factor authentication cannot be reset.'],
        };

        $this->addFlash($type, $message);
    }

    private function approveSecondFactorReset(SupportRequest $request, User $actor, SecondFactorManager $secondFactors): SecondFactorResetResult
    {
        return $secondFactors->withAccountLock($request->user, function () use ($request, $actor, $secondFactors): SecondFactorResetResult {
            if ($request->user->getId() === $actor->getId() && $request->user->hasVerifiedHardwareKey()) {
                throw $this->createAccessDeniedException('Another support administrator must review your hardware key reset.');
            }

            // Check the refreshed account before claiming the request or changing any factors
            if ($request->user->isFrozen()) {
                return new SecondFactorResetResult(SecondFactorResetOutcome::Frozen);
            }

            return $this->getEM()->wrapInTransaction(function () use ($request, $actor, $secondFactors): SecondFactorResetResult {
                $now = new \DateTimeImmutable();

                // The conditional update protects the owner's veto and rolls back with factor removal
                if (!$this->supportRequests->transitionOpenRequest($request, SupportRequestStatus::Resolved, $now)) {
                    return new SecondFactorResetResult(SecondFactorResetOutcome::AlreadyHandled);
                }

                $request->resolve($now);

                if (!$request->user->hasSecondFactorAuthenticationEnabled()) {
                    return new SecondFactorResetResult(SecondFactorResetOutcome::NoFactors);
                }

                $secondFactors->stageSecondFactorReset($request->user, $actor, 'Reset by support, request '.$request->publicId);
                $reply = SupportRequestMessage::reply($request, SupportRequestType::secondFactorResetGrantedReply($request), $actor);
                $this->getEM()->persist($reply);

                return new SecondFactorResetResult(SecondFactorResetOutcome::Reset, $reply);
            });
        });
    }

    /**
     * Deletes the requester's account, which also removes this request (support_request.userId
     * cascades), then confirms it to the user by mail.
     */
    #[IsGranted(AdminActions::HandleSupportRequests->value)]
    // The same role the profile page's delete button requires for someone else's account
    #[IsGranted('ROLE_ADMIN')]
    #[IsCsrfTokenValid(self::CSRF_TOKEN_ID, tokenKey: 'token')]
    #[Route(path: '/admin/support/{publicId}/delete-account', name: 'admin_support_request_delete_account', methods: ['POST'])]
    public function deleteAccount(Request $req, string $publicId): RedirectResponse
    {
        $request = $this->findRequest($publicId);
        $redirect = $this->redirectToRoute('admin_support_request', ['publicId' => $publicId]);

        if ($request->type !== SupportRequestType::AccountDeletion) {
            throw new BadRequestHttpException('Not an account deletion request');
        }

        if (!$request->isOpen()) {
            $this->addFlash('warning', 'This request has already been dealt with.');

            return $redirect;
        }

        $user = $request->user;
        if (\count($user->getPackages()) > 0) {
            $this->addFlash('error', $user->getUsername().' still maintains packages, deal with those before deleting the account.');

            return $redirect;
        }

        $em = $this->getEM();
        $em->remove($user);
        $em->flush();

        // Only once the deletion is committed, so a failed delete never tells the user it happened.
        $this->notifier->notifyUserOfAccountDeletion($request);

        $this->addFlash('success', 'Account '.$user->getUsername().' deleted, confirmation sent to '.$user->getEmail().', and request '.$request->publicId.' removed.');

        return $this->redirectToRoute('admin_support_requests');
    }

    /**
     * @return list<SupportRequestType>
     */
    private function visibleTypes(): array
    {
        $types = $this->access->visibleTypes();
        if ($types === []) {
            throw $this->createAccessDeniedException();
        }

        return $types;
    }

    /**
     * Denies anyone who can action no type at all, before we go looking for the request. Per-type
     * access is then checked against the one we found.
     */
    private function assertHasQueueAccess(): void
    {
        $this->visibleTypes();
    }

    private function findRequest(string $publicId): SupportRequest
    {
        $this->assertHasQueueAccess();

        $request = $this->supportRequests->findOneByPublicId($publicId);
        if ($request === null) {
            throw new NotFoundHttpException('Support request not found');
        }

        if (!$this->access->canSee($request->type)) {
            throw $this->createAccessDeniedException();
        }

        return $request;
    }

    private function hasReply(SupportRequest $request): bool
    {
        foreach ($request->messages as $message) {
            if (!$message->internal) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves requested names against current package state for the admin to judge.
     *
     * @param list<string> $names
     *
     * @return list<array{name: string, package: Package|null, downloads: int, maintainedByRequester: bool, requesterInvited: bool, freezeReason: PackageFreezeReason|null}>
     */
    private function resolvePackages(array $names, User $requester, FavoriteManager $favMgr, DownloadManager $dlMgr): array
    {
        if ($names === []) {
            return [];
        }

        /** @var list<Package> $found */
        $found = $this->getEM()->getRepository(Package::class)->createQueryBuilder('p')
            ->addSelect('m')
            ->leftJoin('p.maintainers', 'm')
            ->where('p.name IN (:names)')
            ->setParameter('names', $names)
            ->getQuery()
            ->getResult();

        $byName = [];
        foreach ($found as $package) {
            $byName[$package->getName()] = $package;
        }

        $metadata = $this->getPackagesMetadata($favMgr, $dlMgr, $found);

        $invitedPackageIds = array_map(
            static fn (MaintainerInvitation $invitation) => $invitation->package->getId(),
            $this->getEM()->getRepository(MaintainerInvitation::class)->findActiveByUser($requester),
        );

        $resolved = [];
        foreach ($names as $name) {
            $package = $byName[$name] ?? null;
            $resolved[] = [
                'name' => $name,
                'package' => $package,
                'downloads' => $package !== null ? ($metadata['downloads'][$package->getId()] ?? 0) : 0,
                'maintainedByRequester' => $package !== null && $package->isMaintainer($requester),
                'requesterInvited' => $package !== null && \in_array($package->getId(), $invitedPackageIds, true),
                'freezeReason' => $package?->getFreezeReason(),
            ];
        }

        return $resolved;
    }

    /**
     * Every namespace the requested packages sit in, so a transfer can be judged against the rest of
     * the vendor rather than against the listed names alone. Keyed by vendor, deduplicated, and
     * derived from the names as typed: a package that does not exist yet still tells us which
     * namespace the requester is reaching into.
     *
     * @param list<string> $names
     *
     * @return array<string, array{packages: list<array{package: Package, downloads: int}>, total: int, maintainers: list<User>}>
     */
    private function resolveRequestVendors(array $names, FavoriteManager $favMgr, DownloadManager $dlMgr): array
    {
        $vendors = [];
        foreach ($names as $name) {
            $slash = strpos($name, '/');
            if ($slash === false || $slash === 0) {
                continue;
            }

            $vendor = substr($name, 0, $slash);
            $vendors[$vendor] ??= $this->resolveVendor($vendor, $favMgr, $dlMgr);
        }

        ksort($vendors);

        return $vendors;
    }

    /**
     * What the claimed vendor namespace holds today, so the admin can tell an unused name from one
     * somebody else is actively publishing under without leaving the page.
     *
     * @return array{packages: list<array{package: Package, downloads: int}>, total: int, maintainers: list<User>}
     */
    private function resolveVendor(string $vendor, FavoriteManager $favMgr, DownloadManager $dlMgr): array
    {
        $repo = $this->getEM()->getRepository(Package::class);

        $total = (int) $repo->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.vendor = :vendor')
            ->setParameter('vendor', $vendor)
            ->getQuery()
            ->getSingleScalarResult();

        // Names first, then the entities: a fetch-join to maintainers under setMaxResults would apply
        // the LIMIT to joined rows rather than to packages, handing back partial collections.
        /** @var list<array{name: string}> $nameRows */
        $nameRows = $repo->createQueryBuilder('p')
            ->select('p.name')
            ->where('p.vendor = :vendor')
            ->setParameter('vendor', $vendor)
            ->orderBy('p.name', \SortDirection::Ascending)
            ->setMaxResults(self::VENDOR_PACKAGE_LIMIT)
            ->getQuery()
            ->getResult();
        $names = array_column($nameRows, 'name');

        $packages = [];
        if ($names !== []) {
            /** @var list<Package> $packages */
            $packages = $repo->createQueryBuilder('p')
                ->addSelect('m')
                ->leftJoin('p.maintainers', 'm')
                ->where('p.name IN (:names)')
                ->setParameter('names', $names)
                ->orderBy('p.name', \SortDirection::Ascending)
                ->getQuery()
                ->getResult();
        }

        $metadata = $this->getPackagesMetadata($favMgr, $dlMgr, $packages);

        $rows = [];
        foreach ($packages as $package) {
            $rows[] = ['package' => $package, 'downloads' => $metadata['downloads'][$package->getId()] ?? 0];
        }

        // Over the whole vendor, not just the page above: "who holds this namespace" is the question
        // the claim turns on, and a truncated answer to it would be worse than none.
        /** @var list<User> $maintainers */
        $maintainers = $this->getEM()->createQuery(
            'SELECT DISTINCT m FROM App\Entity\User m JOIN m.packages p WHERE p.vendor = :vendor ORDER BY m.usernameCanonical ASC'
        )->setParameter('vendor', $vendor)->getResult();

        return ['packages' => $rows, 'total' => $total, 'maintainers' => $maintainers];
    }

    /**
     * @return list<array{package: Package, downloads: int, maintainers: int}>
     */
    private function resolveOwnPackages(User $user, FavoriteManager $favMgr, DownloadManager $dlMgr): array
    {
        $packages = $user->getPackages()->toArray();
        $metadata = $this->getPackagesMetadata($favMgr, $dlMgr, $packages);

        $resolved = [];
        foreach ($packages as $package) {
            $resolved[] = [
                'package' => $package,
                'downloads' => $metadata['downloads'][$package->getId()] ?? 0,
                'maintainers' => $package->getMaintainers()->count(),
            ];
        }

        return $resolved;
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T|null
     */
    private function enumFromQuery(Request $req, string $key, string $enum): ?\BackedEnum
    {
        $value = $req->query->getString($key);
        if ($value === '') {
            return null;
        }

        return $enum::tryFrom($value) ?? throw new BadRequestHttpException('Unknown '.$key);
    }
}
