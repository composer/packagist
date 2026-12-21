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

namespace App\Controller;

use App\Entity\Package;
use App\Entity\PackageRepository;
use App\Entity\SupportRequest;
use App\Entity\SupportRequestMessage;
use App\Entity\SupportRequestRepository;
use App\Entity\User;
use App\Form\Model\AccountDeletionSupportRequest;
use App\Form\Model\LostTotpSupportRequest;
use App\Form\Model\PackageDeletionSupportRequest;
use App\Form\Model\PackageTransferSupportRequest;
use App\Form\Model\PackageUnfreezeSupportRequest;
use App\Form\Model\PackageUrlChangeSupportRequest;
use App\Form\Model\VendorClaimSupportRequest;
use App\Form\Type\AccountDeletionSupportType;
use App\Form\Type\LostTotpSupportType;
use App\Form\Type\PackageDeletionSupportType;
use App\Form\Type\PackageTransferSupportType;
use App\Form\Type\PackageUnfreezeSupportType;
use App\Form\Type\PackageUrlChangeSupportType;
use App\Form\Type\VendorClaimSupportType;
use App\Security\Voter\AccountActions;
use App\Support\Attributes\AccountDeletionAttributes;
use App\Support\Attributes\LostTotpAttributes;
use App\Support\Attributes\PackageDeletionAttributes;
use App\Support\Attributes\PackageTransferAttributes;
use App\Support\Attributes\PackageUnfreezeAttributes;
use App\Support\Attributes\PackageUrlChange;
use App\Support\Attributes\PackageUrlChangeAttributes;
use App\Support\Attributes\SupportRequestAttributes;
use App\Support\Attributes\VendorClaimAttributes;
use App\Support\PackageDisposition;
use App\Support\SupportNotifier;
use App\Support\SupportRequestRateLimiter;
use App\Support\SupportRequestStatus;
use App\Support\SupportRequestType;
use App\Support\SupportRiskAssessor;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Public contact page and the guided request workflows behind it.
 *
 * The account a request is about always comes from the session token, never from a route parameter
 * or a form field, so it is structurally impossible to file a request against somebody else's
 * account.
 */
class SupportController extends Controller
{
    public function __construct(
        private readonly SupportRequestRepository $supportRequests,
        private readonly SupportNotifier $notifier,
        private readonly SupportRequestRateLimiter $rateLimiter,
    ) {
    }

    #[Route(path: '/contact', name: 'support_contact', methods: ['GET'])]
    public function contact(): Response
    {
        return $this->render('support/contact.html.twig');
    }

    /**
     * The access_control rule for /2fa/lost and the legacy /totp/lost requires
     * IS_AUTHENTICATED_2FA_IN_PROGRESS, which only a TwoFactorToken can satisfy, so the route is
     * unreachable both logged out and fully logged in. access_control has no catch-all deny, so
     * the dedicated rule gives this a second layer beyond the check below.
     */
    // Keep the previous recovery URL working for existing links
    #[Route(path: '/totp/lost', name: 'support_lost_totp_legacy', methods: ['GET', 'POST'])]
    #[Route(path: '/2fa/lost', name: 'support_lost_second_factor', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_2FA_IN_PROGRESS')]
    public function lostSecondFactor(Request $req, TokenStorageInterface $tokenStorage, SupportRiskAssessor $riskAssessor): Response
    {
        $user = $this->userFromTwoFactorToken($tokenStorage);

        // UserChecker rejects frozen accounts at authentication, which happens before the 2FA step,
        // so this state is not reachable through login today. Checked anyway: the whole flow hands
        // out account access, and a frozen account must never gain a recovery path.
        if ($user->isFrozen() || !$user->hasSecondFactorAuthenticationEnabled()) {
            throw $this->createAccessDeniedException('This account cannot request a two-factor reset.');
        }

        $existing = $this->supportRequests->findOpen($user, SupportRequestType::LostTotp);
        if ($existing !== null) {
            return $this->renderLostSecondFactor(null, $existing);
        }

        $data = new LostTotpSupportRequest();
        $form = $this->createForm(LostTotpSupportType::class, $data)->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($this->rateLimiter->isLimited($user, SupportRequestType::LostTotp, $req->getClientIp())) {
                $this->addFlash('error', 'You have submitted this request too many times recently. Please email contact@packagist.org instead.');

                return $this->renderLostSecondFactor($form, null);
            }

            $cancelToken = bin2hex(random_bytes(32));
            $request = SupportRequest::create(
                $user,
                $data->description,
                LostTotpAttributes::fromCancelToken($cancelToken, $riskAssessor->coolingOffUntil($user, new \DateTimeImmutable())),
                $req->getClientIp(),
            );

            $em = $this->getEM();
            $em->persist($request);

            try {
                $em->flush();
            } catch (UniqueConstraintViolationException) {
                // Lost the race against a double submit. The violation itself proves an open request
                // exists, and the failed flush has closed the EM, so report it without reading back.
                return $this->renderLostSecondFactor(null, null, duplicate: true);
            }

            $this->rateLimiter->recordSubmission($user, SupportRequestType::LostTotp, $req->getClientIp());
            $this->notifier->notifyTotpResetRequested($request, $cancelToken);
            $this->notifier->notifyAdmins($request);

            return $this->renderLostSecondFactor(null, $request);
        }

        return $this->renderLostSecondFactor($form, null);
    }

    /**
     * The "this wasn't me" link from the alert mail. Public because the recipient cannot log in
     * (that is the whole problem); the token in the link is the authentication. It deliberately
     * keeps working after the request is actioned, so an owner who reads the email late can still
     * raise the alarm rather than getting a dead link.
     */
    #[Route(path: '/contact/cancel-totp-request/{publicId}', name: 'support_cancel_totp_request', methods: ['GET', 'POST'])]
    // Keep cancellation links in emails sent before the TOTP route rename working.
    // TODO: Revisit removing this route in January 2027 once those links are no longer needed.
    #[Route(path: '/contact/cancel-2fa-request/{publicId}', name: 'support_cancel_2fa_request_legacy', methods: ['GET', 'POST'])]
    #[IsGranted('PUBLIC_ACCESS')]
    public function cancelTotpResetRequest(Request $req, string $publicId): Response
    {
        // The token travels in the query on the GET and in the body on the POST, so read both.
        $token = $req->isMethod('POST') ? $req->request->getString('token') : $req->query->getString('token');

        $request = $this->supportRequests->findOneByPublicId($publicId);
        // instanceof rather than a type comparison: it both rejects other request types and narrows
        // the payload, so a wrong link is a 404 instead of an exception out of the token check.
        $attributes = $request?->attributes;
        if ($request === null || !$attributes instanceof LostTotpAttributes || !$attributes->matchesCancelToken($token)) {
            throw new NotFoundHttpException('Unknown or expired cancellation link');
        }

        // Acting on GET would let a mail scanner (SafeLinks, Proofpoint and friends) veto a genuine
        // request and sign the owner out by prefetching the link, so GET only offers the button.
        if (!$req->isMethod('POST')) {
            return $this->render('support/cancel_confirm.html.twig', [
                'supportRequest' => $request,
                'token' => $token,
                'disputed' => $request->status === SupportRequestStatus::Resolved,
            ]);
        }

        $em = $this->getEM();
        $now = new \DateTimeImmutable();

        // Claimed with a conditional UPDATE rather than a read-then-write: if an admin grants the
        // reset in the same moment, losing that race would overwrite the grant and tell the owner
        // they are safe while their authenticator app has been removed. Not refreshed afterwards -- that cascades
        // and would discard the session invalidation below.
        $lostClaim = !$this->supportRequests->transitionOpenRequest($request, SupportRequestStatus::Closed, $now);

        if (!$lostClaim) {
            // Mirror what the UPDATE did, so the entity and the page agree.
            $request->close($now);
            // Recorded as a message rather than just a status, so the queue can tell an owner veto
            // apart from an admin closing the task.
            $em->persist(SupportRequestMessage::internalNote(
                $request,
                'Cancelled by the account owner through the link in the alert email.',
                null,
            ));
        }

        // Losing the claim only means the row was no longer open, which the owner's own second
        // submit does too, as does an admin closing without action. Only a resolved request means
        // the reset actually went through, so only that is somebody disputing it.
        $disputed = $lostClaim && $this->supportRequests->isResolved($request);

        // The link never expires, so without this every repeat click would mail the admins again.
        $escalate = $disputed && !$this->supportRequests->hasDisputeNote($request);
        if ($escalate) {
            $em->persist(SupportRequestMessage::internalNote(
                $request,
                SupportRequestMessage::DISPUTE_NOTE_PREFIX.' The account owner used the cancellation '
                    .'link AFTER this request was actioned, so they say the reset was not requested by '
                    .'them. Sessions have been invalidated. Treat the account as compromised.',
                null,
            ));
        }

        // The owner is telling us somebody else knows their password. True whether or not we already
        // acted, so drop every session and remember-me cookie either way.
        $request->user->invalidateAllSessions();
        $em->flush();

        if ($escalate) {
            $this->notifier->notifyAdminsOfDisputedRequest($request);
        }

        return $this->render('support/cancelled.html.twig', [
            'supportRequest' => $request,
            'disputed' => $disputed,
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/package-transfer', name: 'support_package_transfer', methods: ['GET', 'POST'])]
    public function packageTransfer(Request $req, #[CurrentUser] User $user): Response
    {
        $data = new PackageTransferSupportRequest();
        $form = $this->handleRequestForm($req, $this->createForm(PackageTransferSupportType::class, $data));

        if ($form->isSubmitted() && $form->isValid()) {
            $create = static fn (): SupportRequest => SupportRequest::create($user, $data->description, new PackageTransferAttributes($data->packageNameList()));

            if (null !== $response = $this->storeRequest($req, $user, SupportRequestType::PackageTransfer, $create)) {
                return $response;
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Request a package transfer',
            'intro' => 'Ask us to move one or more packages to your account, for example when the current maintainer is unreachable.',
            'submitLabel' => 'Send request',
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/vendor-claim', name: 'support_vendor_claim', methods: ['GET', 'POST'])]
    public function vendorClaim(Request $req, #[CurrentUser] User $user, PackageRepository $packageRepo): Response
    {
        $data = new VendorClaimSupportRequest();
        $data->vendorName = $req->query->getString('vendor');

        $form = $this->handleRequestForm($req, $this->createForm(VendorClaimSupportType::class, $data));

        if ($form->isSubmitted() && $form->isValid()) {
            // Saves the most common pointless ticket: people who could already publish here.
            if (!$packageRepo->isVendorTaken($data->vendorName, $user)) {
                // False covers both "nobody holds it" and "you already maintain a package under it";
                // either way there is nothing for us to hand over.
                $form->get('vendorName')->addError(new FormError(
                    'Nothing is blocking you from publishing under this vendor name, so there is nothing to claim. '
                    .'Submit a package under it and it is yours.'
                ));
            } else {
                $create = static fn (): SupportRequest => SupportRequest::create($user, $data->description, new VendorClaimAttributes($data->vendorName));

                if (null !== $response = $this->storeRequest($req, $user, SupportRequestType::VendorClaim, $create)) {
                    return $response;
                }
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Claim a vendor name',
            'intro' => 'Ask for a vendor namespace that already has packages under it but should belong to you.',
            'submitLabel' => 'Send request',
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/delete-account', name: 'support_delete_account', methods: ['GET', 'POST'])]
    public function deleteAccount(Request $req, #[CurrentUser] User $user): Response
    {
        // Accounts without packages can already delete themselves; no need for a ticket.
        if ($user->getPackages()->count() === 0) {
            $this->addFlash('info', 'You can delete your account yourself from this page.');

            return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
        }

        $data = new AccountDeletionSupportRequest();
        $form = $this->handleRequestForm($req, $this->createForm(AccountDeletionSupportType::class, $data));

        if ($form->isSubmitted() && $form->isValid()) {
            $create = static fn (): SupportRequest => SupportRequest::create(
                $user,
                $data->description,
                new AccountDeletionAttributes($data->packageDisposition ?? PackageDisposition::Undecided, $data->transferTo),
            );

            if (null !== $response = $this->storeRequest($req, $user, SupportRequestType::AccountDeletion, $create)) {
                return $response;
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Request account deletion',
            'intro' => 'Your account still maintains packages, so we need to agree what happens to them before it can be deleted.',
            'submitLabel' => 'Send request',
            'packages' => $user->getPackages(),
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/unfreeze-package', name: 'support_unfreeze_package', methods: ['GET', 'POST'])]
    public function unfreezePackage(Request $req, #[CurrentUser] User $user, PackageRepository $packageRepo): Response
    {
        $frozen = [];
        foreach ($packageRepo->findAppealableFrozenPackagesByMaintainer((int) $user->getId()) as $package) {
            $frozen[$package->getName()] = $package->getFreezeReason();
        }

        if ($frozen === []) {
            $this->addFlash('info', 'None of your packages are frozen in a way you can appeal, so there is nothing to request here.');

            return $this->redirectToRoute('support_contact');
        }

        $data = new PackageUnfreezeSupportRequest();
        // Intersected rather than trusted, so the deep link from the package page can only ever
        // preselect something the checkbox list already offers.
        $data->packageNames = array_values(array_intersect([$req->query->getString('package')], array_keys($frozen)));

        $form = $this->handleRequestForm($req, $this->createForm(PackageUnfreezeSupportType::class, $data, ['frozen_packages' => $frozen]));

        if ($form->isSubmitted() && $form->isValid()) {
            // Before the insert: once the unique index trips, the entity manager is closed.
            $existing = $this->supportRequests->findOpen($user, SupportRequestType::PackageUnfreeze);
            if ($existing !== null) {
                $attributes = $existing->attributesOf(PackageUnfreezeAttributes::class);
                $response = $this->appendPackages($req, $user, $existing, $attributes->packageNames, $attributes->withPackages($data->packageNames), $data->description);
            } else {
                $create = static fn (): SupportRequest => SupportRequest::create($user, $data->description, new PackageUnfreezeAttributes($data->packageNames));
                $response = $this->storeRequest($req, $user, SupportRequestType::PackageUnfreeze, $create);
            }

            if ($response !== null) {
                return $response;
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Ask us to unfreeze a package',
            'intro' => 'Frozen packages are not crawled, so new versions stop showing up. Tick the ones you want us to look at.',
            'submitLabel' => 'Send request',
            'pickerId' => 'unfreeze-package-picker',
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/package-url-change', name: 'support_package_url_change', methods: ['GET', 'POST'])]
    public function packageUrlChange(Request $req, #[CurrentUser] User $user): Response
    {
        $packages = $this->ownPackageNames($user);
        if ($packages === []) {
            $this->addFlash('info', 'You do not maintain any packages, so there is no URL for us to change.');

            return $this->redirectToRoute('support_contact');
        }

        $data = new PackageUrlChangeSupportRequest();
        $data->packageName = $req->query->getString('package');
        $data->repository = $req->query->getString('repository');

        $form = $this->handleRequestForm($req, $this->createForm(PackageUrlChangeSupportType::class, $data, ['packages' => $packages]));

        if ($form->isSubmitted() && $form->isValid()) {
            // Stored as the admin's save will write it, so the request can tell when it has been applied.
            $url = Package::normalizeRepositoryUrl(trim($data->repository));
            $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $data->packageName]);
            if ($package !== null && $package->getRepository() === $url) {
                $form->get('repository')->addError(new FormError('That is already the repository URL we have on file for this package.'));
            } else {
                $change = new PackageUrlChange($data->packageName, $url);

                // Before the insert: once the unique index trips, the entity manager is closed.
                $existing = $this->supportRequests->findOpen($user, SupportRequestType::PackageUrlChange);
                if ($existing !== null) {
                    $response = $this->appendUrlChange($req, $user, $existing, $change, $data->description);
                } else {
                    $create = static fn (): SupportRequest => SupportRequest::create($user, $data->description, new PackageUrlChangeAttributes([$change]));
                    $response = $this->storeRequest($req, $user, SupportRequestType::PackageUrlChange, $create);
                }

                if ($response !== null) {
                    return $response;
                }
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Request a repository URL change',
            'intro' => 'Editing the URL of a popular package is disabled, because it is how a package gets hijacked. Tell us where it moved and we will make the change.',
            'submitLabel' => 'Send request',
        ]);
    }

    #[IsGranted(AccountActions::SubmitSupportRequest->value)]
    #[Route(path: '/contact/delete-packages', name: 'support_delete_packages', methods: ['GET', 'POST'])]
    public function deletePackages(Request $req, #[CurrentUser] User $user): Response
    {
        $packages = $this->ownPackageNames($user);
        if ($packages === []) {
            $this->addFlash('info', 'You do not maintain any packages, so there is nothing to delete.');

            return $this->redirectToRoute('support_contact');
        }

        $data = new PackageDeletionSupportRequest();
        $data->packageNames = array_values(array_intersect([$req->query->getString('package')], $packages));
        $form = $this->handleRequestForm($req, $this->createForm(PackageDeletionSupportType::class, $data, ['packages' => $packages]));

        if ($form->isSubmitted() && $form->isValid()) {
            $existing = $this->supportRequests->findOpen($user, SupportRequestType::PackageDeletion);
            $response = null;
            if ($existing !== null) {
                $attributes = $existing->attributesOf(PackageDeletionAttributes::class);
                $merged = $attributes->withPackages($data->packageNames);
                if (\count($merged->packageNames) > PackageDeletionSupportRequest::MAX_PACKAGES) {
                    $form->get('packageNames')->addError(new FormError('Your open request ('.$existing->publicId.') already lists '.\count($attributes->packageNames).' packages, and one request can hold at most '.PackageDeletionSupportRequest::MAX_PACKAGES.'. To remove your whole account and everything under it, request account deletion instead.'));
                } else {
                    $response = $this->appendPackages($req, $user, $existing, $attributes->packageNames, $merged, $data->description);
                }
            } else {
                $create = static fn (): SupportRequest => SupportRequest::create($user, $data->description, new PackageDeletionAttributes($data->packageNames));
                $response = $this->storeRequest($req, $user, SupportRequestType::PackageDeletion, $create);
            }

            if ($response !== null) {
                return $response;
            }
        }

        return $this->renderRequestForm($form, [
            'heading' => 'Request package deletion',
            'intro' => 'Packages you can still delete yourself have a Delete button on their own page. Use this for the ones that are too widely used for that, or to clear several at once.',
            'submitLabel' => 'Send request',
            'pickerId' => 'delete-packages-picker',
        ]);
    }

    /**
     * Adds a package to the open URL change request, or corrects its URL, since only one request per
     * type may be open. Returns null when the form should be re-rendered with an error flash.
     */
    private function appendUrlChange(Request $req, User $user, SupportRequest $request, PackageUrlChange $change, string $description): ?Response
    {
        $attributes = $request->attributesOf(PackageUrlChangeAttributes::class);
        $previous = $attributes->changeFor($change->packageName);

        if ($previous?->repository === $change->repository) {
            $this->addFlash('info', $change->packageName.' is already part of your open request ('.$request->publicId.'). We will get back to you by email.');

            return $this->redirectToRoute('support_contact');
        }

        return $this->appendToOpenRequest(
            $req,
            $user,
            $request,
            $attributes->withChange($change),
            ($previous !== null
                ? 'The requester changed the URL for '.$change->packageName.' from '.$previous->repository.' to '.$change->repository
                : 'The requester added '.$change->packageName.' to this request, asking for '.$change->repository).":\n\n".$description,
            $change->packageName.($previous !== null ? ' was updated on' : ' was added to').' your open request ('.$request->publicId.'). We will get back to you by email.',
        );
    }

    /**
     * Adds packages to the open unfreeze or deletion request, since only one request per type may
     * be open. Returns null when the form should be re-rendered with an error flash.
     *
     * @param list<string> $before
     */
    private function appendPackages(Request $req, User $user, SupportRequest $request, array $before, PackageUnfreezeAttributes|PackageDeletionAttributes $merged, string $description): ?Response
    {
        $added = array_values(array_diff($merged->packageNames, $before));
        if ($added === []) {
            $this->addFlash('info', 'Those packages are already part of your open request ('.$request->publicId.'). We will get back to you by email.');

            return $this->redirectToRoute('support_contact');
        }

        return $this->appendToOpenRequest(
            $req,
            $user,
            $request,
            $merged,
            'The requester added '.implode(', ', $added).' to this request:'."\n\n".$description,
            implode(', ', $added).(\count($added) === 1 ? ' was' : ' were').' added to your open request ('.$request->publicId.'). We will get back to you by email.',
        );
    }

    private function appendToOpenRequest(Request $req, User $user, SupportRequest $request, SupportRequestAttributes $attributes, string $note, string $success): ?Response
    {
        if ($this->rateLimiter->isLimited($user, $request->type, $req->getClientIp())) {
            $this->addFlash('error', 'You have submitted this request too many times recently. Please email contact@packagist.org instead.');

            return null;
        }

        if (!$this->supportRequests->replaceAttributesIfOpen($request, $attributes, new \DateTimeImmutable())) {
            $this->addFlash('error', 'Your request '.$request->publicId.' was closed while you were adding to it. Please send the form again to open a new request.');

            return null;
        }

        $em = $this->getEM();
        $em->persist(SupportRequestMessage::internalNote($request, $note, null));
        $em->flush();

        $this->rateLimiter->recordSubmission($user, $request->type, $req->getClientIp());
        $this->notifier->notifyAdmins($request, updated: true);

        $this->addFlash('success', $success);

        return $this->redirectToRoute('support_contact');
    }

    /**
     * A protected account confirms with its key before it gets a request form, but not again to submit
     * it, so an expired confirmation does not throw away what was typed. A valid CSRF token shows the
     * form came from a confirmed page; anything else, an empty POST included, must confirm.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     *
     * @return FormInterface<T>
     */
    private function handleRequestForm(Request $req, FormInterface $form): FormInterface
    {
        $config = $form->getConfig();
        $token = $req->isMethod('POST') ? ($req->request->all($form->getName())[$config->getOption('csrf_field_name')] ?? null) : null;
        if (!\is_string($token) || !$this->isCsrfTokenValid($config->getOption('csrf_token_id'), $token)) {
            $this->denyAccessUnlessGranted(AccountActions::ContactSupport->value);
        }

        return $form->handleRequest($req);
    }

    /**
     * @return list<string>
     */
    private function ownPackageNames(User $user): array
    {
        $names = [];
        foreach ($user->getPackages() as $package) {
            $names[] = $package->getName();
        }
        sort($names);

        return $names;
    }

    /**
     * Shared tail of the three logged-in workflows: dedupe, rate limit, persist, notify.
     *
     * Returns a redirect when the request was stored or already exists, or null when the caller
     * should re-render its form with an error flash.
     *
     * @param callable(): SupportRequest $create
     */
    private function storeRequest(Request $req, User $user, SupportRequestType $type, callable $create): ?Response
    {
        $existing = $this->supportRequests->findOpen($user, $type);
        if ($existing !== null) {
            $this->addFlash('info', 'You already have an open request of this kind ('.$existing->publicId.'). We will get back to you by email.');

            return $this->redirectToRoute('support_contact');
        }

        if ($this->rateLimiter->isLimited($user, $type, $req->getClientIp())) {
            $this->addFlash('error', 'You have submitted this request too many times recently. Please email contact@packagist.org instead.');

            return null;
        }

        $request = $create();
        $em = $this->getEM();
        $em->persist($request);

        try {
            $em->flush();
        } catch (UniqueConstraintViolationException) {
            // As above: the violation is the answer, and the EM is closed, so do not read back.
            $this->addFlash('info', 'You already have an open request of this kind. We will get back to you by email.');

            return $this->redirectToRoute('support_contact');
        }

        $this->rateLimiter->recordSubmission($user, $type, $req->getClientIp());
        $this->notifier->notifyAdmins($request);

        $this->addFlash('success', 'Request '.$request->publicId.' received. We will get back to you by email.');

        return $this->redirectToRoute('support_contact');
    }

    /**
     * @param FormInterface<LostTotpSupportRequest>|null $form
     */
    private function renderLostSecondFactor(?FormInterface $form, ?SupportRequest $existing, bool $duplicate = false): Response
    {
        return $this->render('support/lost_second_factor.html.twig', [
            'form' => $form?->createView(),
            'existingRequest' => $existing,
            // Set when we know a request exists but cannot name it, after a lost insert race.
            'duplicate' => $duplicate || $existing !== null,
        ], new Response(
            status: $form !== null && $form->isSubmitted() && !$form->isValid() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        ));
    }

    /**
     * @template T of object
     *
     * @param FormInterface<T>     $form
     * @param array<string, mixed> $context
     */
    private function renderRequestForm(FormInterface $form, array $context): Response
    {
        return $this->render('support/request.html.twig', ['form' => $form->createView(), ...$context], new Response(
            status: $form->isSubmitted() && !$form->isValid() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        ));
    }

    private function userFromTwoFactorToken(TokenStorageInterface $tokenStorage): User
    {
        // Deliberately not #[CurrentUser] or $this->getUser(): both resolve through the token and
        // would also hand back a User for a fully authenticated session. The token TYPE is what
        // proves the password was just verified and the second factor was not.
        $token = $tokenStorage->getToken();
        if (!$token instanceof TwoFactorTokenInterface) {
            throw $this->createAccessDeniedException('Not in a two-factor authentication process.');
        }

        $tokenUser = $token->getUser();
        if (!$tokenUser instanceof User) {
            throw $this->createAccessDeniedException('Not in a two-factor authentication process.');
        }

        // Identity comes from the token, but its User was deserialized from the session and can be
        // stale -- an account frozen since login still looks fine on it. Reload so the freeze and
        // TOTP enrollment checks see current state.
        $user = $this->getEM()->getRepository(User::class)->find($tokenUser->getId());
        if ($user === null) {
            throw $this->createAccessDeniedException('Not in a two-factor authentication process.');
        }

        return $user;
    }
}
