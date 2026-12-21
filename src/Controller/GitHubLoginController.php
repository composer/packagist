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

use App\Entity\AuditRecord;
use App\Entity\User;
use App\Security\UserNotifier;
use App\Security\Voter\AccountActions;
use App\Service\Scheduler;
use GuzzleHttp\Exception\GuzzleException;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\Provider\GithubClient;
use KnpU\OAuth2ClientBundle\Exception\InvalidStateException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\GithubResourceOwner;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class GitHubLoginController extends Controller
{
    /**
     * Link to this controller to start the "connect" process
     */
    #[IsGranted(AccountActions::ConnectGitHub->value)]
    #[Route(path: '/connect/github', name: 'connect_github_start')]
    public function connect(ClientRegistry $clientRegistry): RedirectResponse
    {
        $user = $this->getUser();
        if (!\is_object($user)) {
            throw $this->createAccessDeniedException('This user does not have access to this section.');
        }

        return $clientRegistry
            ->getClient('github')
            ->redirect([
                // the scopes you want to access
                'admin:repo_hook', 'read:org', 'user:email',
            ], [
                'redirect_uri' => $this->generateUrl('connect_github_check', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }

    /**
     * Link to this controller to start the "connect" process
     */
    #[Route(path: '/login/github', name: 'login_github_start')]
    #[IsGranted('PUBLIC_ACCESS')]
    public function login(ClientRegistry $clientRegistry): RedirectResponse
    {
        return $clientRegistry
            ->getClient('github')
            ->redirect([
                // the scopes you want to access
                'admin:repo_hook', 'read:org', 'user:email',
            ], [
                'redirect_uri' => $this->generateUrl('login_github_check', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }

    /**
     * After going to GitHub, you're redirected back here
     * because this is the "redirect_route" you configured
     * in config/packages/knpu_oauth2_client.yaml
     */
    #[IsGranted(AccountActions::ConnectGitHub->value)]
    #[Route(path: '/connect/github/check', name: 'connect_github_check')]
    public function connectCheck(ClientRegistry $clientRegistry, Scheduler $scheduler, UserNotifier $userNotifier, #[CurrentUser] User $user): RedirectResponse
    {
        /** @var GithubClient $client */
        $client = $clientRegistry->getClient('github');
        try {
            /** @var AccessToken $token */
            $token = $client->getAccessToken();
            if ($user->getGithubId()) {
                $this->addFlash('error', 'You must disconnect your GitHub account before you can connect a new one.');

                return $this->redirectToRoute('edit_profile');
            }

            /** @var GithubResourceOwner $ghUser */
            $ghUser = $client->fetchUserFromToken($token);
            if (!$ghUser->getId() || $ghUser->getId() <= 0) {
                throw new \LogicException('Failed to load info from GitHub');
            }

            $previousUser = $this->getEM()->getRepository(User::class)->findOneBy(['githubId' => $ghUser->getId()]);

            // The account is already connected. Do nothing
            if ($previousUser === $user) {
                return $this->redirectToRoute('edit_profile');
            }

            $oldScope = $user->getGithubScope() ?: '';
            $githubNickname = $ghUser->getNickname();

            $user->setGithubId((string) $ghUser->getId());
            $user->setGithubToken($token->getToken());
            $user->setGithubScope($token->getValues()['scope']);

            // 'disconnect' a previous account
            if (null !== $previousUser) {
                $this->disconnectUser($previousUser);
                $this->getEM()->persist($previousUser);
                $this->getEM()->persist(AuditRecord::gitHubDisconnectedFromUser($previousUser, $user));
            }

            $this->getEM()->persist($user);
            $this->getEM()->persist(AuditRecord::gitHubLinkedWithUser($user, $user, $githubNickname ?? '', $ghUser->getId()));
            $this->getEM()->flush();

            $scheduler->scheduleUserScopeMigration($user->getId(), $oldScope, $user->getGithubScope() ?? '');
            $userNotifier->notifyChange($user->getEmail(), 'A GitHub account ('.$githubNickname.') has been connected to your Packagist.org account.');

            $this->addFlash('success', 'You have connected your GitHub account ('.$githubNickname.') to your Packagist.org account.');
        } catch (IdentityProviderException|InvalidStateException $e) {
            $this->addFlash('error', 'Failed OAuth Login: '.$e->getMessage());
        } catch (\UnexpectedValueException|GuzzleException) {
            $this->addFlash('error', 'GitHub did not respond as expected, please try connecting your account again in a moment.');
        }

        return $this->redirectToRoute('edit_profile');
    }

    /**
     * After going to GitHub, you're redirected back here
     * because this is the "redirect_route" you configured
     * in config/packages/knpu_oauth2_client.yaml
     */
    #[Route(path: '/login/github/check', name: 'login_github_check', defaults: ['_format' => 'html'])]
    #[IsGranted('PUBLIC_ACCESS')]
    public function loginCheck(ClientRegistry $clientRegistry): void
    {
    }

    #[IsGranted(AccountActions::DisconnectGitHub->value)]
    #[IsCsrfTokenValid('unlink_github', tokenKey: 'token')]
    #[Route(path: '/oauth/github/disconnect', name: 'user_github_disconnect', methods: ['POST'])]
    public function disconnect(UserNotifier $userNotifier, #[CurrentUser] User $user): RedirectResponse
    {
        if ($user->getGithubId()) {
            $this->disconnectUser($user);
            $this->getEM()->persist($user);
            $this->getEM()->persist(AuditRecord::gitHubDisconnectedFromUser($user, $user));
            $this->getEM()->flush();
            $userNotifier->notifyChange($user->getEmail(), 'Your GitHub account has been disconnected from your Packagist.org account.');
        }

        return $this->redirectToRoute('edit_profile');
    }

    private function disconnectUser(User $user): void
    {
        $user->setGithubId(null);
        $user->setGithubToken(null);
        $user->setGithubScope(null);
    }
}
