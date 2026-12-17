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
use App\Logger\LogIdProcessor;
use App\Util\DoctrineTrait;
use Composer\Util\Http\ResponseWarnings;
use DataDog\DogStatsd as StatsDClient;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Level;
use Monolog\Logger;
use Predis\Client as Redis;
use Seld\Signal\SignalHandler;
use Webmozart\Assert\Assert;

class QueueWorker
{
    use DoctrineTrait;

    private int $processedJobs = 0;

    public function __construct(
        private Redis $redis,
        private ManagerRegistry $doctrine,
        private Logger $logger,
        /** @var array<string, UpdaterWorker|GitHubUserMigrationWorker|SecurityAdvisoryWorker|FilterListWorker|PackagePurgeWorker> */
        private array $jobWorkers,
        private StatsDClient $statsd,
        private readonly LogIdProcessor $logIdProcessor,
    ) {
    }

    public function processMessages(int $count): void
    {
        $signal = SignalHandler::create(null, $this->logger);

        $this->logger->info('Waiting for new messages');

        $nextTimedoutJobCheck = $this->checkForTimedoutJobs();
        $nextScheduledJobCheck = $this->checkForScheduledJobs($signal);

        while ($this->processedJobs++ < $count) {
            if ($signal->isTriggered()) {
                $this->logger->debug('Signal received, aborting');
                break;
            }

            $now = time();
            if ($nextTimedoutJobCheck <= $now) {
                $nextTimedoutJobCheck = $this->checkForTimedoutJobs();
            }
            if ($nextScheduledJobCheck <= $now) {
                $nextScheduledJobCheck = $this->checkForScheduledJobs($signal);
            }

            $result = $this->redis->brpop('jobs', 10);
            if (!$result) {
                continue;
            }

            $jobId = $result[1];
            $this->process($jobId, $signal);
        }
    }

    private function checkForTimedoutJobs(): int
    {
        $this->getEM()->getRepository(Job::class)->markTimedOutJobs();

        // check for timed out jobs every 20 min at least
        return time() + 1200;
    }

    private function checkForScheduledJobs(SignalHandler $signal): int
    {
        $em = $this->getEM();
        $repo = $em->getRepository(Job::class);

        foreach ($repo->getScheduledJobIds() as $jobId) {
            if ($this->process($jobId, $signal)) {
                $this->processedJobs++;
            }
        }

        // check for scheduled jobs every 5 minutes at least
        return time() + 300;
    }

    /**
     * Calls the configured processor with the job and a callback that must be called to mark the job as processed
     */
    private function process(string $jobId, SignalHandler $signal): bool
    {
        $em = $this->getEM();
        $repo = $em->getRepository(Job::class);
        if (!$repo->start($jobId)) {
            // race condition, some other worker caught the job first, aborting
            return false;
        }

        /** @var Job<AnyJob>|null $job */
        $job = $repo->find($jobId);
        if (null === $job) {
            throw new \LogicException('At this point a job should always be found');
        }

        $this->logIdProcessor->startJob($job->getId());

        $expectedStart = $job->getExecuteAfter() ?: $job->getCreatedAt();
        $start = microtime(true);
        $this->statsd->timing('worker.queue.waittime', round(($start - $expectedStart->getTimestamp()) * 1000, 4), tags: [
            'jobType' => $job->getType(),
        ]);

        $processor = $this->jobWorkers[$job->getType()];

        $this->logger->reset();
        // Composer shows each repository warning once per process, but every job has its own output
        ResponseWarnings::reset();
        $this->logger->debug('Processing '.$job->getType().' job', ['job' => $job->getPayload()]);

        try {
            $result = $processor->process($job, $signal);
        } catch (\Throwable $e) {
            if ($e instanceof \TypeError) {
                $this->logger->error('TypeError: '.$e->getMessage(), ['exception' => $e]);
                $this->statsd->increment('worker.queue.processed', tags: [
                    'jobType' => $job->getType(),
                    'status' => 'type_errored',
                ]);
            }
            /** @phpstan-var ErroredResult $result */
            $result = [
                'status' => Job::STATUS_ERRORED,
                'message' => 'An unexpected failure occurred',
                'exception' => $e,
            ];
        }

        $this->statsd->increment('worker.queue.processed', tags: [
            'jobType' => $job->getType(),
            'status' => $result['status'],
        ]);

        $this->statsd->timing('worker.queue.processtime', round((microtime(true) - $start) * 1000, 4), tags: [
            'jobType' => $job->getType(),
        ]);

        if ($result['status'] === Job::STATUS_RESCHEDULE) {
            Assert::keyExists($result, 'after', message: '$result must have an "after" key when returning a reschedule status.');
            $after = $result['after'];
            $this->updateJob($jobId, static fn (Job $job) => $job->reschedule($after));

            $this->logger->reset();

            return true;
        }

        Assert::keyExists($result, 'message');
        Assert::keyExists($result, 'status');
        Assert::inArray($result['status'], [Job::STATUS_COMPLETED, Job::STATUS_FAILED, Job::STATUS_ERRORED, Job::STATUS_PACKAGE_GONE, Job::STATUS_PACKAGE_DELETED]);

        $logLevel = $result['logLevel'] ?? null;
        unset($result['logLevel']);
        if ($result['status'] === Job::STATUS_FAILED) {
            $this->logger->log($logLevel ?? Level::Warning, 'Job '.$jobId.' failed', $result);
        } elseif ($result['status'] === Job::STATUS_ERRORED) {
            $this->logger->error('Job '.$jobId.' errored', $result);
        }

        if (isset($result['exception'])) {
            $result['exceptionMsg'] = $result['exception']->getMessage();
            $result['exceptionClass'] = \get_class($result['exception']);
            unset($result['exception']);
        }

        $this->redis->setex('job-'.$jobId, 600, json_encode($result));

        $this->updateJob($jobId, static fn (Job $job) => $job->complete($result));

        $this->logger->reset();

        return true;
    }

    /**
     * @param \Closure(Job<AnyJob>): void $update
     */
    private function updateJob(string $jobId, \Closure $update): void
    {
        for ($attempt = 1;; $attempt++) {
            // If an exception is thrown during a transaction the EntityManager is closed
            // and we won't be able to update the job or handle future jobs
            if (!$this->getEM()->isOpen()) {
                $this->doctrine->resetManager();
            }

            // reset EM for safety to avoid flushing anything not flushed during the job, and refetch objects
            $em = $this->getEM();
            $em->clear();
            /** @var Job<AnyJob>|null $job */
            $job = $em->getRepository(Job::class)->find($jobId);
            if (null === $job) {
                throw new \LogicException('At this point a job should always be found');
            }

            $update($job);
            $em->persist($job);

            try {
                $em->flush();
            } catch (RetryableException $e) {
                // other job table writers (e.g. the out-of-app history cleanup) may still deadlock with this update
                if ($attempt >= 3) {
                    throw $e;
                }
                $this->logger->info('Retrying job '.$jobId.' update after '.$e->getMessage());

                continue;
            }

            $em->clear();

            return;
        }
    }
}
