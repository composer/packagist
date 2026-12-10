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

use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Model\ProviderManager;
use Composer\IO\ConsoleIO;
use Composer\Pcre\Preg;
use Composer\Semver\Comparator;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Yanick Witschi <yanick.witschi@terminal42.ch>
 */
class GitHubSecurityAdvisoriesSource implements SecurityAdvisorySourceInterface
{
    public const SOURCE_NAME = 'GitHub';

    public const IGNORE_CVES = [
        'CVE-2024-36611', // @see https://phpc.social/@wouterj/113588554019692959
        'CVE-2024-36610', // @see https://phpc.social/@wouterj/113588554019692959
        'CVE-2024-57610', // store.sylius.com issue incorrectly filed as general sylius vulnerability https://github.com/nca785/CVE-2024-57610
    ];

    /**
     * Strips GitHub's spaces (e.g. "> 1.0") so ranges match other sources', and caps an open-ended
     * ">= x" range with "< patched", as GitHub reports e.g. ">= 3.0.0-RC1" patched in 3.7.0.
     * Several comma-separated patched versions split it into one range per branch, e.g. ">= 4.9.0"
     * patched in "5.3.50, 5.7.12" gives ">=4.9.0,<5.3.50|>=5.4.0-dev,<5.7.12".
     * Each vulnerability entry supplies the patched version for its own range.
     *
     * A space between two constraints is kept, as it means AND (">= 9.0 <= 9.5" from repository
     * advisories), and so are the spaces of a hyphen range ("1.0 - 2.0"), which are added when missing.
     * Commas that would make a range match nothing mean OR ("< 9.0, 9.0 - 9.5, 10.0 - 10.4"), so they become "|".
     * Bounds listed that way are read as the branches they form in version order, so
     * ">=8.0, <8.75, <6.20.42, >=7.0, <7.30" gives "<6.20.42|>=7.0,<7.30|>=8.0,<8.75".
     * Upper bounds get a "-stable" suffix ("<3.10.0" gives "<3.10.0-stable"), as "<3.10.0" excludes
     * the pre-releases of 3.10.0 in Composer but not in semver, which GitHub ranges follow.
     */
    public static function normalizeVersionRange(string $range, ?string $patchedVersion): string
    {
        return self::includePreReleases(self::normalizeBounds($range, $patchedVersion));
    }

    private static function normalizeBounds(string $range, ?string $patchedVersion): string
    {
        $range = Preg::replace('{\s*(?:&&|\band\b)\s*}i', ' ', $range);
        $range = trim(Preg::replace('{\s+}', ' ', $range));
        $range = Preg::replace('{([<>=!^~]+) }', '$1', $range);
        $range = Preg::replace('{(?<![<>=!])=([<>])(?![<>=])}', '$1=', $range);
        $range = Preg::replace('{ ?(\|\||[,|]) ?}', '$1', $range);
        $range = Preg::replace('{(?<![\w.<>=!^~-])(v?\d+(?:\.\d+)*) ?- ?(v?\d+(?:\.\d+)+)(?![\w.-])}', '$1 - $2', $range);
        $range = implode('|', array_map(self::joinBranches(...), explode('|', $range)));
        if (null === $patchedVersion || !Preg::isMatchStrictGroups('{^>=?([^,|<>=!\s]+)$}', $range, $match)) {
            return $range;
        }

        $parser = new VersionParser();
        try {
            $lowerBound = $parser->normalize($match[1]);
            $patched = [];
            foreach (explode(',', $patchedVersion) as $version) {
                if ('' !== $version = trim($version)) {
                    $patched[] = [$parser->normalize($version), $version];
                }
            }
        } catch (\UnexpectedValueException) {
            return $range;
        }
        if ([] === $patched) {
            return $range;
        }
        usort($patched, static fn (array $a, array $b): int => version_compare($a[0], $b[0]));

        $ranges = [];
        $previous = null;
        foreach ($patched as [$normalized, $version]) {
            if ($normalized === $previous) {
                continue;
            }
            // the next branch starts at the following minor, which only makes sense for stable x.y.z versions
            if (\count($patched) > 1 && !Preg::isMatch('{^\d+\.\d+\.\d+\.\d+$}', $normalized)) {
                return $range;
            }
            if (null !== $previous) {
                [$major, $minor] = explode('.', $previous);
                $lowerBound = $major.'.'.((int) $minor + 1).'.0-dev';
            }
            if (!Comparator::greaterThan($normalized, $lowerBound)) {
                return $range;
            }
            $ranges[] = (null === $previous ? $range : '>='.$lowerBound).',<'.$version;
            $previous = $normalized;
        }

        return implode('|', $ranges);
    }

    /**
     * @return list<string> the non-blank comma-separated versions
     */
    public static function splitPatchedVersions(?string $patchedVersions): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $patchedVersions ?? '')), static fn (string $version) => '' !== $version));
    }

    /**
     * Upper bounds include the pre-releases of their version, as in semver: "<3.0.0" becomes "<3.0.0-stable"
     */
    private static function includePreReleases(string $range): string
    {
        return Preg::replace('{(?<![<>=!])<(v?\d+(?:\.\d+)*)(?![\w.+-])}', '<$1-stable', $range);
    }

    private static function joinBranches(string $range): string
    {
        if (!str_contains($range, ',')) {
            return $range;
        }

        try {
            $intervals = Intervals::get(new VersionParser()->parseConstraints($range));
        } catch (\UnexpectedValueException) {
            return $range;
        }

        if ([] === $intervals['numeric'] && [] === $intervals['branches']['names'] && !$intervals['branches']['exclude']) {
            return self::splitBranchList($range);
        }

        return $range;
    }

    private static function splitBranchList(string $range): string
    {
        $alternatives = str_replace(',', '|', $range);
        $parser = new VersionParser();
        $bounds = $exact = $excluded = [];
        try {
            foreach (explode(',', $range) as $constraint) {
                if (Preg::isMatchStrictGroups('{^([<>])=?(.+)$}', $constraint, $match)) {
                    $bounds[] = ['upper' => '<' === $match[1], 'version' => $parser->normalize($match[2]), 'constraint' => $constraint];
                } elseif (str_starts_with($constraint, '!=')) {
                    $excluded[] = $constraint;
                } elseif (Preg::isMatch('{^v?\d+(?:\.\d+)*(?:-[\w.]+)?$}', $constraint)) {
                    $exact[] = ['version' => $parser->normalize($constraint), 'constraint' => $constraint];
                } else {
                    return $alternatives;
                }
            }
        } catch (\UnexpectedValueException) {
            return $alternatives;
        }

        // Sorted by version, the bounds of disjoint branches alternate: an optional leading upper bound,
        // lower/upper pairs, then an optional trailing lower bound, whichever order the advisory lists them in
        usort($bounds, static fn (array $a, array $b): int => version_compare($a['version'], $b['version']) ?: $b['upper'] <=> $a['upper']);
        $branches = [];
        for ($i = 0, $count = \count($bounds); $i < $count; ++$i) {
            $bound = $bounds[$i];
            if ($bound['upper']) {
                if (0 !== $i) {
                    return $alternatives;
                }
                // a leading upper bound starts below every version
                $bound['version'] = '';
            } elseif (isset($bounds[$i + 1])) {
                if (!$bounds[$i + 1]['upper']) {
                    return $alternatives;
                }
                $bound['constraint'] .= ','.$bounds[++$i]['constraint'];
            }
            $branches[] = $bound;
        }

        foreach ($excluded as $exclusion) {
            $version = $parser->parseConstraints(substr($exclusion, 2));
            foreach ($branches as $index => $branch) {
                if ($parser->parseConstraints($branch['constraint'])->matches($version)) {
                    $branches[$index]['constraint'] .= ','.$exclusion;
                }
            }
        }

        $branches = array_merge($branches, $exact);
        usort($branches, static fn (array $a, array $b): int => version_compare($a['version'], $b['version']));

        return implode('|', array_column($branches, 'constraint'));
    }

    /**
     * @param list<string> $fallbackGhTokens
     */
    public function __construct(
        #[Autowire(service: 'http_client')]
        private readonly HttpClientInterface&ResetInterface $httpClient,
        private LoggerInterface $logger,
        private ProviderManager $providerManager,
        private array $fallbackGhTokens,
        private ManagerRegistry $doctrine,
    ) {
    }

    public function getAdvisories(ConsoleIO $io): ?RemoteSecurityAdvisoryCollection
    {
        /** @var array<string, array<string, RemoteSecurityAdvisory>> $advisoryMap */
        $advisoryMap = [];
        /** @var array<string, array<string, list<string>>> $fixedVersions package => remote id => patched versions of all its ranges */
        $fixedVersions = [];
        /** @var array<string, array<string, string>> $foundPackageCves package => cve => remote id of the advisory kept for it */
        $foundPackageCves = [];
        /** @var array<string, array<string, true>> $withdrawnAdvisories */
        $withdrawnAdvisories = [];
        $hasNextPage = true;
        $after = '';

        while ($hasNextPage) {
            $headers = [];
            if (\count($this->fallbackGhTokens) > 0) {
                $fallbackUser = $this->doctrine->getRepository(User::class)->findOneBy(['usernameCanonical' => $this->fallbackGhTokens[random_int(0, \count($this->fallbackGhTokens) - 1)]]);
                if (null !== $fallbackUser?->getGithubToken()) {
                    $headers = ['Authorization' => 'token '.$fallbackUser->getGithubToken()];
                }
            }

            $retries = 3;
            do {
                try {
                    $response = $this->httpClient->request('POST', 'https://api.github.com/graphql', [
                        'headers' => $headers,
                        'json' => ['query' => $this->getQuery($after)],
                    ]);
                    $data = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
                    $data = $data['data'];
                    break;
                } catch (\RuntimeException $e) {
                    if ($retries === 0) {
                        $this->logger->error('Failed to fetch GitHub advisories, aborting.', [
                            'exception' => $e,
                        ]);

                        return null;
                    }

                    $this->logger->debug('Failed to fetch GitHub advisories, retrying', [
                        'exception' => $e,
                    ]);
                    sleep(1);
                    $this->httpClient->reset();
                }
            } while ($retries-- > 0);

            \assert(isset($data));

            foreach ($data['securityVulnerabilities']['nodes'] as $node) {
                $remoteId = null;
                $cve = null;
                $aliases = [];

                foreach ($node['advisory']['identifiers'] as $identifier) {
                    if ('GHSA' === $identifier['type']) {
                        $remoteId = $identifier['value'];
                        $aliases[] = $identifier['value'];
                        continue;
                    }
                    if ('CVE' === $identifier['type']) {
                        $cve = $identifier['value'];
                        $aliases[] = $identifier['value'];
                    }
                }
                if (null === $remoteId) {
                    continue;
                }

                if (\in_array($cve, self::IGNORE_CVES, true)) {
                    continue;
                }

                $packageName = strtolower($node['package']['name']);

                // Record advisories withdrawn at the source so existing DB entries can be removed.
                // These are kept out of $advisoryMap and $foundPackageCves so a live advisory for
                // the same CVE is not suppressed by a withdrawn one.
                if (isset($node['advisory']['withdrawnAt'])) {
                    $withdrawnAdvisories[$packageName][$remoteId] = true;
                    continue;
                }

                $patchedVersion = $node['firstPatchedVersion']['identifier'] ?? null;
                $versionRange = self::normalizeVersionRange($node['vulnerableVersionRange'], $patchedVersion);

                if (isset($advisoryMap[$packageName][$remoteId])) {
                    $advisoryMap[$packageName][$remoteId] = $advisoryMap[$packageName][$remoteId]->withAddedAffectedVersion($versionRange);
                    array_push($fixedVersions[$packageName][$remoteId], ...self::splitPatchedVersions($patchedVersion));
                    continue;
                }

                // GitHub can have multiple advisories per CVE and package, keep the first and record the
                // others as aliases so FriendsOfPHP advisories referencing them still get linked
                if ($cve !== null) {
                    if (isset($foundPackageCves[$packageName][$cve])) {
                        $keptId = $foundPackageCves[$packageName][$cve];
                        $advisoryMap[$packageName][$keptId] = $advisoryMap[$packageName][$keptId]->withAddedAlias($remoteId);
                        continue;
                    }

                    $foundPackageCves[$packageName][$cve] = $remoteId;
                }

                $references = [];
                foreach ($node['advisory']['references'] as $reference) {
                    if (isset($reference['url'])) {
                        $references[] = $reference['url'];
                    }
                }

                $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ISO8601, $node['advisory']['publishedAt']);
                if ($date === false) {
                    throw new \InvalidArgumentException('Invalid date format returned from GitHub');
                }

                $fixedVersions[$packageName][$remoteId] = self::splitPatchedVersions($patchedVersion);
                $advisoryMap[$packageName][$remoteId] = new RemoteSecurityAdvisory(
                    $remoteId,
                    $node['advisory']['summary'],
                    $packageName,
                    $versionRange,
                    $node['advisory']['permalink'],
                    $cve,
                    $date,
                    $this->providerManager->packageExists($packageName) ? SecurityAdvisory::PACKAGIST_ORG : null,
                    $references,
                    self::SOURCE_NAME,
                    Severity::fromGitHub($node['advisory']['severity']),
                    $aliases,
                );
            }

            $hasNextPage = $data['securityVulnerabilities']['pageInfo']['hasNextPage'];
            $after = $data['securityVulnerabilities']['pageInfo']['endCursor'];
        }

        $advisories = [];
        foreach ($advisoryMap as $packageName => $packageAdvisories) {
            foreach ($packageAdvisories as $remoteId => $packageAdvisory) {
                $advisories[] = $packageAdvisory->withFixedVersions($fixedVersions[$packageName][$remoteId]);
            }
        }

        // A remote id that is both withdrawn and live in the same run (e.g. withdrawn on one node
        // but present on another) must be treated as live, so do not flag it for removal.
        foreach ($withdrawnAdvisories as $packageName => $remoteIds) {
            foreach (array_keys($remoteIds) as $remoteId) {
                if (isset($advisoryMap[$packageName][$remoteId])) {
                    unset($withdrawnAdvisories[$packageName][$remoteId]);
                }
            }
            if (\count($withdrawnAdvisories[$packageName]) === 0) {
                unset($withdrawnAdvisories[$packageName]);
            }
        }

        return new RemoteSecurityAdvisoryCollection($advisories, $withdrawnAdvisories);
    }

    private function getQuery(string $after = ''): string
    {
        if ('' !== $after) {
            $after = \sprintf(',after:"%s"', $after);
        }

        $query = <<<QUERY
            query {
              securityVulnerabilities(ecosystem:COMPOSER,first:100%s) {
                nodes {
                  advisory {
                    summary,
                    permalink,
                    publishedAt,
                    withdrawnAt,
                    severity,
                    identifiers {
                      type,
                      value
                    },
                    references {
                      url
                    }
                  },
                  vulnerableVersionRange,
                  firstPatchedVersion {
                    identifier
                  },
                  package {
                    name
                  }
                },
                pageInfo {
                  hasNextPage,
                  endCursor
                }
              }
            }
            QUERY;

        return Preg::replace('/[ \t\n]+/', '', \sprintf($query, $after));
    }
}
