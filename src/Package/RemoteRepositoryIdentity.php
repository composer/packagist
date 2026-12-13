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
            $data = $driver->getRepoData();

            return self::create('github.com', $data['id'] ?? null, $data['owner']['id'] ?? null);
        }
        if ($driver instanceof GitLabDriver) {
            $data = $driver->getRepoData();

            return self::create('gitlab.com', $data['id'] ?? null, $data['namespace']['id'] ?? null);
        }
        if ($driver instanceof GitBitbucketDriver) {
            $data = $driver->getRemoteRepositoryData();

            return self::create('bitbucket.org', $data['uuid'] ?? null, $data['workspace']['uuid'] ?? null);
        }
        if ($driver instanceof ForgejoDriver) {
            $data = $driver->getRemoteRepositoryData();
            $host = \is_string($data['html_url'] ?? null) ? parse_url($data['html_url'], \PHP_URL_HOST) : null;

            return \is_string($host) ? self::create(strtolower($host), $data['id'] ?? null, $data['owner']['id'] ?? null) : null;
        }

        return null;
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
