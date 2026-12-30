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

namespace App\SecurityAdvisory;

use App\Entity\Package;
use App\Entity\SecurityAdvisory;
use App\Model\ProviderManager;
use App\Service\FallbackGitHubAuthProvider;
use Composer\Pcre\Preg;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the advisories a repository published itself on GitHub, which can take days to reach the
 * global GitHub Advisory Database.
 */
class GitHubRepositorySecurityAdvisoriesSource
{
    /**
     * All repositories share one source: an advisory is identified by its GHSA id, which is unique across GitHub
     */
    public const string SOURCE_NAME = 'GitHubRepository';

    private const int MAX_PAGES = 20;

    /** Enough to see past the drafts listed before the latest public change, on repositories where the token can see drafts */
    private const int CHANGE_CHECK_PAGE_SIZE = 20;

    /** Bump when advisory parsing changes (here or in GitHubSecurityAdvisoriesSource) so stored advisories are fetched again */
    private const int PARSER_VERSION = 6;

    public function __construct(
        #[Autowire(service: 'http_client')]
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly ProviderManager $providerManager,
        private readonly FallbackGitHubAuthProvider $fallbackGitHubAuthProvider,
    ) {
    }

    /**
     * @param string $remoteId a package's remote id, e.g. github.com/1234
     */
    public static function getRepositoryId(?string $remoteId): ?int
    {
        if (null !== $remoteId && Preg::isMatchStrictGroups('{^github\.com/(\d+)$}', $remoteId, $match)) {
            return (int) $match[1];
        }

        return null;
    }

    public function updateAdvisoryMonorepo(Package $package, ?string $supportSource): void
    {
        // Composer fills in a /tree/... link when support.source is missing. Only an explicit
        // repository URL on the default branch opts this package into another repository's advisories.
        if (
            null === $supportSource
            || !Preg::isMatchStrictGroups('{^https://github\.com/([a-z0-9-]{1,39}/[a-z0-9_.-]{1,100}?)(?:\.git)?/?$}iD', $supportSource, $match)
            || 0 === strcasecmp('https://github.com/'.$match[1], $package->getRepository())
        ) {
            $package->setAdvisoryMonorepo(null, null);

            return;
        }

        $name = strtolower($match[1]);
        if ($name === $package->advisoryMonorepoName) {
            return;
        }

        // Revoke the previous association even if the new name cannot be resolved yet.
        $package->setAdvisoryMonorepo(null, null);
        try {
            $repo = $this->httpClient->request('GET', 'https://api.github.com/repos/'.$name, ['headers' => $this->getHeaders()])->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Failed to resolve GitHub advisory monorepo.', ['repository' => $name, 'exception' => $e]);

            return;
        }

        if (\is_int($repo['id'] ?? null) && $repo['id'] > 0 && 'github.com/'.$repo['id'] !== $package->getRemoteId()) {
            $package->setAdvisoryMonorepo($name, $repo['id']);
        }
    }

    /**
     * Lists a repository's advisories, latest change first, in every state the token can see: withdrawn ones
     * must be seen to be removed. The id rather than the name pins the repository the package was vetted for.
     */
    public static function getListUrl(int $repositoryId, bool $changeCheck = false): string
    {
        return 'https://api.github.com/repositories/'.$repositoryId.'/security-advisories?sort=updated&direction=desc&per_page='.($changeCheck ? self::CHANGE_CHECK_PAGE_SIZE : 100);
    }

    /**
     * Identifies the latest public change to a repository's advisories, to tell from one cheap request
     * whether a full fetch is needed.
     *
     * @param array<mixed> $advisories the first page of {@see getListUrl()}
     */
    public static function getChangeKey(array $advisories): string
    {
        foreach ($advisories as $advisory) {
            if (
                \is_array($advisory)
                && \in_array($advisory['state'] ?? null, ['published', 'withdrawn'], true)
                && \is_string($advisory['ghsa_id'] ?? null)
                && \is_string($advisory['updated_at'] ?? null)
            ) {
                return 'v'.self::PARSER_VERSION.':'.$advisory['ghsa_id'].'@'.$advisory['updated_at'];
            }
        }

        return '';
    }

    /**
     * One request telling whether the advisories changed since {@see getAdvisories()} returned the stored key
     *
     * @return string|null null if the check failed
     */
    public function fetchChangeKey(int $repositoryId): ?string
    {
        try {
            $advisories = $this->httpClient->request('GET', self::getListUrl($repositoryId, changeCheck: true), ['headers' => $this->getHeaders()])->toArray();
        } catch (ExceptionInterface $e) {
            $this->logger->warning('Failed to check GitHub repository advisories for changes.', ['repository' => $repositoryId, 'exception' => $e]);

            return null;
        }
        if (!array_is_list($advisories)) {
            $this->logger->warning('Unexpected GitHub repository advisories response.', ['repository' => $repositoryId]);

            return null;
        }

        return self::getChangeKey($advisories);
    }

    /**
     * @param list<string> $vendors
     * @param list<string> $splitPackages
     */
    public static function canPublishFor(string $packageName, array $vendors, array $splitPackages): bool
    {
        $vendor = explode('/', $packageName)[0];

        return array_any($vendors, static fn (string $allowed) => 0 === strcasecmp($vendor, $allowed))
            || array_any($splitPackages, static fn (string $split) => 0 === strcasecmp($packageName, $split));
    }

    /**
     * listedIds holds every GHSA id the repository lists, in any state: the result is authoritative for those only
     *
     * @param list<string> $allowedVendors vendors of packages built from this repository
     * @param list<string> $splitPackages packages explicitly naming this repository, not their whole vendor
     *
     * @return array{advisories: RemoteSecurityAdvisoryCollection, changeKey: string, listedIds: list<string>, withdrawnIds: list<string>}|null null if the advisories could not be fetched completely
     */
    public function getAdvisories(int $repositoryId, array $allowedVendors, array $splitPackages = []): ?array
    {
        $sourceName = self::SOURCE_NAME;
        $headers = $this->getHeaders();

        /** @var array<string, array<string, RemoteSecurityAdvisory>> $advisoryMap */
        $advisoryMap = [];
        /** @var array<string, array<string, list<string>>> $fixedVersions package => remote id => patched versions of all its ranges */
        $fixedVersions = [];
        /** @var array<string, array<string, string>> $foundPackageCves package => cve => remote id of the advisory kept for it */
        $foundPackageCves = [];

        $changeKey = null;
        $listedIds = [];
        $withdrawnIds = [];
        $url = self::getListUrl($repositoryId);
        $pages = 0;
        while (null !== $url) {
            if (++$pages > self::MAX_PAGES) {
                $this->logger->error('Too many pages of GitHub repository advisories, aborting.', ['repository' => $repositoryId]);

                return null;
            }

            try {
                $response = $this->httpClient->request('GET', $url, ['headers' => $headers]);
                $advisories = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
                $url = self::getNextPageUrl($response->getHeaders()['link'][0] ?? null);
            } catch (ExceptionInterface|\JsonException $e) {
                $this->logger->warning('Failed to fetch GitHub repository advisories.', ['repository' => $repositoryId, 'exception' => $e]);

                return null;
            }

            if (!\is_array($advisories) || !array_is_list($advisories)) {
                $this->logger->warning('Unexpected GitHub repository advisories response.', ['repository' => $repositoryId]);

                return null;
            }

            // computed from what fetchChangeKey() sees, else the two never agree when drafts are listed first
            $changeKey ??= self::getChangeKey(\array_slice($advisories, 0, self::CHANGE_CHECK_PAGE_SIZE));
            foreach ($advisories as $advisory) {
                if (\is_array($advisory) && \is_string($advisory['ghsa_id'] ?? null)) {
                    $listedIds[] = $advisory['ghsa_id'];
                    if (($advisory['state'] ?? null) === 'withdrawn') {
                        $withdrawnIds[] = $advisory['ghsa_id'];
                    }
                }
            }

            foreach ($advisories as $advisory) {
                if (!\is_array($advisory) || ($advisory['state'] ?? null) !== 'published' || !\is_string($advisory['ghsa_id'] ?? null) || !\is_string($advisory['published_at'] ?? null)) {
                    continue;
                }

                $remoteId = $advisory['ghsa_id'];
                $cve = \is_string($advisory['cve_id'] ?? null) ? $advisory['cve_id'] : null;
                if (\in_array($cve, GitHubSecurityAdvisoriesSource::IGNORE_CVES, true)) {
                    continue;
                }

                try {
                    $date = new \DateTimeImmutable($advisory['published_at']);
                } catch (\Exception) {
                    $this->logger->warning('Skipped GitHub repository advisory with an invalid publication date.', ['repository' => $repositoryId, 'advisory' => $remoteId]);
                    continue;
                }

                foreach ($advisory['vulnerabilities'] ?? [] as $vulnerability) {
                    if (($vulnerability['package']['ecosystem'] ?? null) !== 'composer' || !\is_string($vulnerability['package']['name'] ?? null)) {
                        continue;
                    }

                    $packageName = strtolower(trim($vulnerability['package']['name']));
                    if (!self::canPublishFor($packageName, $allowedVendors, $splitPackages)) {
                        $this->logger->info('Skipped GitHub repository advisory for a package of another vendor.', ['repository' => $repositoryId, 'advisory' => $remoteId, 'package' => $packageName]);
                        continue;
                    }

                    if (!\is_string($vulnerability['vulnerable_version_range'] ?? null) || '' === trim($vulnerability['vulnerable_version_range'])) {
                        continue;
                    }

                    $patchedVersion = \is_string($vulnerability['patched_versions'] ?? null) ? $vulnerability['patched_versions'] : null;
                    $versionRange = GitHubSecurityAdvisoriesSource::normalizeVersionRange($vulnerability['vulnerable_version_range'], $patchedVersion);

                    if (isset($advisoryMap[$packageName][$remoteId])) {
                        $advisoryMap[$packageName][$remoteId] = $advisoryMap[$packageName][$remoteId]->withAddedAffectedVersion($versionRange);
                        array_push($fixedVersions[$packageName][$remoteId], ...GitHubSecurityAdvisoriesSource::splitPatchedVersions($patchedVersion));
                        continue;
                    }

                    // keep the first advisory per CVE and record the others as aliases, as GitHubSecurityAdvisoriesSource does
                    if (null !== $cve) {
                        if (isset($foundPackageCves[$packageName][$cve])) {
                            $keptId = $foundPackageCves[$packageName][$cve];
                            $advisoryMap[$packageName][$keptId] = $advisoryMap[$packageName][$keptId]->withAddedAlias($remoteId);
                            continue;
                        }
                        $foundPackageCves[$packageName][$cve] = $remoteId;
                    }

                    $fixedVersions[$packageName][$remoteId] = GitHubSecurityAdvisoriesSource::splitPatchedVersions($patchedVersion);
                    $advisoryMap[$packageName][$remoteId] = new RemoteSecurityAdvisory(
                        $remoteId,
                        \is_string($advisory['summary'] ?? null) ? $advisory['summary'] : $remoteId,
                        $packageName,
                        $versionRange,
                        \is_string($advisory['html_url'] ?? null) ? $advisory['html_url'] : 'https://github.com/advisories/'.$remoteId,
                        $cve,
                        $date,
                        $this->providerManager->packageExists($packageName) ? SecurityAdvisory::PACKAGIST_ORG : null,
                        [],
                        $sourceName,
                        Severity::fromGitHub(\is_string($advisory['severity'] ?? null) ? $advisory['severity'] : null),
                        array_values(array_filter([$remoteId, $cve])),
                    );
                }
            }
        }

        $result = [];
        foreach ($advisoryMap as $packageName => $packageAdvisories) {
            foreach ($packageAdvisories as $remoteId => $packageAdvisory) {
                $result[] = $packageAdvisory->withFixedVersions($fixedVersions[$packageName][$remoteId]);
            }
        }

        return ['advisories' => new RemoteSecurityAdvisoryCollection($result), 'changeKey' => $changeKey, 'listedIds' => $listedIds, 'withdrawnIds' => $withdrawnIds];
    }

    /**
     * The fallback token, the same for the check and the fetch, so both see the same listing
     *
     * @return array<string, string>
     */
    private function getHeaders(): array
    {
        $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'];
        if (null !== $token = $this->fallbackGitHubAuthProvider->getAuthToken()) {
            $headers['Authorization'] = 'token '.$token;
        }

        return $headers;
    }

    private static function getNextPageUrl(?string $linkHeader): ?string
    {
        if (null !== $linkHeader && Preg::isMatchStrictGroups('{<(https://api\.github\.com/[^>]+)>;\s*rel="next"}', $linkHeader, $match)) {
            return $match[1];
        }

        return null;
    }
}
