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
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\TemporaryTotpUser;
use App\Entity\User;
use App\Form\Model\EnableTotpRequest;
use App\Form\Model\FreezeRequest;
use App\Form\Model\UnfreezeRequest;
use App\Form\Type\EnableTotpAuthType;
use App\Form\Type\FreezeType;
use App\Form\Type\UnfreezeType;
use App\Model\FavoriteManager;
use App\Model\RedisAdapter;
use App\Security\SecondFactorManager;
use App\Security\SecondFactorProofStore;
use App\Security\TotpAuthManager;
use App\Security\Voter\AccountActions;
use App\Security\Voter\AdminActions;
use App\Security\Voter\SecondFactorVoter;
use App\Service\Scheduler;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\SvgWriter;
use Pagerfanta\Pagerfanta;
use Predis\Client as RedisClient;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Webmozart\Assert\Assert;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class UserController extends Controller
{
    public function __construct(private Scheduler $scheduler)
    {
    }

    #[IsGranted(AccountActions::SyncGitHub->value)]
    #[Route(path: '/trigger-github-sync/', name: 'user_github_sync')]
    public function triggerGitHubSyncAction(#[CurrentUser] User $user): RedirectResponse
    {
        if (!$user->getGithubToken()) {
            $this->addFlash('error', 'You must connect your user account to github to sync packages.');

            return $this->redirectToRoute('my_profile');
        }

        if (!$user->getGithubScope()) {
            $this->addFlash('error', 'Please log out and log in with GitHub again to make sure the correct GitHub permissions are granted.');

            return $this->redirectToRoute('my_profile');
        }

        $this->scheduler->scheduleUserScopeMigration($user->getId(), '', $user->getGithubScope());

        sleep(5);

        $this->addFlash('success', 'User sync scheduled. It might take a few seconds to run through, make sure you refresh then to check if any packages still need sync.');

        return $this->redirectToRoute('my_profile');
    }

    #[IsGranted(AdminActions::FreezeUser->value)]
    #[Route(path: '/users/{name}/freeze', name: 'freeze_user', methods: ['POST'])]
    public function freezeUserAction(Request $req, #[VarName('name')] User $user, #[CurrentUser] User $adminUser): RedirectResponse
    {
        if ($user->getId() === $adminUser->getId()) {
            $this->addFlash('error', 'You cannot freeze your own account.');

            return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
        }

        // Package controls only appear when the moderator may act on packages; the role-limited
        // choices are what the form validates a submission against.
        $packageReasons = PackageFreezeReason::casesForRole($this->isGranted('ROLE_DISABLE_PACKAGES'));
        $freezeRequest = new FreezeRequest();
        $form = $this->createForm(FreezeType::class, $freezeRequest, [
            'package_reasons' => $packageReasons,
        ]);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            // Guaranteed non-null by FreezeRequest::$reason's NotNull constraint; narrows the type.
            $reason = $freezeRequest->reason ?? throw new \LogicException('Freeze reason must be set once the form validates');

            $user->freeze($reason);

            $em = $this->getEM();
            $em->persist(AuditRecord::userFrozen($user, $adminUser, $reason, $freezeRequest->reasonText, $freezeRequest->internalReason));
            $em->persist($user);
            $em->flush();

            if ($freezeRequest->freezePackages && $freezeRequest->packageFreezeReason !== null && $packageReasons !== []) {
                $this->freezeUserPackages($user, $adminUser, $freezeRequest->packageFreezeReason);
            }

            $this->addFlash('success', $user->getUsername().' has been frozen.');
        }

        return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
    }

    #[IsGranted(AdminActions::FreezeUser->value)]
    #[Route(path: '/users/{name}/unfreeze', name: 'unfreeze_user', methods: ['POST'])]
    public function unfreezeUserAction(Request $req, #[VarName('name')] User $user, #[CurrentUser] User $adminUser): RedirectResponse
    {
        $unfreezeRequest = new UnfreezeRequest();
        $form = $this->createForm(UnfreezeType::class, $unfreezeRequest);
        $form->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$user->isFrozen()) {
                $this->addFlash('warning', 'This account is not frozen.');

                return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
            }

            $user->unfreeze();

            $em = $this->getEM();
            $em->persist(AuditRecord::userUnfrozen($user, $adminUser, $unfreezeRequest->reasonText, $unfreezeRequest->internalReason));
            $em->persist($user);
            $em->flush();

            $this->addFlash('success', $user->getUsername().' has been unfrozen.');
        }

        return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
    }

    #[IsGranted(AdminActions::ManageBetaAccess->value)]
    #[Route(path: '/users/{name}/beta-access', name: 'admin_user_beta_access', methods: ['POST'])]
    public function betaAccessAction(Request $req, #[VarName('name')] User $user, Security $security): RedirectResponse
    {
        $redirect = $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);

        if (!$this->isCsrfTokenValid('beta_access', $req->request->getString('_token'))) {
            $this->addFlash('error', 'Invalid CSRF token, please try again.');

            return $redirect;
        }

        $grant = $req->request->getBoolean('grant');
        if ($grant && $security->isGrantedForUser($user, 'ROLE_BETA_USER')) {
            $this->addFlash('warning', $user->getUsername().' already has beta access.');

            return $redirect;
        }
        if (!$grant && !$user->hasRole('ROLE_BETA_USER')) {
            $this->addFlash('warning', $user->getUsername().' does not have the beta role.');

            return $redirect;
        }

        if ($grant) {
            $user->addRole('ROLE_BETA_USER');
        } else {
            $user->removeRole('ROLE_BETA_USER');
        }

        $this->getEM()->persist($user);
        $this->getEM()->flush();

        if ($grant) {
            $this->addFlash('success', $user->getUsername().' has been granted beta access.');
        } elseif ($security->isGrantedForUser($user, 'ROLE_BETA_USER')) {
            $this->addFlash('success', 'Removed the beta role from '.$user->getUsername().', who still has beta access through their other roles.');
        } else {
            $this->addFlash('success', $user->getUsername().' no longer has beta access.');
        }

        return $redirect;
    }

    /**
     * Freezes the user's packages with the chosen reason immediately (so suppressed ones stop being
     * served right away). Freezing goes through the entity so PackageListener records a PackageFrozen
     * audit entry per real transition (and Package::freeze() drops suppressed packages from the search
     * index). If the freeze reason suppresses/hides the package, purging is scheduled as a backgroudn job.
     */
    private function freezeUserPackages(User $user, User $actor, PackageFreezeReason $reason): void
    {
        $em = $this->getEM();

        /** @var list<Package> $packages */
        $packages = $em->getRepository(Package::class)->createQueryBuilder('p')
            ->leftJoin('p.maintainers', 'm')
            ->where('m.id = :maintainer')
            ->setParameter('maintainer', $user->getId())
            ->getQuery()->getResult();

        foreach ($packages as $package) {
            $package->freeze($reason);
        }
        $em->flush();

        if ($reason->suppressesPackage()) {
            foreach ($packages as $package) {
                $this->scheduler->schedulePackagePurge($package, $actor->getId());
            }
        }
    }

    #[Route(path: '/users/{name}/favorites/', name: 'user_favorites', methods: ['GET'])]
    public function favoritesAction(Request $req, #[VarName('name')] User $user, LoggerInterface $logger, RedisClient $redis, FavoriteManager $favoriteManager): Response
    {
        try {
            if (!$redis->isConnected()) {
                $redis->connect();
            }
        } catch (\Exception $e) {
            $this->addFlash('error', 'Could not connect to the Redis database.');
            $logger->notice($e->getMessage(), ['exception' => $e]);

            return $this->render('user/favorites.html.twig', ['user' => $user, 'packages' => []]);
        }

        $paginator = new Pagerfanta(
            new RedisAdapter($favoriteManager, $user)
        );

        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage(15);
        $paginator->setCurrentPage(max(1, $req->query->getInt('page', 1)));

        return $this->render('user/favorites.html.twig', ['packages' => $paginator, 'user' => $user]);
    }

    #[IsGranted(AccountActions::ManageFavorites->value, 'user')]
    #[Route(path: '/users/{name}/favorites/', name: 'user_add_fav', defaults: ['_format' => 'json'], methods: ['POST'])]
    public function postFavoriteAction(Request $req, #[VarName('name')] User $user, FavoriteManager $favoriteManager): Response
    {
        $packageName = $req->request->getString('package');
        $package = $this->getEM()
            ->getRepository(Package::class)
            ->findOneBy(['name' => $packageName]);

        if ($package === null) {
            throw $this->createNotFoundException('The given package "'.$packageName.'" was not found.');
        }

        $favoriteManager->markFavorite($user, $package);

        return new Response('{"status": "success"}', Response::HTTP_CREATED);
    }

    #[IsGranted(AccountActions::ManageFavorites->value, 'user')]
    #[Route(path: '/users/{name}/favorites/{package}', name: 'user_remove_fav', defaults: ['_format' => 'json'], requirements: ['package' => Package::PACKAGE_NAME_REGEX], methods: ['DELETE'])]
    public function deleteFavoriteAction(
        #[VarName('name')]
        User $user,
        #[MapEntity(mapping: ['package' => 'name'])]
        Package $package,
        FavoriteManager $favoriteManager,
    ): Response {
        $favoriteManager->removeFavorite($user, $package);

        return new Response('{"status": "success"}', Response::HTTP_NO_CONTENT);
    }

    #[IsGranted(AccountActions::DeleteAccount->value, 'user')]
    #[Route(path: '/users/{name}/delete', name: 'user_delete', methods: ['POST'])]
    public function deleteUserAction(#[VarName('name')] User $user, #[CurrentUser] User $loggedUser, Request $req, TokenStorageInterface $storage, EventDispatcherInterface $mainEventDispatcher): RedirectResponse
    {
        if (\count($user->getPackages()) > 0) {
            throw $this->createAccessDeniedException('The user has packages so it can not be deleted');
        }

        $form = $this->createFormBuilder([])->getForm();

        $form->submit($req->request->all('form'));
        if ($form->isSubmitted() && $form->isValid()) {
            $selfDelete = $user->getId() === $loggedUser->getId();

            $em = $this->getEM();
            $em->remove($user);
            $em->flush();

            // programmatic logout
            if ($selfDelete) {
                $logoutEvent = new LogoutEvent($req, $storage->getToken());
                $mainEventDispatcher->dispatch($logoutEvent);
                $response = $logoutEvent->getResponse();
                if (!$response instanceof Response) {
                    throw new \RuntimeException('No logout listener set the Response, make sure at least the DefaultLogoutListener is registered.');
                }
                $storage->setToken(null);
            }

            return $this->redirectToRoute('home');
        }

        return $this->redirectToRoute('user_profile', ['name' => $user->getUsername()]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route(path: '/users/{name}/totp/', name: 'user_totp_configure', methods: ['GET'])]
    public function configureTotpAuthAction(#[VarName('name')] User $user, #[CurrentUser] User $loggedUser): Response
    {
        if ($user->getId() === $loggedUser->getId()) {
            return $this->redirectToRoute('security_overview');
        }

        if (!$this->isGranted('ROLE_DISABLE_2FA')) {
            throw $this->createAccessDeniedException('You cannot change this user\'s two-factor authentication settings');
        }

        return $this->render(
            'user/security_overview.html.twig',
            ['user' => $user, 'backup_code' => null]
        );
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/profile/security', name: 'security_overview', methods: ['GET'])]
    public function securityOverview(Request $req, #[CurrentUser] User $user): Response
    {
        return $this->render(
            'user/security_overview.html.twig',
            ['user' => $user, 'backup_code' => $req->getSession()->remove('backup_code')]
        );
    }

    #[IsGranted(AccountActions::RegenerateBackupCode->value)]
    #[Route('/profile/security/backup-code', name: 'user_regenerate_backup_code', methods: ['POST'])]
    public function regenerateBackupCode(Request $request, #[CurrentUser] User $user, SecondFactorManager $secondFactors): Response
    {
        if (!$this->isCsrfTokenValid('regenerate_backup_code', $request->request->getString('_token'))
            || !$secondFactors->canUseBackupCodes($user) || !$user->hasSecondFactorAuthenticationEnabled()) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isGranted(SecondFactorVoter::IS_AUTHENTICATED_2FA_RECENTLY)) {
            $this->addFlash('info', 'Confirm your identity before generating a new backup code.');

            return $this->redirectToRoute($user->isTotpAuthenticationEnabled() ? 'user_verify_totp' : 'user_webauthn_manage', [
                'return_to' => $this->uriSigner->sign($this->generateUrl('security_overview')),
            ]);
        }

        try {
            $code = $secondFactors->regenerateBackupCode($user);
        } catch (BadCredentialsException|ServiceUnavailableHttpException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('security_overview');
        }

        $request->getSession()->remove('backup_code');

        return $this->render('user/security_overview.html.twig', ['user' => $user, 'backup_code' => $code], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/profile/security/authenticator', name: 'security_authenticator', methods: ['GET'])]
    public function authenticatorSettings(#[CurrentUser] User $user): Response
    {
        return $this->render('user/authenticator.html.twig', ['user' => $user]);
    }

    #[IsGranted(AccountActions::EnableTotp->value, 'user')]
    #[Route(path: '/users/{name}/totp/enable', name: 'user_totp_enable', methods: ['GET', 'POST'])]
    public function enableTotpAuthAction(
        Request $req,
        #[VarName('name')] User $user,
        #[CurrentUser] User $loggedUser,
        TotpAuthenticatorInterface $authenticator,
        TotpAuthManager $authManager,
        SecondFactorProofStore $secondFactorProofStore,
    ): Response {
        if ($user->isTotpAuthenticationEnabled()) {
            throw $this->createAccessDeniedException('Two-factor authentication is already enabled');
        }

        if ($user->hasAdvancedAccountProtection()) {
            $this->addFlash('error', 'Authenticator apps cannot be used while Advanced Account Protection is on.');

            return $this->redirectToRoute('security_authenticator');
        }

        if ($user->getWebAuthnCredentials() !== [] && !$this->isGranted(SecondFactorVoter::IS_AUTHENTICATED_2FA_RECENTLY)) {
            $this->addFlash('info', 'Confirm your identity with a passkey or security key before setting up an authenticator app.');

            return $this->redirectToRoute('user_webauthn_manage', [
                'return_to' => $this->uriSigner->sign($this->generateUrl('user_totp_enable', ['name' => $user->getUsername()])),
            ]);
        }

        $secret = (string) $req->getSession()->get('totp_secret') ?: $authenticator->generateSecret();
        // An empty secret would leave isTotpAuthenticationEnabled() reporting TOTP off while one is set.
        Assert::stringNotEmpty($secret);
        // Temporarily store this code on the user, as we'll need it there to generate the
        // QR code and to check the confirmation code.  We won't actually save this change
        // until we've confirmed the code
        $temporaryTotpUser = new TemporaryTotpUser($user, $secret);

        $enableRequest = new EnableTotpRequest();
        $form = $this->createForm(EnableTotpAuthType::class, $enableRequest, ['user' => $temporaryTotpUser])
            ->handleRequest($req);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $backupCode = $authManager->enableTotpAuthentication($user, $loggedUser, $secret);
            } catch (BadCredentialsException|ServiceUnavailableHttpException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('security_authenticator');
            }
            $req->getSession()->remove('totp_secret');

            $secondFactorProofStore->record($user, SecondFactorProofStore::TOTP);
            $this->addFlash('success', 'Authenticator app enabled.');

            if ($backupCode === null) {
                return $this->redirectToRoute('security_authenticator');
            }

            $req->getSession()->set('backup_code', $backupCode);

            return $this->redirectToRoute('user_totp_confirm', ['name' => $user->getUsername()]);
        }

        $req->getSession()->set('totp_secret', $secret);

        return $this->renderTotpSetup($user, $temporaryTotpUser, $form, $authenticator->getQRContent($temporaryTotpUser));
    }

    /** @param FormInterface<EnableTotpRequest> $form */
    private function renderTotpSetup(User $user, TemporaryTotpUser $temporaryTotpUser, FormInterface $form, string $qrContent): Response
    {
        $qrCode = new Builder(
            writer: new SvgWriter(),
            writerOptions: [],
            data: $qrContent,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 200,
            margin: 0,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
        );

        return $this->render(
            'user/enable_totp_auth.html.twig',
            [
                'user' => $user,
                'form' => $form,
                'tfaConfig' => $temporaryTotpUser->getTotpAuthenticationConfiguration(),
                'qrCode' => $qrCode->build()->getDataUri(),
            ]
        );
    }

    #[IsGranted('ROLE_USER')]
    #[Route(path: '/users/{name}/totp/confirm', name: 'user_totp_confirm', methods: ['GET'])]
    public function confirmTotpAuthAction(#[VarName('name')] User $user, #[CurrentUser] User $loggedUser, Request $req): Response
    {
        if ($user->getId() !== $loggedUser->getId()) {
            throw $this->createAccessDeniedException('You cannot change this user\'s two-factor authentication settings');
        }

        $backupCode = $req->getSession()->remove('backup_code');

        if (empty($backupCode) || $this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('security_overview');
        }

        return $this->render(
            'user/confirm_totp_auth.html.twig',
            ['user' => $user, 'backup_code' => $backupCode]
        );
    }

    #[IsGranted(AccountActions::DisableTotp->value, 'user')]
    #[Route(path: '/users/{name}/totp/disable', name: 'user_totp_disable', methods: ['GET', 'POST'])]
    public function disableTotpAuthAction(Request $req, #[VarName('name')] User $user, #[CurrentUser] User $loggedUser, TotpAuthManager $authManager): Response
    {
        if (!$user->isTotpAuthenticationEnabled()) {
            return $this->redirectToRoute('user_totp_configure', ['name' => $user->getUsername()]);
        }

        // Removing your own authenticator requires second-factor authentication or verification within the last 10 minutes
        // Admin and support removal of another user's authenticator follows the separate permission check above
        if ($user->getId() === $loggedUser->getId() && !$this->isGranted(SecondFactorVoter::IS_AUTHENTICATED_2FA_RECENTLY)) {
            // Return to the confirmation page for this account without carrying over a removal token
            $returnUrl = $this->generateUrl('user_totp_disable', ['name' => $user->getUsername()]);

            return $this->redirectToRoute('user_verify_totp', ['return_to' => $this->uriSigner->sign($returnUrl)]);
        }

        if ($req->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('disable_totp', $req->request->getString('token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            try {
                $authManager->disableTotpAuthentication($user, $loggedUser, $user->getId() === $loggedUser->getId() ? 'Manually disabled' : 'Disabled on request from user');
            } catch (BadCredentialsException|ServiceUnavailableHttpException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('user_totp_configure', ['name' => $user->getUsername()]);
            }

            $this->addFlash('success', 'Authenticator app removed.');

            return $this->redirectToRoute('user_totp_configure', ['name' => $user->getUsername()]);
        }

        return $this->render(
            'user/disable_totp_auth.html.twig',
            ['user' => $user]
        );
    }
}
