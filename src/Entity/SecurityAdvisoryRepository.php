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

namespace App\Entity;

use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client;

/**
 * @extends ServiceEntityRepository<SecurityAdvisory>
 */
class SecurityAdvisoryRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private Client $redisCache,
    ) {
        parent::__construct($registry, SecurityAdvisory::class);
    }

    /**
     * The repository advisories with the given GHSA ids, plus every advisory of the given packages for the
     * resolver to match against
     *
     * @param string[] $packageNames
     * @param string[] $ghsaIds
     *
     * @return SecurityAdvisory[]
     */
    public function getRepositoryAdvisoriesWithSources(array $packageNames, array $ghsaIds): array
    {
        if (\count($packageNames) === 0 && \count($ghsaIds) === 0) {
            return [];
        }

        $qb = $this
            ->createQueryBuilder('a')
            ->addSelect('s')
            ->innerJoin('a.sources', 's')
            ->innerJoin('a.sources', 'query');

        if (\count($ghsaIds) > 0) {
            $qb->orWhere('query.source = :source AND query.remoteId IN (:ghsaIds)')
                ->setParameter('source', GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME)
                ->setParameter('ghsaIds', $ghsaIds, ArrayParameterType::STRING);
        }
        if (\count($packageNames) > 0) {
            $qb->orWhere('a.packageName IN (:packageNames)')
                ->setParameter('packageNames', $packageNames, ArrayParameterType::STRING);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param string[] $packageNames
     *
     * @return SecurityAdvisory[]
     */
    public function getPackageAdvisoriesWithSources(array $packageNames, string $sourceName): array
    {
        if (\count($packageNames) === 0) {
            return [];
        }

        $advisories = $this
            ->createQueryBuilder('a')
            ->addSelect('s')
            ->innerJoin('a.sources', 's')
            ->innerJoin('a.sources', 'query')
            ->where('query.source = :source OR a.packageName IN (:packageNames)')
            ->setParameter('packageNames', $packageNames, ArrayParameterType::STRING)
            ->setParameter('source', $sourceName)
            ->getQuery()
            ->getResult();

        if ($sourceName !== FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME || \count($advisories) > 0) {
            return $advisories;
        }

        // FriendsOfPHP advisories were not migrated yet
        // Remove this once everything is set up
        $allAdvisories = $this->getAllWithSources();
        foreach ($allAdvisories as $advisory) {
            $advisory->setupSource();
        }

        $this->getEntityManager()->flush();

        return $this->getPackageAdvisoriesWithSources($packageNames, $sourceName);
    }

    /**
     * @return SecurityAdvisory[]
     */
    private function getAllWithSources(): array
    {
        return $this
            ->createQueryBuilder('a')
            ->addSelect('s')
            ->leftJoin('a.sources', 's')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<SecurityAdvisory>
     */
    public function findByGitHubAdvisoryId(string $ghsaId): array
    {
        return $this
            ->createQueryBuilder('a')
            ->addSelect('s')
            ->innerJoin('a.sources', 's')
            ->innerJoin('a.sources', 'query')
            ->where('query.remoteId = :id')
            ->andWhere('query.source IN (:github)')
            ->setParameter('id', $ghsaId)
            ->setParameter('github', [GitHubSecurityAdvisoriesSource::SOURCE_NAME, GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME], ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<SecurityAdvisory>
     */
    public function findByPackageName(string $packageName): array
    {
        return $this
            ->createQueryBuilder('a')
            ->addSelect('s')
            ->leftJoin('a.sources', 's')
            ->where('a.packageName = :packageName')
            ->orderBy('a.reportedAt', \SortDirection::Descending)
            ->setParameter('packageName', $packageName)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, array{advisoryId: string, packageName: string, remoteId: string, title: string, link: string|null, cve: string|null, affectedVersions: string, sources: array<array{name: string, remoteId: string}>, reportedAt: string, composerRepository: string|null}>
     */
    public function getPackageSecurityAdvisories(string $name): array
    {
        return $this->searchSecurityAdvisories([$name], 0)[$name] ?? [];
    }

    /**
     * @param string[] $packageNames
     *
     * @return array<string, array<string, array{advisoryId: string, packageName: string, remoteId: string, title: string, link: string|null, cve: string|null, affectedVersions: string, sources: array<array{name: string, remoteId: string}>, reportedAt: string, composerRepository: string|null}>> An array of packageName => advisoryId => advisory-data
     */
    public function searchSecurityAdvisories(array $packageNames, int $updatedSince): array
    {
        $packageNames = array_values(array_unique($packageNames));
        $filterByNames = \count($packageNames) > 0;
        $useCache = $filterByNames;
        $advisories = [];

        // optimize the search by package name as this is massively used by Composer
        if ($useCache) {
            $redisKeys = array_map(static fn ($pkg) => 'sec-adv:'.$pkg, $packageNames);
            $advisoryCache = $this->redisCache->mget($redisKeys);
            foreach ($packageNames as $index => $name) {
                if (isset($advisoryCache[$index])) {
                    unset($packageNames[$index]);

                    // cache as false means the name does not have any advisories
                    if ($advisoryCache[$index] !== 'false') {
                        $advisories[$name] = json_decode($advisoryCache[$index], true, flags: \JSON_THROW_ON_ERROR);
                    }
                }
            }

            // check if we still need to query SQL
            $filterByNames = \count($packageNames) > 0;
        }

        if (!$useCache || $filterByNames) {
            $sql = 'SELECT s.packagistAdvisoryId as advisoryId, s.packageName, s.remoteId, s.title, s.link, s.cve, s.affectedVersions, s.source, s.reportedAt, s.composerRepository, sa.source sourceSource, sa.remoteId sourceRemoteId, s.severity
                FROM security_advisory s
                INNER JOIN security_advisory_source sa ON sa.securityAdvisory_id=s.id
                WHERE s.updatedAt >= :updatedSince AND s.blockedReason IS NULL '
                .($filterByNames ? ' AND s.packageName IN (:packageNames)' : '')
                .' ORDER BY '.($filterByNames ? 's.reportedAt DESC, ' : '').'s.id DESC';

            $params = ['updatedSince' => date('Y-m-d H:i:s', $filterByNames ? 0 : $updatedSince)];
            $types = [];
            if ($filterByNames) {
                $params['packageNames'] = $packageNames;
                $types['packageNames'] = ArrayParameterType::STRING;
            }

            $result = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params, $types);
            foreach ($result as $advisory) {
                $source = [
                    'name' => $advisory['sourceSource'],
                    'remoteId' => $advisory['sourceRemoteId'],
                ];
                unset($advisory['sourceSource'], $advisory['sourceRemoteId']);
                if (!isset($advisories[$advisory['packageName']][$advisory['advisoryId']])) {
                    $advisory['sources'] = [];
                    $advisories[$advisory['packageName']][$advisory['advisoryId']] = $advisory;
                }

                $advisories[$advisory['packageName']][$advisory['advisoryId']]['sources'][] = $source;
            }

            if ($useCache) {
                $cacheData = [];
                foreach ($packageNames as $name) {
                    // Cache for 7 days with a random 1-hour variance, the cache is busted by SecurityAdvisoryUpdateListener when advisories change
                    $this->redisCache->setex('sec-adv:'.$name, 604800 + random_int(0, 3600), isset($advisories[$name]) ? json_encode($advisories[$name], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : 'false');
                }
            }
        }

        return $advisories;
    }

    /**
     * @return array<string, array<string, string>> Package name => advisory ID => affected versions
     */
    public function getAdvisorySummary(): array
    {
        $rows = $this->getEntityManager()->getConnection()->iterateAssociative(
            'SELECT packageName, packagistAdvisoryId, affectedVersions
             FROM security_advisory
             WHERE blockedReason IS NULL
             ORDER BY id DESC'
        );

        $summary = [];
        foreach ($rows as $row) {
            $summary[$row['packageName']][$row['packagistAdvisoryId']] = $row['affectedVersions'];
        }

        return $summary;
    }

    /**
     * @param string[] $packageNames
     *
     * @return array<string, array<array{advisoryId: string, affectedVersions: string}>>
     */
    public function getAdvisoryIdsAndVersions(array $packageNames): array
    {
        $filterByNames = \count($packageNames) > 0;

        $sql = 'SELECT s.packagistAdvisoryId as advisoryId, s.packageName, s.affectedVersions
            FROM security_advisory s
            WHERE s.packageName IN (:packageNames) AND s.blockedReason IS NULL
            ORDER BY s.id DESC';

        $params['packageNames'] = $packageNames;
        $types['packageNames'] = ArrayParameterType::STRING;

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            $sql,
            ['packageNames' => $packageNames],
            ['packageNames' => ArrayParameterType::STRING]
        );

        $results = [];
        foreach ($rows as $row) {
            $results[$row['packageName']][] = ['advisoryId' => $row['advisoryId'], 'affectedVersions' => $row['affectedVersions']];
        }

        return $results;
    }
}
