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
use App\Entity\SecurityAdvisory;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\Model\PackageManager;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisoryCollection;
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
        private GitHubRepositorySecurityAdvisoriesSource $repositorySource,
        private PackageManager $packageManager,
    ) {
    }

    /**
     * @param Job<SecurityAdvisoryJob>|Job<RepositorySecurityAdvisoryJob> $job
     *
     * @return AdvisoriesCompletedResult|AdvisoriesErroredResult|RescheduleResult
     */
    public function process(Job $job, SignalHandler $signal): array
    {
        $lockAcquired = $this->locker->lockSecurityAdvisory(self::ADVISORY_WORKER_RUN);
        if (!$lockAcquired) {
            return ['status' => Job::STATUS_RESCHEDULE, 'after' => new \DateTimeImmutable('+2 minutes'), 'message' => 'Could not acquire lock'];
        }

        try {
            $payload = $job->getPayload();
            if (isset($payload['id'])) {
                return $this->processRepository($payload['id']);
            }
            \assert(isset($payload['source']));

            return $this->processSource($payload['source']);
        } finally {
            $this->locker->unlockSecurityAdvisory(self::ADVISORY_WORKER_RUN);
        }
    }

    /**
     * @return AdvisoriesCompletedResult|AdvisoriesErroredResult
     */
    private function processSource(string $sourceName): array
    {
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

        $this->store($existingAdvisories, $remoteAdvisories, $sourceName);

        return [
            'status' => Job::STATUS_COMPLETED,
            'message' => 'Update of '.$sourceName.' security advisory complete',
            'details' => '<pre>'.$io->getOutput().'</pre>',
        ];
    }

    /**
     * @return AdvisoriesCompletedResult|AdvisoriesErroredResult
     */
    private function processRepository(int $packageId): array
    {
        $package = $this->doctrine->getRepository(Package::class)->find($packageId);
        if (null === $package) {
            return ['status' => Job::STATUS_COMPLETED, 'message' => 'Package is gone, skipped', 'details' => ''];
        }
        if ($package->isFrozen()) {
            return ['status' => Job::STATUS_COMPLETED, 'message' => 'Package is frozen, skipped', 'details' => ''];
        }
        $repositoryId = GitHubRepositorySecurityAdvisoriesSource::getRepositoryId($package->getRemoteId());
        if (null === $repositoryId) {
            return ['status' => Job::STATUS_COMPLETED, 'message' => 'Package is not hosted on GitHub or its repository id is not known yet, skipped', 'details' => ''];
        }

        $repository = 'GitHub repository '.$repositoryId.' of '.$package->getName();
        $sourceName = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $vendors = $this->doctrine->getRepository(Package::class)->getVendorsSharingRepository($package);

        $fetched = $this->repositorySource->getAdvisories($repositoryId, $vendors);
        if (null === $fetched) {
            return ['status' => Job::STATUS_ERRORED, 'message' => 'Fetching the advisories of the '.$repository.' failed, skipped'];
        }
        $remoteAdvisories = $fetched['advisories'];

        // advisories other repositories published for the same packages are theirs to update or remove
        $existingAdvisories = [];
        /** @var array<string, array<string, true>> $otherRepositoryCves */
        $otherRepositoryCves = [];
        foreach ($this->doctrine->getRepository(SecurityAdvisory::class)->getRepositoryAdvisoriesWithSources($remoteAdvisories->getPackageNames(), $fetched['listedIds']) as $advisory) {
            $ghsaId = $advisory->getSourceRemoteId($sourceName);
            if (null === $ghsaId || \in_array($ghsaId, $fetched['listedIds'], true)) {
                $existingAdvisories[] = $advisory;
            } elseif (null !== $advisory->getCve()) {
                $otherRepositoryCves[$advisory->getPackageName()][$advisory->getCve()] = true;
            }
        }

        // Such an advisory still holds its (package, CVE) key, so one for the same CVE can't be stored next to it
        $skipped = [];
        $keptAdvisories = [];
        foreach ($remoteAdvisories->getPackageNames() as $packageName) {
            foreach ($remoteAdvisories->getAdvisoriesForPackageName($packageName) as $remoteAdvisory) {
                if (null !== $remoteAdvisory->cve && isset($otherRepositoryCves[$packageName][$remoteAdvisory->cve])) {
                    $skipped[] = $remoteAdvisory->id.' ('.$packageName.')';
                    continue;
                }
                $keptAdvisories[] = $remoteAdvisory;
            }
        }
        if (\count($skipped) > 0) {
            $this->logger->info('Skipped GitHub repository advisories whose CVE an advisory of another repository holds.', ['repository' => $repositoryId, 'advisories' => $skipped]);
            $remoteAdvisories = new RemoteSecurityAdvisoryCollection($keptAdvisories);
        }

        $this->store($existingAdvisories, $remoteAdvisories, $sourceName);

        $this->doctrine->getRepository(Package::class)->setRepositoryAdvisoriesChangeKey('github.com/'.$repositoryId, $fetched['changeKey']);

        $packageNames = $remoteAdvisories->getPackageNames();
        sort($packageNames);

        return [
            'status' => Job::STATUS_COMPLETED,
            'message' => 'Fetched the advisories of the '.$repository,
            'details' => (\count($packageNames) > 0 ? 'Advisories found for '.implode(', ', $packageNames) : 'No advisories found')
                .(\count($skipped) > 0 ? '. Skipped as an advisory of another repository holds their CVE: '.implode(', ', $skipped) : ''),
        ];
    }

    /**
     * @param SecurityAdvisory[] $existingAdvisories
     */
    private function store(array $existingAdvisories, RemoteSecurityAdvisoryCollection $remoteAdvisories, string $sourceName): void
    {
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

        // Flushed on its own, as the CVE holder takes over the released source in resolve()
        [$existingAdvisories, $released] = $this->securityAdvisoryResolver->releaseContestedSources($existingAdvisories, $remoteAdvisories, $sourceName);
        foreach ($released as $advisory) {
            $this->doctrine->getManager()->remove($advisory);
        }
        $this->doctrine->getManager()->flush();

        $blockedReasons = [];
        foreach ($existingAdvisories as $advisory) {
            $blockedReasons[spl_object_id($advisory)] = $advisory->getBlockedReason();
        }

        [$new, $removed] = $this->securityAdvisoryResolver->resolve($existingAdvisories, $remoteAdvisories, $sourceName);

        // acts once per change, as the same broken data comes back on every run
        $newlyBlocked = [];
        foreach ([...$existingAdvisories, ...$new] as $advisory) {
            if ($advisory->isAutomaticallyBlocked() && $advisory->getBlockedReason() !== ($blockedReasons[spl_object_id($advisory)] ?? null)) {
                $newlyBlocked[] = $advisory;
                $this->logger->error('Blocked a security advisory as its source reports broken data.', [
                    'source' => $sourceName,
                    'advisory' => $advisory->getPackagistAdvisoryId(),
                    'remoteId' => $advisory->getRemoteId(),
                    'package' => $advisory->getPackageName(),
                    'affectedVersions' => $advisory->getAffectedVersions(),
                    'reason' => $advisory->getBlockedReason(),
                ]);
            }
        }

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

        foreach ($newlyBlocked as $advisory) {
            $package = $this->doctrine->getRepository(Package::class)->findOneBy(['name' => $advisory->getPackageName()]);
            if (null !== $package) {
                $this->packageManager->notifySecurityAdvisoryBlocked($package, $advisory);
            }
        }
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
