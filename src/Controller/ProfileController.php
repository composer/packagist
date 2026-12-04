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

use App\Attribute\VarName;
use App\Entity\AuditRecord;
use App\Entity\Job;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\User;
use App\Form\Model\AdminUpdateEmailRequest;
use App\Form\Model\FreezeRequest;
use App\Form\Model\UnfreezeRequest;
use App\Form\Type\AdminUpdateEmailType;
use App\Form\Type\FreezeType;
use App\Form\Type\ProfileFormType;
use App\Form\Type\UnfreezeType;
use App\Model\DownloadManager;
use App\Model\FavoriteManager;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\EmailConfirmationRateLimiter;
use App\Security\EmailVerifier;
use App\Security\UserNotifier;
use App\Security\Voter\AccountActions;
use App\Security\Voter\AdminActions;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Exception\InvalidCsrfTokenException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

class ProfileController extends Controller
{
    #[Route(path: '/profile/', name: 'my_profile', methods: ['GET'])]
    public function myProfile(Request $req, FavoriteManager $favMgr, DownloadManager $dlMgr, #[CurrentUser] User $user, CsrfTokenManagerInterface $csrfTokenManager): Response
    {
        $packages = $this->getUserPackages($req, $user);
        $lastGithubSync = $this->doctrine->getRepository(Job::class)->getLastGitHubSyncJob($user->getId());

        $data = [
            'packages' => $packages,
            'meta' => $this->getPackagesMetadata($favMgr, $dlMgr, $packages),
            'user' => $user,
            'githubSync' => $lastGithubSync,
        ];

        if (!\count($packages)) {
            $data['deleteForm'] = $this->createFormBuilder([])->getForm()->createView();
        }
        $data['rotateApiCsrfToken'] = $csrfTokenManager->getToken('rotate_api');
        if (!$this->isGranted(AccountActions::ViewApiToken->value)) {
            $data['apiTokenConfirmUrl'] = $this->generateUrl('advanced_account_protection_confirm', [
                'return_to' => $this->uriSigner->sign($this->generateUrl('my_profile')),
            ]);
        }

        return $this->render(
            'user/my_profile.html.twig',
            $data
        );
    }

    #[Route(path: '/users/{name}/', name: 'user_profile', methods: ['GET'])]
    public function publicProfile(Request $req, #[VarName('name')] User $user, FavoriteManager $favMgr, DownloadManager $dlMgr, HttpClientInterface $httpClient, AdvancedAccountProtection $advancedAccountProtection, #[CurrentUser] ?User $loggedUser = null): Response
    {
        if ($req->attributes->getString('name') !== $user->getUsername()) {
            return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
        }

        $packages = $this->getUserPackages($req, $user);

        $data = [
            'packages' => $packages,
            'meta' => $this->getPackagesMetadata($favMgr, $dlMgr, $packages),
            'user' => $user,
        ];

        if ($this->isGranted('ROLE_DISABLE_USERS')) {
            $data['freezeForm'] = $this->createForm(FreezeType::class, new FreezeRequest(), [
                'package_reasons' => PackageFreezeReason::casesForRole($this->isGranted('ROLE_DISABLE_PACKAGES')),
            ])->createView();
            $data['unfreezeForm'] = $this->createForm(UnfreezeType::class, new UnfreezeRequest())->createView();
        }
        if (!\count($packages) && ($this->isGranted('ROLE_ADMIN') || $loggedUser?->getId() === $user->getId())) {
            $data['deleteForm'] = $this->createFormBuilder([])->getForm()->createView();
        }
        if ($advancedAccountProtection->isGrantedOrConfirmable(AdminActions::ChangeUserEmail, $user)) {
            $data['adminEmailForm'] = $this->createAdminEmailForm($user)->createView();
        }
        if ($this->isGranted('ROLE_ADMIN') && $user->getGithubId()) {
            $githubUsername = null;
            try {
                $response = $httpClient->request('GET', 'https://api.github.com/user/'.$user->getGithubId());
                if ($response->getStatusCode() === 200) {
                    $githubUsername = $response->toArray()['login'] ?? null;
                }
            } catch (\Throwable) {
            }
            $data['githubUsername'] = $githubUsername;
        }

        return $this->render(
            'user/public_profile.html.twig',
            $data
        );
    }

    #[Route(path: '/users/{name}/packages/', name: 'user_packages', methods: ['GET'])]
    #[Route(path: '/users/{name}/packages.json', name: 'user_packages_json', methods: ['GET'], defaults: ['_format' => 'json'])]
    public function packagesAction(Request $req, #[VarName('name')] User $user, FavoriteManager $favMgr, DownloadManager $dlMgr): Response
    {
        $packages = $this->getUserPackages($req, $user);

        if ($req->getRequestFormat() === 'json') {
            $packages->setMaxPerPage(50);
            $result = ['packages' => []];
            /** @var Package $pkg */
            foreach ($packages as $pkg) {
                $result['packages'][] = [
                    'name' => $pkg->getName(),
                    'description' => $pkg->getDescription(),
                    'repository' => $pkg->getRepository(),
                ];
            }

            if ($packages->hasNextPage()) {
                $result['next'] = $this->generateUrl('user_packages_json', ['name' => $user->getUsername(), 'page' => $packages->getCurrentPage() + 1], UrlGeneratorInterface::ABSOLUTE_URL);
            }

            return $this->json($result);
        }

        return $this->render(
            'user/packages.html.twig',
            [
                'packages' => $packages,
                'meta' => $this->getPackagesMetadata($favMgr, $dlMgr, $packages),
                'user' => $user,
            ]
        );
    }

    #[IsGranted(AdminActions::ChangeUserEmail->value, 'user')]
    #[Route(path: '/users/{name}/email', name: 'admin_change_user_email', methods: ['POST'])]
    public function adminChangeEmailAction(Request $req, #[VarName('name')] User $user, UserNotifier $userNotifier, LoggerInterface $logger, #[CurrentUser] User $admin): Response
    {
        $redirect = $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);

        $form = $this->createAdminEmailForm($user)->handleRequest($req);
        if (!$form->isSubmitted() || !$form->isValid()) {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('error', $error->getMessage());
            }

            return $redirect;
        }

        $newEmail = $form->getData()->email;
        $oldEmail = $user->getEmail();

        if ($newEmail === $oldEmail) {
            $this->addFlash('warning', 'Email address unchanged.');

            return $redirect;
        }

        $existingUser = $this->getEM()->getRepository(User::class)->findOneBy(['emailCanonical' => strtolower($newEmail)]);
        if ($existingUser && $existingUser->getId() !== $user->getId()) {
            $this->addFlash('error', 'Email address is already in use by another account.');

            return $redirect;
        }

        try {
            $user->setEmail($newEmail);
            $user->resetPasswordRequest();
            $this->getEM()->persist(AuditRecord::emailChanged($user, $admin, $oldEmail));
            $this->getEM()->persist($user);
            $this->getEM()->flush();
        } catch (\Exception $e) {
            $logger->error('Failed to update user email', [
                'user_id' => $user->getId(),
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'error' => $e->getMessage(),
            ]);
            $this->addFlash('error', 'Failed to update email address. Please try again.');

            return $redirect;
        }

        $reason = 'Your email has been changed by an administrator from '.$oldEmail.' to '.$newEmail;
        $userNotifier->notifyChange($oldEmail, $reason);
        $userNotifier->notifyChange($newEmail, $reason);
        $this->addFlash('success', 'Email address updated successfully.');

        return $redirect;
    }

    /**
     * @return FormInterface<AdminUpdateEmailRequest>
     */
    private function createAdminEmailForm(User $user): FormInterface
    {
        return $this->createForm(AdminUpdateEmailType::class, new AdminUpdateEmailRequest($user->getEmail()), [
            'action' => $this->generateUrl('admin_change_user_email', ['name' => $user->getUsername()]),
        ]);
    }

    #[IsGranted(AccountActions::EditProfile->value)]
    #[Route(path: '/profile/edit', name: 'edit_profile')]
    public function editAction(Request $request, UserNotifier $userNotifier, EmailVerifier $emailVerifier, EmailConfirmationRateLimiter $rateLimiter, string $mailFromEmail, string $mailFromName): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('This user does not have access to this section.');
        }

        $oldEmail = $user->getEmail();
        $oldUsername = $user->getUsername();
        // Without this, an invalid form with a new address shows "Not confirmed", although the saved
        // address is still confirmed. handleRequest() changes $user before it validates the form.
        $savedEmailVerified = $user->isEmailVerified();
        $form = $this->createForm(ProfileFormType::class, $user);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $diffs = array_filter([
                $oldEmail !== $user->getEmail() ? 'email ('.$oldEmail.' => '.$user->getEmail().')' : null,
                $oldUsername !== $user->getUsername() ? 'username ('.$oldUsername.' => '.$user->getUsername().')' : null,
            ]);

            if (!empty($diffs)) {
                $reason = \sprintf('Your %s has been changed', implode(' and ', $diffs));

                if ($oldEmail !== $user->getEmail()) {
                    $userNotifier->notifyChange($oldEmail, $reason);
                    $user->resetPasswordRequest();
                    $this->getEM()->persist(AuditRecord::emailChanged($user, $user, $oldEmail));
                }

                if ($oldUsername !== $user->getUsername()) {
                    $this->getEM()->persist(AuditRecord::usernameChanged($user, $user, $oldUsername));
                }

                $userNotifier->notifyChange($user->getEmail(), $reason);
            }

            $this->getEM()->persist($user);
            $this->getEM()->flush();

            // A new address is saved as not confirmed (see User::setEmailCanonical()).
            if ($oldEmail !== $user->getEmail() && !$user->isEmailVerified()) {
                if ($this->sendEmailConfirmation($emailVerifier, $rateLimiter, $user, $mailFromEmail, $mailFromName)) {
                    $this->addFlash('warning', 'We sent a confirmation link to '.$user->getEmail().'. Please confirm your new address.');
                } else {
                    $this->addFlash('warning', 'Your new address is not confirmed. '.$this->waitMessage());
                }
            }

            return $this->redirectToRoute('my_profile');
        }

        return $this->render('user/edit.html.twig', [
            'form' => $form,
            'savedEmailVerified' => $savedEmailVerified,
        ]);
    }

    #[Route(path: '/profile/email/send-confirmation', name: 'profile_send_email_confirmation', methods: ['POST'])]
    public function sendEmailConfirmationAction(Request $request, #[CurrentUser] User $user, EmailVerifier $emailVerifier, EmailConfirmationRateLimiter $rateLimiter, string $mailFromEmail, string $mailFromName): Response
    {
        if (!$this->isCsrfTokenValid('send_email_confirmation', $request->request->getString('token'))) {
            $this->addFlash('error', 'Invalid form submission, please try again.');

            return $this->redirectToRoute('edit_profile');
        }

        if ($user->isEmailVerified()) {
            $this->addFlash('success', 'Your email address is already confirmed.');

            return $this->redirectToRoute('edit_profile');
        }

        if ($this->sendEmailConfirmation($emailVerifier, $rateLimiter, $user, $mailFromEmail, $mailFromName)) {
            $this->addFlash('success', 'We sent a confirmation link to '.$user->getEmail().'.');
        } else {
            $this->addFlash('warning', $this->waitMessage());
        }

        return $this->redirectToRoute('edit_profile');
    }

    /**
     * Opened from the link in the confirmation email. The link is signed with the user id and the email
     * address. So the link stops working when the address changes, and only the account that it was sent
     * to can use it.
     */
    #[Route(path: '/profile/email/confirm', name: 'profile_confirm_email', methods: ['GET'])]
    public function confirmEmailAction(Request $request, #[CurrentUser] User $user, EmailVerifier $emailVerifier): Response
    {
        try {
            $emailVerifier->handleEmailConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $e) {
            $this->addFlash('error', $e->getReason());

            return $this->redirectToRoute('edit_profile');
        }

        $this->addFlash('success', 'Your email address '.$user->getEmail().' is confirmed.');

        return $this->redirectToRoute('edit_profile');
    }

    /**
     * Returns false if the link was not sent, because the user got a link less than
     * EmailConfirmationRateLimiter::WAIT_MINUTES ago.
     */
    private function sendEmailConfirmation(EmailVerifier $emailVerifier, EmailConfirmationRateLimiter $rateLimiter, User $user, string $mailFromEmail, string $mailFromName): bool
    {
        if (!$rateLimiter->acquire($user)) {
            return false;
        }

        $emailVerifier->sendEmailConfirmation(
            'profile_confirm_email',
            $user,
            new TemplatedEmail()
                ->from(new Address($mailFromEmail, $mailFromName))
                ->to($user->getEmail())
                ->subject('Please confirm your email')
                ->htmlTemplate('registration/confirmation_email.html.twig')
                ->textTemplate('registration/confirmation_email.txt.twig'),
        );

        return true;
    }

    private function waitMessage(): string
    {
        return \sprintf('A confirmation link was sent less than %d minutes ago. Please wait before you request another link.', EmailConfirmationRateLimiter::WAIT_MINUTES);
    }

    #[IsGranted(AccountActions::RotateApiToken->value)]
    #[IsCsrfTokenValid('rotate_api', tokenKey: 'token')]
    #[Route(path: '/profile/token/rotate', name: 'rotate_token', methods: ['POST'])]
    public function tokenRotateAction(#[CurrentUser] User $user, UserNotifier $userNotifier, ?InvalidCsrfTokenException $invalidCsrfToken = null): Response
    {
        if ($invalidCsrfToken !== null) {
            $this->addFlash('error', 'Invalid csrf token, try again.');

            return $this->redirectToRoute('my_profile');
        }

        $user->initializeApiToken();
        $user->initializeSafeApiToken();
        $userNotifier->notifyChange($user->getEmail(), 'Your API tokens have been rotated');
        $this->addFlash('success', 'Your API tokens have been rotated');

        $this->getEM()->persist($user);
        $this->getEM()->flush();

        return $this->redirectToRoute('my_profile');
    }

    /**
     * @return Pagerfanta<Package>
     */
    protected function getUserPackages(Request $req, User $user): Pagerfanta
    {
        $packages = $this->getEM()
            ->getRepository(Package::class)
            ->getFilteredQueryBuilder(['maintainer' => $user->getId()], true, includeFrozen: $this->isGranted('ROLE_DISABLE_PACKAGES'));

        $paginator = new Pagerfanta(new QueryAdapter($packages, true));
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage(15);
        $paginator->setCurrentPage(max(1, $req->query->getInt('page', 1)));

        return $paginator;
    }
}
