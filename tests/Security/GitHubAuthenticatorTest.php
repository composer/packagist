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

use App\Security\GitHubAuthenticator;
use App\Security\GitHubUnavailableException;
use Doctrine\Persistence\ManagerRegistry;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\Provider\GithubClient;
use KnpU\OAuth2ClientBundle\Security\Exception\IdentityProviderAuthenticationException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\HttpUtils;

class GitHubAuthenticatorTest extends TestCase
{
    public function testNonJsonErrorDuringTokenExchangeFailsAuthentication(): void
    {
        $client = $this->createStub(GithubClient::class);
        $client->method('getAccessToken')->willThrowException(new \UnexpectedValueException('An OAuth server error was encountered that did not contain a JSON body'));

        $this->expectException(GitHubUnavailableException::class);
        $this->createAuthenticator($client)->authenticate(new Request());
    }

    public function testTransportErrorDuringTokenExchangeFailsAuthentication(): void
    {
        $client = $this->createStub(GithubClient::class);
        $client->method('getAccessToken')->willThrowException(new ConnectException('Connection timed out', new PsrRequest('POST', 'https://github.com/login/oauth/access_token')));

        $this->expectException(GitHubUnavailableException::class);
        $this->createAuthenticator($client)->authenticate(new Request());
    }

    public function testNonJsonErrorWhileLoadingUserFailsAuthentication(): void
    {
        $client = $this->createStub(GithubClient::class);
        $client->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'gho_token']));
        $client->method('fetchUserFromToken')->willThrowException(new \UnexpectedValueException('Failed to parse JSON response: Syntax error'));

        $passport = $this->createAuthenticator($client)->authenticate(new Request());
        $badge = $passport->getBadge(UserBadge::class);
        $this->assertInstanceOf(UserBadge::class, $badge);

        $this->expectException(GitHubUnavailableException::class);
        $badge->getUser();
    }

    public function testErrorResponseWhileLoadingUserFailsAuthentication(): void
    {
        $client = $this->createStub(GithubClient::class);
        $client->method('getAccessToken')->willReturn(new AccessToken(['access_token' => 'gho_token']));
        $client->method('fetchUserFromToken')->willThrowException(new IdentityProviderException('Bad Gateway', 502, '<html>'));

        $passport = $this->createAuthenticator($client)->authenticate(new Request());
        $badge = $passport->getBadge(UserBadge::class);
        $this->assertInstanceOf(UserBadge::class, $badge);

        $this->expectException(IdentityProviderAuthenticationException::class);
        $this->expectExceptionMessage('Bad Gateway');
        $badge->getUser();
    }

    public function testIdentityProviderErrorKeepsItsOwnMessage(): void
    {
        $client = $this->createStub(GithubClient::class);
        $client->method('getAccessToken')->willThrowException(new IdentityProviderException('bad_verification_code', 0, []));

        $this->expectException(IdentityProviderAuthenticationException::class);
        $this->createAuthenticator($client)->authenticate(new Request());
    }

    public function testUnavailableExceptionHasUserFacingMessage(): void
    {
        $previous = new \UnexpectedValueException('internal detail');
        $exception = new GitHubUnavailableException($previous);

        $this->assertStringContainsString('GitHub did not respond as expected', $exception->getMessageKey());
        $this->assertStringNotContainsString('internal detail', $exception->getMessageKey());
        $this->assertSame($previous, $exception->getPrevious());
    }

    private function createAuthenticator(GithubClient $client): GitHubAuthenticator
    {
        $registry = $this->createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturn($client);

        return new GitHubAuthenticator(
            $registry,
            $this->createStub(ManagerRegistry::class),
            $this->createStub(HttpUtils::class),
            $this->createStub(UserPasswordHasherInterface::class),
            new NoPrivateNetworkHttpClient(new MockHttpClient()),
        );
    }
}
