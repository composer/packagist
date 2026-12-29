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

use App\Entity\Package;
use App\Model\DownloadManager;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\Service\FallbackGitHubAuthProvider;
use Predis\PredisException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Decides whether the repository found at a package's URL may replace the one whose id was stored for it.
 */
class RemoteIdMismatchResolver
{
    /**
     * Ids stored before the updater checked them went stale unnoticed, so deleted repositories are accepted
     * until then to let those packages recover without support requests.
     */
    public const string GRACE_PERIOD_END = '2027-01-07 00:00:00 UTC';

    public const int LOW_DOWNLOADS_THRESHOLD = 1000;

    /** A self-hosted server controls both ids it reports, so only these hosts' owner ids are trusted */
    private const array OWNER_ID_HOSTS = ['gitlab.com', 'bitbucket.org', 'codeberg.org'];

    public function __construct(
        #[Autowire(service: 'http_client')]
        private readonly HttpClientInterface $httpClient,
        private readonly FallbackGitHubAuthProvider $fallbackGitHubAuthProvider,
        private readonly DownloadManager $downloadManager,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function resolve(Package $package, string $newRemoteId, ?string $newOwnerId): RemoteIdMismatch
    {
        $knownRemoteId = (string) $package->getRemoteId();
        if ($knownRemoteId === $newRemoteId) {
            return new RemoteIdMismatch(RemoteIdMismatchVerdict::Matches);
        }

        if ($package->isRemoteRepositoryGone()) {
            return new RemoteIdMismatch(RemoteIdMismatchVerdict::OwnerChanged);
        }

        $knownRepositoryId = GitHubRepositorySecurityAdvisoriesSource::getRepositoryId($knownRemoteId);
        if (null === $knownRepositoryId || null === GitHubRepositorySecurityAdvisoriesSource::getRepositoryId($newRemoteId)) {
            // other hosts are not asked whether the known repository still exists, so only a same-owner replacement is safe
            $host = strstr($newRemoteId, '/', true);
            $trustedHost = strstr($knownRemoteId, '/', true) === $host && \in_array($host, self::OWNER_ID_HOSTS, true);
            if ($trustedHost && null !== $package->remoteOwnerId && null !== $newOwnerId) {
                return new RemoteIdMismatch($package->remoteOwnerId === $newOwnerId ? RemoteIdMismatchVerdict::SameOwner : RemoteIdMismatchVerdict::OwnerChanged);
            }

            return new RemoteIdMismatch(RemoteIdMismatchVerdict::Unsupported);
        }

        $knownRepository = $this->fetch('https://api.github.com/repositories/'.$knownRepositoryId);
        if (false === $knownRepository) {
            return new RemoteIdMismatch(RemoteIdMismatchVerdict::Unknown);
        }

        if (null !== $knownRepository) {
            if (null !== $newOwnerId && RemoteRepositoryIdentity::getGitHubOwnerId($knownRepository) === $newOwnerId) {
                return new RemoteIdMismatch(RemoteIdMismatchVerdict::SameOwner);
            }

            return new RemoteIdMismatch(RemoteIdMismatchVerdict::OtherOwner, \is_string($knownRepository['full_name'] ?? null) ? $knownRepository['full_name'] : null);
        }

        // the account that owned the deleted repository, if known, settles it before downloads or the grace period do
        if (null !== $package->remoteOwnerId && null !== $newOwnerId) {
            return new RemoteIdMismatch($package->remoteOwnerId === $newOwnerId ? RemoteIdMismatchVerdict::SameOwner : RemoteIdMismatchVerdict::OwnerChanged);
        }

        try {
            $popular = $this->downloadManager->getTotalDownloads($package) >= self::LOW_DOWNLOADS_THRESHOLD;
        } catch (PredisException) {
            $popular = null;
        }

        if ($this->clock->now() < new \DateTimeImmutable(self::GRACE_PERIOD_END)) {
            return new RemoteIdMismatch(RemoteIdMismatchVerdict::GracePeriod, notifyAdmins: false !== $popular);
        }

        return match ($popular) {
            false => new RemoteIdMismatch(RemoteIdMismatchVerdict::LowDownloads),
            true => new RemoteIdMismatch(RemoteIdMismatchVerdict::Popular),
            null => new RemoteIdMismatch(RemoteIdMismatchVerdict::Unknown),
        };
    }

    /**
     * Looks up the repository at the package URL as GitHub reports it now
     *
     * @return array{remoteId: string, ownerId: string|null}|false|null null if it is gone, false if the lookup failed
     */
    public function fetchCurrentRepository(Package $package): array|false|null
    {
        $components = $package->getGitHubComponents();
        if (null === $components) {
            throw new \InvalidArgumentException($package->getName().' is not hosted on GitHub');
        }

        $repository = $this->fetch('https://api.github.com/repos/'.$components[1].'/'.$components[2]);
        if (!\is_array($repository)) {
            return $repository;
        }
        if (!\is_int($repository['id'] ?? null)) {
            return false;
        }

        return ['remoteId' => 'github.com/'.$repository['id'], 'ownerId' => RemoteRepositoryIdentity::getGitHubOwnerId($repository)];
    }

    /**
     * @return array<mixed>|false|null null on 404, false on any other failure
     */
    private function fetch(string $url): array|false|null
    {
        $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
        if (null !== $token = $this->fallbackGitHubAuthProvider->getAuthToken()) {
            $headers['Authorization'] = 'token '.$token;
        }

        try {
            $response = $this->httpClient->request('GET', $url, ['headers' => $headers]);
            // a private or deleted repository is a 404 alike
            if (404 === $response->getStatusCode()) {
                return null;
            }

            return $response->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Failed to look up a GitHub repository for a remote id mismatch.', ['url' => $url, 'exception' => $e]);

            return false;
        }
    }
}
