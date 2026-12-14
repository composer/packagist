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

use App\Package\Vcs\ForgejoDriver;
use App\Package\Vcs\GitBitbucketDriver;
use Composer\Pcre\Preg;
use Composer\Repository\Vcs\GitHubDriver;
use Composer\Repository\Vcs\GitLabDriver;
use Composer\Repository\Vcs\VcsDriverInterface;

/**
 * The host's stable ids for a repository and the account owning it, which survive renames but not re-creation
 */
final readonly class RemoteRepositoryIdentity
{
    public function __construct(
        public string $remoteId,
        public ?string $ownerId,
        /** Where the host serves the repository, as https://host/path, null when unknown */
        public ?string $url = null,
    ) {
    }

    /**
     * The URL the repository moved to when a rename or transfer changed it, keeping the current URL's .git suffix
     */
    public function getMovedTo(string $currentUrl): ?string
    {
        $current = self::parseUrl($currentUrl);
        $canonical = null !== $this->url ? self::parseUrl($this->url) : null;
        // only a move within the same host is followed, whatever else the server claims
        if (null === $current || null === $canonical || $current[0] !== $canonical[0] || 0 === strcasecmp($current[1], $canonical[1])) {
            return null;
        }

        return 'https://'.$canonical[0].'/'.$canonical[1].(str_ends_with(strtolower(rtrim($currentUrl, '/')), '.git') ? '.git' : '');
    }

    /**
     * @return array{string, string}|null the lowercased host and the repository path without .git
     */
    public static function parseUrl(string $url): ?array
    {
        if (!Preg::isMatchStrictGroups('{^https://([a-z0-9.-]+)/([^/?#]+(?:/[^/?#]+)+)/?$}i', $url, $match)) {
            return null;
        }
        $host = strtolower($match[1]);
        $path = Preg::replace('{\.git$}i', '', $match[2]);
        // only GitLab nests groups
        if ('gitlab.com' !== $host && 1 !== substr_count($path, '/')) {
            return null;
        }

        return [$host, $path];
    }

    public static function fromDriver(VcsDriverInterface $driver): ?self
    {
        if ($driver instanceof GitHubDriver) {
            return self::fromApiResponse('github.com', $driver->getRepoData());
        }
        if ($driver instanceof GitLabDriver) {
            return self::fromApiResponse('gitlab.com', $driver->getRepoData());
        }
        if ($driver instanceof GitBitbucketDriver) {
            return self::fromApiResponse('bitbucket.org', $driver->getRemoteRepositoryData());
        }
        if ($driver instanceof ForgejoDriver) {
            // the host queried, not the one the server claims in its answer
            return self::fromApiResponse(strtolower($driver->getOriginHost()), $driver->getRemoteRepositoryData());
        }

        return null;
    }

    /**
     * @param array<mixed>|null $data the repository as the host's API returns it, any host not named is taken for Forgejo
     */
    private static function fromApiResponse(string $host, ?array $data): ?self
    {
        return match ($host) {
            'github.com' => self::create($host, $data['id'] ?? null, $data['owner']['id'] ?? null, $data['html_url'] ?? null),
            'gitlab.com' => self::create($host, $data['id'] ?? null, $data['namespace']['id'] ?? null, $data['web_url'] ?? null),
            'bitbucket.org' => self::create($host, $data['uuid'] ?? null, $data['workspace']['uuid'] ?? null, $data['links']['html']['href'] ?? null),
            default => self::create($host, $data['id'] ?? null, $data['owner']['id'] ?? null, $data['html_url'] ?? null),
        };
    }

    /**
     * @param array<mixed> $repoData a GitHub repository as the API returns it
     */
    public static function getGitHubOwnerId(array $repoData): ?string
    {
        return self::normalizeId($repoData['owner']['id'] ?? null);
    }

    private static function create(string $host, mixed $id, mixed $ownerId, mixed $url): ?self
    {
        $id = self::normalizeId($id);
        $parsedUrl = \is_string($url) ? self::parseUrl($url) : null;
        $url = null !== $parsedUrl && $parsedUrl[0] === $host ? 'https://'.$host.'/'.$parsedUrl[1] : null;

        return null === $id ? null : new self($host.'/'.$id, self::normalizeId($ownerId), $url);
    }

    private static function normalizeId(mixed $id): ?string
    {
        if (\is_int($id)) {
            return (string) $id;
        }
        // Bitbucket wraps its uuids in braces
        if (\is_string($id) && '' !== $id = trim($id, '{}')) {
            return $id;
        }

        return null;
    }
}
