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

namespace App\Package;

use App\Service\FallbackGitHubAuthProvider;
use Composer\Pcre\Preg;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Asks a repository's host for its ids, without setting up a VCS driver
 */
class RemoteRepositoryLookup
{
    public function __construct(
        #[Autowire(service: 'http_client')]
        private readonly HttpClientInterface $httpClient,
        private readonly FallbackGitHubAuthProvider $fallbackGitHubAuthProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @throws RemoteRepositoryRateLimitedException
     */
    public function lookup(string $repositoryUrl): FoundRemoteRepository|RemoteRepositoryLookupOutcome
    {
        $parsed = self::parseUrl($repositoryUrl);
        if (null === $parsed) {
            return RemoteRepositoryLookupOutcome::Unsupported;
        }
        [$host, $fullPath] = $parsed;
        $segments = explode('/', $fullPath);
        $path = implode('/', array_map(rawurlencode(...), $segments));

        $headers = [];
        $url = match ($host) {
            'github.com' => 'https://api.github.com/repos/'.$path,
            'gitlab.com' => 'https://gitlab.com/api/v4/projects/'.rawurlencode($fullPath),
            'bitbucket.org' => 'https://api.bitbucket.org/2.0/repositories/'.$path.'?fields=uuid,workspace.uuid,links.html.href',
            default => 'https://'.$host.'/api/v1/repos/'.$path,
        };
        if ('github.com' === $host) {
            $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
            if (null !== $token = $this->fallbackGitHubAuthProvider->getAuthToken()) {
                $headers['Authorization'] = 'token '.$token;
            }
        }

        try {
            $response = $this->httpClient->request('GET', $url, ['headers' => $headers]);
            $status = $response->getStatusCode();
            if (429 === $status || (403 === $status && '0' === ($response->getHeaders(false)['x-ratelimit-remaining'][0] ?? null))) {
                throw new RemoteRepositoryRateLimitedException($host, $this->getRetryAt($response));
            }
            // private repositories are reported as missing too
            if (404 === $status || 410 === $status) {
                return RemoteRepositoryLookupOutcome::Gone;
            }
            if (200 !== $status) {
                return RemoteRepositoryLookupOutcome::Failed;
            }

            $data = $response->toArray();
            $identity = RemoteRepositoryIdentity::fromApiResponse($host, $data);
            if (null === $identity) {
                return RemoteRepositoryLookupOutcome::Failed;
            }

            return new FoundRemoteRepository($identity, self::getMovedTo($repositoryUrl, $host, $fullPath, $data));
        } catch (ExceptionInterface) {
            return RemoteRepositoryLookupOutcome::Failed;
        }
    }

    /**
     * @return array{string, string}|null the lowercased host and the repository path without .git
     */
    private static function parseUrl(string $url): ?array
    {
        if (!Preg::isMatchStrictGroups('{^https://(github\.com|gitlab\.com|bitbucket\.org|codeberg\.org)/([^/?#]+(?:/[^/?#]+)+)/?$}i', $url, $match)) {
            return null;
        }
        $host = strtolower($match[1]);
        $path = Preg::replace('{\.git$}i', '', $match[2]);
        // only GitLab nests groups
        if ('gitlab.com' !== $host && 2 !== substr_count($path, '/') + 1) {
            return null;
        }

        return [$host, $path];
    }

    /**
     * @param array<mixed> $data
     */
    private static function getMovedTo(string $requestedUrl, string $host, string $requestedPath, array $data): ?string
    {
        $url = match ($host) {
            'gitlab.com' => $data['web_url'] ?? null,
            'bitbucket.org' => $data['links']['html']['href'] ?? null,
            default => $data['html_url'] ?? null,
        };
        // only a move within the same host is followed, whatever else the server claims
        $parsed = \is_string($url) ? self::parseUrl(rtrim($url, '/')) : null;
        if (null === $parsed || $parsed[0] !== $host || 0 === strcasecmp($parsed[1], $requestedPath)) {
            return null;
        }

        return 'https://'.$host.'/'.$parsed[1].(str_ends_with(strtolower(rtrim($requestedUrl, '/')), '.git') ? '.git' : '');
    }

    private function getRetryAt(ResponseInterface $response): ?\DateTimeImmutable
    {
        $headers = $response->getHeaders(false);
        if (is_numeric($headers['retry-after'][0] ?? null)) {
            return $this->clock->now()->modify('+'.(int) $headers['retry-after'][0].' seconds');
        }
        foreach (['x-ratelimit-reset', 'ratelimit-reset'] as $name) {
            if (is_numeric($headers[$name][0] ?? null)) {
                return new \DateTimeImmutable('@'.(int) $headers[$name][0]);
            }
        }

        return null;
    }
}
