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
    ) {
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
    public static function fromApiResponse(string $host, ?array $data): ?self
    {
        return match ($host) {
            'github.com' => self::create($host, $data['id'] ?? null, $data['owner']['id'] ?? null),
            'gitlab.com' => self::create($host, $data['id'] ?? null, $data['namespace']['id'] ?? null),
            'bitbucket.org' => self::create($host, $data['uuid'] ?? null, $data['workspace']['uuid'] ?? null),
            default => self::create($host, $data['id'] ?? null, $data['owner']['id'] ?? null),
        };
    }

    /**
     * @param array<mixed> $repoData a GitHub repository as the API returns it
     */
    public static function getGitHubOwnerId(array $repoData): ?string
    {
        return self::normalizeId($repoData['owner']['id'] ?? null);
    }

    private static function create(string $host, mixed $id, mixed $ownerId): ?self
    {
        $id = self::normalizeId($id);

        return null === $id ? null : new self($host.'/'.$id, self::normalizeId($ownerId));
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
