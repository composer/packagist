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

namespace App\Service;

use App\Entity\Job;
use App\Entity\Package;
use App\FilterList\FilterLists;
use App\FilterList\FilterSources;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client as RedisClient;

class Scheduler
{
    use DoctrineTrait;

    public function __construct(
        private RedisClient $redis,
        private ManagerRegistry $doctrine,
    ) {
    }

    /**
     * @param int $retry how many times this update was already retried after temporary failures
     *
     * @return Job<PackageUpdateJob>
     */
    public function scheduleUpdate(Package|int $packageOrId, string $source, bool $updateSourceDistUrl = false, bool $deleteBefore = false, ?\DateTimeImmutable $executeAfter = null, bool $forceDump = false, int $retry = 0): Job
    {
        if ($packageOrId instanceof Package) {
            $packageOrId = $packageOrId->getId();
        }

        $pendingJobId = $this->getPendingUpdateJob($packageOrId, $updateSourceDistUrl, $deleteBefore, $forceDump);
        if ($pendingJobId && ($pendingJob = $this->getEM()->getRepository(Job::class)->findOneBy(['id' => $pendingJobId])) !== null) {
            // pending job will execute before the one we are trying to schedule so skip scheduling
            if (
                (!$pendingJob->getExecuteAfter() && $executeAfter)
                || ($pendingJob->getExecuteAfter() && $executeAfter && $pendingJob->getExecuteAfter() < $executeAfter)
            ) {
                return $pendingJob;
            }

            // neither job has executeAfter, so the pending one is equivalent to the one we are trying to schedule and we can skip scheduling
            if (!$pendingJob->getExecuteAfter() && !$executeAfter) {
                return $pendingJob;
            }

            // pending job would execute after the one we are scheduling so we mark it complete and schedule a new job to run immediately
            $pendingJob->start();
            $pendingJob->complete(['status' => Job::STATUS_COMPLETED, 'message' => 'Another job is attempting to schedule immediately for this package, aborting scheduled-for-later update']);
            $this->getEM()->flush();
        }

        return $this->createJob('package:updates', ['id' => $packageOrId, 'update_source_dist_url' => $updateSourceDistUrl, 'delete_before' => $deleteBefore, 'force_dump' => $forceDump, 'source' => $source, 'retry' => $retry], $packageOrId, $executeAfter);
    }

    /**
     * @return Job<GitHubUserMigrateJob>
     */
    public function scheduleUserScopeMigration(int $userId, string $oldScope, string $newScope): Job
    {
        return $this->createJob('githubuser:migrate', ['id' => $userId, 'old_scope' => $oldScope, 'new_scope' => $newScope], $userId);
    }

    /**
     * Sets up or updates the hooks of all GitHub packages the user maintains
     *
     * @return Job<GitHubUserMigrateJob>
     */
    public function scheduleGitHubHookMigration(int $userId, ?\DateTimeImmutable $executeAfter = null): Job
    {
        return $this->createJob('githubuser:migrate', ['id' => $userId, 'old_scope' => '', 'new_scope' => ''], $userId, $executeAfter);
    }

    /**
     * @return Job<SecurityAdvisoryJob>
     */
    public function scheduleSecurityAdvisory(string $source, int $packageId, ?\DateTimeImmutable $executeAfter = null): Job
    {
        return $this->createJob('security:advisory', ['source' => $source], $packageId, $executeAfter);
    }

    /**
     * @return Job<RepositorySecurityAdvisoryJob>
     */
    public function scheduleRepositorySecurityAdvisories(Package $package, ?int $repositoryId = null): Job
    {
        $repositoryId ??= GitHubRepositorySecurityAdvisoriesSource::getRepositoryId($package->getRemoteId());
        // A split can queue two different fetches. All splits and the monorepo share the latter.
        $pendingJobId = $this->getEM()->getConnection()->fetchOne(
            "SELECT id FROM job WHERE status = :status AND type = :type
            AND (payload->>'$.repositoryId' = :repositoryId OR (:repositoryId IS NULL AND packageId = :package AND payload->'$.repositoryId' IS NULL)) LIMIT 1",
            [
                'package' => $package->getId(),
                'repositoryId' => $repositoryId,
                'type' => 'security:repository-advisory',
                'status' => Job::STATUS_QUEUED,
            ]
        );
        if (\is_string($pendingJobId) && ($pendingJob = $this->getEM()->getRepository(Job::class)->find($pendingJobId)) !== null) {
            /** @var Job<RepositorySecurityAdvisoryJob> $pendingJob */
            return $pendingJob;
        }

        $payload = ['id' => $package->getId()];
        if (null !== $repositoryId) {
            $payload['repositoryId'] = $repositoryId;
        }

        return $this->createJob('security:repository-advisory', $payload, $package->getId());
    }

    /**
     * @return Job<FilterListJob>
     */
    public function scheduleFilterList(FilterLists $list, FilterSources $source, int $packageId, ?\DateTimeImmutable $executeAfter = null): Job
    {
        return $this->createJob('filter:update', ['list' => $list->value, 'source' => $source->value], $packageId, $executeAfter);
    }

    /**
     * Schedules the out-of-band cleanup of a package — freeze, purge of
     * its published artifacts / metadata / search index. Keyed by name so it stays
     * correct even if the row is later removed; $actorId, when given, is recorded
     * as the actor of any audit log generated.
     *
     * @return Job<PackagePurgeJob>
     */
    public function schedulePackagePurge(Package $package, ?int $actorId = null): Job
    {
        $payload = ['name' => $package->getName()];
        if ($actorId !== null) {
            $payload['actorId'] = $actorId;
        }

        return $this->createJob('package:purge', $payload, $package->getId());
    }

    private function getPendingUpdateJob(int $packageId, bool $updateSourceDistUrl = false, bool $deleteBefore = false, bool $forceDump = false): ?string
    {
        $result = $this->getEM()->getConnection()->fetchAssociative(
            'SELECT id, payload FROM job WHERE packageId = :package AND status = :status AND type = :type LIMIT 1',
            [
                'package' => $packageId,
                'type' => 'package:updates',
                'status' => Job::STATUS_QUEUED,
            ]
        );

        if ($result) {
            $payload = json_decode($result['payload'], true);
            // force_dump is part of the key: a pending plain job must not swallow a forced request, as
            // the forcing would be lost outright. Forced schedules are rare enough that the occasional
            // duplicate crawl this allows is cheaper than reconciling payloads.
            if (
                ($payload['update_source_dist_url'] ?? false) === $updateSourceDistUrl
                && $payload['delete_before'] === $deleteBefore
                && ($payload['force_dump'] ?? false) === $forceDump
            ) {
                return $result['id'];
            }
        }

        return null;
    }

    /**
     * @return JobResult|array{status: 'running', message: ''}
     */
    public function getJobStatus(string $jobId): array
    {
        $data = $this->redis->get('job-'.$jobId);

        if ($data) {
            return json_decode($data, true);
        }

        return ['status' => 'running', 'message' => ''];
    }

    /**
     * @param array<Job<AnyJob>> $jobs
     *
     * @return array<string, array{status: mixed}>
     */
    public function getJobsStatus(array $jobs): array
    {
        $results = [];

        foreach ($jobs as $job) {
            $jobId = $job->getId();
            $data = $this->redis->get('job-'.$jobId);

            if ($data) {
                $results[$jobId] = json_decode($data, true);
            } else {
                $results[$jobId] = ['status' => $job->getStatus()];
            }
        }

        return $results;
    }

    /**
     * @template T of AnyJob
     *
     * @param T $payload
     *
     * @return Job<T>
     */
    private function createJob(string $type, array $payload, ?int $packageId = null, ?\DateTimeImmutable $executeAfter = null): Job
    {
        $jobId = bin2hex(random_bytes(20));

        $job = new Job($jobId, $type, $payload);
        if ($packageId) {
            $job->setPackageId($packageId);
        }
        if ($executeAfter instanceof \DateTimeImmutable) {
            $job->setExecuteAfter($executeAfter);
        }

        $em = $this->getEM();
        $em->persist($job);
        $em->flush();

        // trigger immediately if not scheduled for later
        if (!$job->getExecuteAfter()) {
            $this->redis->lpush('jobs', [$job->getId()]);
        }

        return $job;
    }
}
