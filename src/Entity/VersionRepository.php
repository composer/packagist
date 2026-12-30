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

use App\Audit\VersionDeletionReason;
use App\Model\VersionIdCache;
use App\Service\Scheduler;
use Composer\Package\Version\VersionParser;
use Composer\Pcre\Preg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 *
 * @extends ServiceEntityRepository<Version>
 *
 * @phpstan-import-type VersionArray from Version
 */
class VersionRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private Client $redisCache,
        private VersionIdCache $versionIdCache,
        private readonly Security $security,
        private readonly Scheduler $scheduler,
    ) {
        parent::__construct($registry, Version::class);
    }

    // make protected method public to allow usage in Package class
    public function getEntityManager(): EntityManagerInterface
    {
        return parent::getEntityManager();
    }

    public function remove(Version $version, bool $createAuditRecord = true, bool $allowStable = false): void
    {
        // Stable versions are immutable & permanent: their (package, version) slot must never be
        // freed, or a later crawl could recreate it with different content and break the immutability
        // guarantee that Composer lock-pinning, mirrors and scanners rely on. Pull a stable release
        // with softDelete() instead. allowStable is only for whole-package deletion, where the entire
        // package (and all its slots) is being removed.
        if (!$allowStable && !$version->isDevelopment()) {
            throw new \LogicException(\sprintf(
                'Refusing to hard-delete stable version %s %s: stable releases are immutable; use softDelete().',
                $version->getName(),
                $version->getVersion()
            ));
        }

        $em = $this->getEntityManager();
        $package = $version->getPackage();
        $versions = $package->getVersions();
        // keep a loaded collection consistent, without hydrating every version just to drop one
        if (!$versions instanceof AbstractLazyCollection || $versions->isInitialized()) {
            $versions->removeElement($version);
        }
        $package->setUpdatedAt(new \DateTimeImmutable());
        // A soft-deleted row was already excluded from the metadata, so hard-deleting it changes
        // nothing. Worth skipping: the dominant caller is Updater's prune loop purging dev rows a day
        // after soft-deleting them, i.e. routine branch churn.
        if (!$version->isSoftDeleted()) {
            $package->markForDump();
        }
        $em->persist($package);

        $this->versionIdCache->deleteVersion($package, $version);

        $em->getConnection()->executeQuery('DELETE FROM version_tag WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_suggest WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_conflict WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_replace WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_provide WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_require_dev WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM link_require WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM version_dist WHERE version_id=:id', ['id' => $version->getId()]);
        $em->getConnection()->executeQuery('DELETE FROM download WHERE id=:id AND type = :type', ['id' => $version->getId(), 'type' => Download::TYPE_VERSION]);
        $em->getConnection()->executeQuery('DELETE FROM php_stat WHERE version=:version AND depth = :depth AND package_id=:packageId', ['version' => $version->getId(), 'depth' => PhpStat::DEPTH_EXACT, 'packageId' => $version->getPackage()->getId()]);

        $em->remove($version);

        if ($createAuditRecord) {
            $user = $this->security->getUser();
            $record = AuditRecord::versionDeleted($version, $user instanceof User ? $user : null);
            $em->persist($record);
        }
    }

    /**
     * Finds the dev version tracking a VCS branch, named the way Composer's VcsRepository names it
     */
    public function findForBranch(Package $package, string $branch): ?Version
    {
        $normalizedVersion = new VersionParser()->normalizeBranch($branch);
        if (str_starts_with($normalizedVersion, 'dev-') || VersionParser::DEFAULT_BRANCH_ALIAS === $normalizedVersion) {
            $prettyVersion = 'dev-'.str_replace('#', '+', $branch);
            $normalizedVersion = str_replace('#', '+', $normalizedVersion);
        } else {
            $prettyVersion = (str_starts_with($branch, 'v') ? 'v' : '').Preg::replace('{(\.9{7})+}', '.x', $normalizedVersion);
        }

        $version = $this->findOneBy(['package' => $package, 'normalizedVersion' => $normalizedVersion, 'development' => true]);

        // the unique index compares case-insensitively, so `Release` would find the row of a live `release` branch
        return null !== $version && $version->getVersion() === $prettyVersion ? $version : null;
    }

    /**
     * Soft-delete a version with a reason. On a first soft-delete this schedules a fresh Updater run
     * so dependents/suggesters and the V2 dump get recomputed without the version (frozen packages
     * only get marked for dump). Changing the reason on an already soft-deleted version only
     * restamps and audits it; the audit log keeps the detailed timeline.
     */
    public function softDelete(Version $version, VersionDeletionReason $reason, ?string $reasonText, ?string $internalReasonText, ?User $actor): void
    {
        $em = $this->getEntityManager();
        $wasSoftDeleted = $version->isSoftDeleted();

        $version->setSoftDeletedAt(new \DateTimeImmutable());
        $version->setDeletionReason($reason);
        $version->setDeletionReasonText($reasonText);
        $version->setInternalDeletionReasonText($internalReasonText);
        $em->persist($version);

        $em->persist(AuditRecord::versionSoftDeleted($version, $reason, $reasonText, $internalReasonText, $actor));

        // Dumps and dependent/suggester data key off isSoftDeleted() only, never the reason, so a
        // reason change on an already-deleted row has nothing to recompute, and no bytes change.
        if ($wasSoftDeleted) {
            return;
        }

        // Mark directly rather than leaning on the scheduled job: pulling a version is the security
        // path, and the job's force_dump only lands if the crawl succeeds, so a repository that 404s
        // would leave the pulled version published indefinitely. The dumper excludes soft-deleted
        // versions by itself, so there is nothing to wait for.
        $version->getPackage()->markForDump();

        if (!$version->getPackage()->isFrozen()) {
            // still schedule the crawl so dependents/suggesters get recomputed without this version
            $this->scheduler->scheduleUpdate($version->getPackage(), 'version_soft_delete', forceDump: true);
        } else {
            // The mark above replaces the crawledAt bump this used to do, which also means no search
            // reindex (getStalePackagesForIndexing() keys off indexedAt <= crawledAt). Fine, as the
            // search document is package-level and unaffected by pulling one version.
            $this->getEntityManager()->persist($version->getPackage());
        }
    }

    /**
     * Clear a soft-delete marking. Schedules a fresh Updater run for the same reasons as softDelete().
     */
    public function recover(Version $version, ?User $actor): void
    {
        $previousReason = $version->getDeletionReason() ?? VersionDeletionReason::AutoDeletedMissing;

        $em = $this->getEntityManager();
        $version->setSoftDeletedAt(null);
        $version->setDeletionReason(null);
        $version->setDeletionReasonText(null);
        $version->setInternalDeletionReasonText(null);
        $em->persist($version);

        $em->persist(AuditRecord::versionRecovered($version, $previousReason, $actor));

        // marked directly for the same reason as softDelete(): the re-dump must not depend on a
        // successful crawl, or on the job surviving Scheduler dedup
        $version->getPackage()->markForDump();
        $this->scheduler->scheduleUpdate($version->getPackage(), 'version_recover', forceDump: true);
    }

    /**
     * @param Version[] $versions
     *
     * @return Version[]
     */
    public function refreshVersions(array $versions): array
    {
        $versionIds = [];
        foreach ($versions as $version) {
            $versionIds[] = $version->getId();
        }

        $refreshedVersions = $this->findBy(['id' => $versionIds]);
        $versionsById = [];
        foreach ($refreshedVersions as $version) {
            $versionsById[$version->getId()] = $version;
        }

        $refreshedVersions = [];
        foreach ($versions as $version) {
            $refreshedVersions[] = $versionsById[$version->getId()];
        }

        return $refreshedVersions;
    }

    /**
     * @param Version[]   $versions
     * @param VersionData $versionData
     *
     * @return array<string, VersionArray>
     */
    public function detachToArray(array $versions, array $versionData, bool $serializeForApi = false): array
    {
        $res = [];
        $em = $this->getEntityManager();
        foreach ($versions as $version) {
            $res[$version->getVersion()] = $version->toArray($versionData, $serializeForApi);
        }

        return $res;
    }

    /**
     * @param int[] $versionIds
     *
     * @return VersionData
     */
    public function getVersionData(array $versionIds): array
    {
        $links = [
            'require' => 'link_require',
            'devRequire' => 'link_require_dev',
            'suggest' => 'link_suggest',
            'conflict' => 'link_conflict',
            'provide' => 'link_provide',
            'replace' => 'link_replace',
        ];

        $result = [];
        foreach ($versionIds as $id) {
            $result[$id] = [
                'require' => [],
                'devRequire' => [],
                'suggest' => [],
                'conflict' => [],
                'provide' => [],
                'replace' => [],
                'tags' => [],
            ];
        }

        // row order becomes the JSON key order of the dumped metadata, so it must not be left to the query plan
        foreach ($links as $link => $table) {
            $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
                'SELECT version_id, packageName name, packageVersion version FROM '.$table.' WHERE version_id IN (:ids) ORDER BY id',
                ['ids' => $versionIds],
                ['ids' => ArrayParameterType::INTEGER]
            );
            foreach ($rows as $row) {
                \assert(isset($result[$row['version_id']]));
                $result[$row['version_id']][$link][] = $row;
            }
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT vt.version_id, name FROM tag t JOIN version_tag vt ON vt.tag_id = t.id WHERE vt.version_id IN (:ids) ORDER BY vt.tag_id',
            ['ids' => $versionIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        foreach ($rows as $row) {
            $versionId = $row['version_id'];
            \assert(isset($result[$versionId]));
            $result[$versionId]['tags'][] = $row['name'];
        }

        return $result;
    }

    /**
     * Everything the version list needs, and nothing else. Skips the ten JSON and three TEXT
     * columns a full Version carries, which is the whole cost of the package page for packages
     * with thousands of versions.
     *
     * @return list<VersionListItem>
     */
    public function getVersionListForPackage(Package $package): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, version, normalizedVersion, development, defaultBranch, releasedAt, extra, softDeletedAt, deletionReason, deletionReasonText, internalDeletionReasonText, lastBlockedReference FROM package_version WHERE package_id = :id',
            ['id' => $package->getId()]
        );

        $versions = [];
        foreach ($rows as $row) {
            $extra = json_decode((string) $row['extra'], true);
            $versions[] = new VersionListItem(
                (int) $row['id'],
                $package,
                (string) $row['version'],
                (string) $row['normalizedVersion'],
                (bool) $row['development'],
                (bool) $row['defaultBranch'],
                $row['releasedAt'] !== null ? new \DateTimeImmutable((string) $row['releasedAt']) : null,
                \is_array($extra) ? $extra : [],
                $row['softDeletedAt'] !== null ? new \DateTimeImmutable((string) $row['softDeletedAt']) : null,
                $row['deletionReason'] !== null ? VersionDeletionReason::from((string) $row['deletionReason']) : null,
                $row['deletionReasonText'] !== null ? (string) $row['deletionReasonText'] : null,
                $row['internalDeletionReasonText'] !== null ? (string) $row['internalDeletionReasonText'] : null,
                $row['lastBlockedReference'] !== null ? (string) $row['lastBlockedReference'] : null,
            );
        }

        return $versions;
    }

    /**
     * @return ExistingVersionsForUpdate
     */
    public function getVersionMetadataForUpdate(Package $package): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT id, version, normalizedVersion, development, source, dist, softDeletedAt, deletionReason, lastBlockedReference, defaultBranch FROM package_version v WHERE v.package_id = :id',
            ['id' => $package->getId()]
        );

        $versions = [];
        foreach ($rows as $row) {
            if ($row['source']) {
                $row['source'] = json_decode($row['source'], true);
            }
            if ($row['dist']) {
                $row['dist'] = json_decode($row['dist'], true);
            }
            $versions[strtolower($row['normalizedVersion'])] = $row;
        }

        return $versions;
    }

    /**
     * @throws NoResultException
     */
    public function getFullVersion(int $versionId): Version
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('v', 't')
            ->from('App\Entity\Version', 'v')
            ->leftJoin('v.tags', 't')
            ->where('v.id = :id')
            ->setParameter('id', $versionId);

        return $qb->getQuery()->getSingleResult();
    }

    /**
     * Returns the latest versions released
     *
     * @param string $vendor  optional vendor filter
     * @param string $package optional vendor/package filter
     */
    public function getQueryBuilderForLatestVersionWithPackage(?string $vendor = null, ?string $package = null, bool $onlyPieExtensions = false): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('v')
            ->from('App\Entity\Version', 'v')
            ->where('v.development = false')
            ->andWhere('v.releasedAt <= ?0')
            ->orderBy('v.releasedAt', \SortDirection::Descending);
        self::onlyInstallable($qb);
        $qb->setParameter(0, date('Y-m-d H:i:s'));

        if ($onlyPieExtensions) {
            $qb->andWhere("(v.type = 'php-ext' OR v.type = 'php-ext-zend')");
        }

        if ($vendor || $package) {
            $qb->innerJoin('v.package', 'p')
                ->addSelect('p');
        }

        if ($vendor) {
            $qb->andWhere('p.vendor = ?1');
            $qb->setParameter(1, $vendor);
        } elseif ($package) {
            $qb->andWhere('p.name = ?1')
                ->setParameter(1, $package);
        }

        self::withoutSuppressedPackages($qb);

        return $qb;
    }

    /**
     * The query counterpart of Version::isInstallable(): leaves out soft-deleted versions, which were
     * pulled by a maintainer or an admin, or are gone upstream.
     */
    private static function onlyInstallable(QueryBuilder $qb, string $alias = 'v'): QueryBuilder
    {
        return $qb->andWhere($alias.'.softDeletedAt IS NULL');
    }

    /**
     * A counting subquery because it stays a primary key lookup per version: MySQL turns NOT EXISTS into a
     * scan of the whole package table on the global feeds.
     */
    private static function withoutSuppressedPackages(QueryBuilder $qb, string $alias = 'v'): QueryBuilder
    {
        return $qb
            ->andWhere('(SELECT COUNT(suppressedPackage.id) FROM App\Entity\Package suppressedPackage WHERE suppressedPackage.id = '.$alias.'.package AND suppressedPackage.frozen IN (:suppressed)) = 0')
            ->setParameter('suppressed', PackageFreezeReason::suppressingCases());
    }

    /**
     * @return array<array{name: string, version: string, description: string|null}>
     */
    public function getLatestReleases(int $count = 10): array
    {
        if ($cached = $this->redisCache->get('new_releases')) {
            return json_decode($cached, true, flags: \JSON_THROW_ON_ERROR);
        }

        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('v.name, v.version, v.description')
            ->from('App\Entity\Version', 'v')
            ->where('v.development = false')
            ->andWhere('v.releasedAt < :now')
            ->orderBy('v.releasedAt', \SortDirection::Descending)
            ->setMaxResults($count)
            ->setParameter('now', date('Y-m-d H:i:s'));
        self::onlyInstallable($qb);
        self::withoutSuppressedPackages($qb);

        $res = $qb->getQuery()->getResult();
        $this->redisCache->setex('new_releases', 600, json_encode($res, \JSON_THROW_ON_ERROR));

        return $res;
    }

    public function getTotal(): int
    {
        // it seems the GROUP BY 1=1 helps mysql figure out a faster way to get the count by using another index
        $sql = 'SELECT COUNT(*) count FROM `package_version` GROUP BY 1=1';

        $stmt = $this->getEntityManager()->getConnection()
            ->executeCacheQuery(
                $sql,
                [],
                [],
                new QueryCacheProfile(86400, 'total_package_versions', $this->getEntityManager()->getConfiguration()->getResultCache())
            );
        $result = $stmt->fetchAllAssociative();
        $stmt->free();

        return (int) ($result[0]['count'] ?? 0);
    }

    /**
     * @return array<int<0, max>, array{count: int, year: int|null, month: int|null}>
     */
    public function getCountByYearMonth(): array
    {
        $sql = 'SELECT COUNT(*) count, YEAR(releasedAt) year, MONTH(releasedAt) month FROM `package_version` GROUP BY year, month';

        $stmt = $this->getEntityManager()->getConnection()
            ->executeCacheQuery(
                $sql,
                [],
                [],
                new QueryCacheProfile(3600, 'package_versions_count_by_year_month', $this->getEntityManager()->getConfiguration()->getResultCache())
            );
        $result = $stmt->fetchAllAssociative();
        $stmt->free();

        return $result;
    }
}
