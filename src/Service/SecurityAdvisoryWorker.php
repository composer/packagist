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
use App\Entity\SecurityAdvisory;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\SecurityAdvisory\SecurityAdvisoryResolver;
use App\SecurityAdvisory\SecurityAdvisorySourceInterface;
use Composer\Console\HtmlOutputFormatter;
use Composer\Factory;
use Composer\IO\BufferIO;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Seld\Signal\SignalHandler;
use Symfony\Component\Console\Output\OutputInterface;

class SecurityAdvisoryWorker
{
    private const ADVISORY_WORKER_RUN = 'run';

    /**
     * @param SecurityAdvisorySourceInterface[] $sources
     */
    public function __construct(
        private Locker $locker,
        private LoggerInterface $logger,
        private ManagerRegistry $doctrine,
        private array $sources,
        private SecurityAdvisoryResolver $securityAdvisoryResolver,
        private SecurityAdvisoryUpdateListener $advisoryUpdateListener,
    ) {
    }

    /**
     * @param Job<SecurityAdvisoryJob> $job
     *
     * @return AdvisoriesCompletedResult|AdvisoriesErroredResult|RescheduleResult
     */
    public function process(Job $job, SignalHandler $signal): array
    {
        $sourceName = $job->getPayload()['source'];

        $lockAcquired = $this->locker->lockSecurityAdvisory(self::ADVISORY_WORKER_RUN);
        if (!$lockAcquired) {
            return ['status' => Job::STATUS_RESCHEDULE, 'after' => new \DateTimeImmutable('+2 minutes'), 'message' => 'Could not acquire lock'];
        }

        $io = new BufferIO('', OutputInterface::VERBOSITY_VERY_VERBOSE, new HtmlOutputFormatter(Factory::createAdditionalStyles()));

        $source = $this->sources[$sourceName];
        $remoteAdvisories = $source->getAdvisories($io);
        if (null === $remoteAdvisories) {
            $this->logger->info('Security advisory update failed, skipping', ['source' => $sourceName]);

            return ['status' => Job::STATUS_ERRORED, 'message' => 'Security advisory update failed, skipped'];
        }

        // Include packages that only have withdrawn advisories this run so their stale DB entries
        // are still loaded (getPackageAdvisoriesWithSources returns nothing for an empty list).
        $packageNames = array_values(array_unique([...$remoteAdvisories->getPackageNames(), ...$remoteAdvisories->getWithdrawnPackageNames()]));

        /** @var SecurityAdvisory[] $existingAdvisories */
        $existingAdvisories = $this->doctrine->getRepository(SecurityAdvisory::class)->getPackageAdvisoriesWithSources($packageNames, $sourceName);

        // Remove advisories withdrawn at the source first and flush them on their own, before
        // resolve() mutates any remaining advisory. Doctrine commits inserts/updates before deletes
        // within a single flush, so deleting here frees any (packageName, cve) unique key that a
        // replacement advisory may reuse in the same run, avoiding a constraint violation.
        [$existingAdvisories, $withdrawn] = $this->securityAdvisoryResolver->removeWithdrawn($existingAdvisories, $remoteAdvisories, $sourceName);
        $this->removeAdvisories($withdrawn);

        // Merge advisories that share an identifier. The merged-away advisory is deleted and flushed
        // first for the same reason, as the survivor takes over its unique keys.
        $this->securityAdvisoryResolver->refreshImportedSources($existingAdvisories, $remoteAdvisories, $sourceName);
        [$existingAdvisories, $merges] = $this->securityAdvisoryResolver->findLinkedAdvisories($existingAdvisories);
        foreach ($merges as [$survivor, $loser]) {
            $loser->mergedInto = $survivor;
        }
        $this->removeAdvisories(array_map(static fn (array $merge) => $merge[1], $merges));
        foreach ($merges as [$survivor, $loser]) {
            $survivor->absorbSources($loser);
        }

        [$new, $removed] = $this->securityAdvisoryResolver->resolve($existingAdvisories, $remoteAdvisories, $sourceName);

        // Doctrine inserts before it updates, so flush the updates first: a new advisory may take a CVE one of them gave up
        $this->doctrine->getManager()->flush();

        foreach ($new as $advisory) {
            $this->doctrine->getManager()->persist($advisory);
        }

        foreach ($removed as $advisory) {
            $this->doctrine->getManager()->remove($advisory);
        }

        $this->doctrine->getManager()->flush();

        $this->advisoryUpdateListener->flushChangesToPackages();

        $this->locker->unlockSecurityAdvisory(self::ADVISORY_WORKER_RUN);

        return [
            'status' => Job::STATUS_COMPLETED,
            'message' => 'Update of '.$sourceName.' security advisory complete',
            'details' => '<pre>'.$io->getOutput().'</pre>',
        ];
    }

    /**
     * @param SecurityAdvisory[] $advisories
     */
    private function removeAdvisories(array $advisories): void
    {
        if (\count($advisories) === 0) {
            return;
        }

        $manager = $this->doctrine->getManager();
        foreach ($advisories as $advisory) {
            $manager->remove($advisory);
        }
        $manager->flush();
    }
}
