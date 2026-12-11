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

namespace App\Model;

use Algolia\AlgoliaSearch\Exceptions\AlgoliaException;
use App\Entity\AuditRecord;
use App\Entity\Dependent;
use App\Entity\Download;
use App\Entity\EmptyReferenceCache;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\PhpStat;
use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Entity\Vendor;
use App\Entity\Version;
use App\Package\PackageListCache;
use App\Search\PackageIndex;
use App\Security\MaintainerAdditionRateLimiter;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\AdvisoryParser;
use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\Service\CdnClient;
use App\Service\GitHubUserMigrationWorker;
use App\Service\Scheduler;
use App\Util\DoctrineTrait;
use Composer\Pcre\Preg;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Twig\Environment;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class PackageManager
{
    use DoctrineTrait;
    private const SECURITY_ADVISORY_CONTACT = 'contact@packagist.org';

    public function __construct(
        private ManagerRegistry $doctrine,
        private MailerInterface $mailer,
        private Environment $twig,
        private LoggerInterface $logger,
        /** @var array{from: string, fromName: string} */
        private array $options,
        private ProviderManager $providerManager,
        private PackageIndex $packageIndex,
        private GitHubUserMigrationWorker $githubWorker,
        private string $metadataDir,
        private Client $redis,
        private VersionIdCache $versionIdCache,
        private readonly CdnClient $cdnClient,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly Scheduler $scheduler,
        private readonly PackageListCache $listCache,
        private readonly DownloadManager $downloadManager,
        private readonly MaintainerAdditionRateLimiter $maintainerRateLimiter,
    ) {
    }

    /**
     * @return bool false if the name was taken since validation ran (e.g. a double submit); the entity manager is then closed
     */
    public function create(Package $package): bool
    {
        $em = $this->getEM();
        $em->getRepository(Vendor::class)->createIfNotExists($package->getVendor());
        $em->persist($package);
        try {
            $em->flush();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $this->providerManager->insertPackage($package);

        return true;
    }

    /**
     * Freezes a package. Freezing goes through the entity so PackageListener records the PackageFrozen
     * audit and Package::freeze() drops suppressed packages from the search index. Suppressing reasons
     * (spam/malware) additionally schedule a background purge of the package's published artifacts;
     * $actorId, when given, is recorded as the actor of the resulting version soft-deletes, and
     * $internalReason is kept on the audit entry for auditors only.
     */
    public function freeze(Package $package, PackageFreezeReason $reason, ?int $actorId = null, ?string $internalReason = null): void
    {
        $package->freeze($reason, $internalReason);

        $em = $this->doctrine->getManager();
        $em->persist($package);
        $em->flush();

        if ($reason->suppressesPackage()) {
            // the listing is built from the DB, which already excludes suppressed packages, so mark
            // it stale here rather than waiting for the purge worker's deletePackage() to do it
            $this->listCache->markStale();
            $this->scheduler->schedulePackagePurge($package, $actorId);
            // the page 404s from here on, so the spam heuristic's view counter has no traffic left
            // to read - and unfreezing legitimately starts the count over
            $this->downloadManager->deleteViews($package->getId());
        }
    }

    /**
     * Unfreezes a package: re-adds it to the provider list, clears the frozen flag (which also resets
     * crawledAt), and forces an immediate re-crawl/re-dump so its metadata is regenerated.
     */
    public function unfreeze(Package $package, string $source, ?string $confirmedRemoteId = null): void
    {
        $this->providerManager->insertPackage($package);
        $package->setUpdatedAt(new \DateTimeImmutable());
        $package->unfreeze($confirmedRemoteId);

        $em = $this->doctrine->getManager();
        $em->persist($package);
        $em->flush();

        $this->scheduler->scheduleUpdate($package, $source, forceDump: true);
    }

    public function deletePackage(Package $package, ?string $reason = null, ?string $internalReason = null): void
    {
        // Carried into PackageListener::preRemove so the PackageDeleted audit record documents the reason.
        $package->setAuditDeletionReason($reason);
        $package->setAuditDeletionInternalReason($internalReason);

        $versionRepo = $this->doctrine->getRepository(Version::class);
        foreach ($package->getVersions() as $version) {
            $versionRepo->remove($version, false, allowStable: true);
        }

        if ($package->getAutoUpdated() === Package::AUTO_GITHUB_HOOK) {
            foreach ($package->getMaintainers() as $maintainer) {
                $token = $maintainer->getGithubToken();
                try {
                    if ($token && $this->githubWorker->deleteWebHook($token, $package)) {
                        break;
                    }
                } catch (TransportExceptionInterface|DecodingExceptionInterface|HttpExceptionInterface $e) {
                    // ignore
                }
            }
        }

        $em = $this->doctrine->getManager();

        // delete the files from the CDN first so if anything bad happens below we do not leave stale files on the CDN storage
        $this->deletePackageCdnMetadata($package->getName());

        $downloadRepo = $this->doctrine->getRepository(Download::class);
        $downloadRepo->deletePackageDownloads($package);

        $phpStatsRepo = $this->doctrine->getRepository(PhpStat::class);
        $phpStatsRepo->deletePackageStats($package);

        $dependentRepo = $this->doctrine->getRepository(Dependent::class);
        $dependentRepo->deletePackageDependentSuggesters($package->getId());

        $emptyRefRepo = $this->doctrine->getRepository(EmptyReferenceCache::class);
        $emptyRef = $emptyRefRepo->findOneBy(['package' => $package]);
        if ($emptyRef) {
            $em->remove($emptyRef);
            $em->flush();
        }

        $this->providerManager->deletePackage($package);
        $this->versionIdCache->deletePackage($package);
        $packageId = $package->getId();
        $packageName = $package->getName();

        $em->remove($package);
        $em->flush();

        $this->deletePackageMetadata($packageName);

        // delete redis stats
        $this->downloadManager->deleteViews($packageId);

        // attempt search index cleanup
        $this->deletePackageSearchIndex($packageName);

        // delete the files again just in case they got dumped above while the deletion was ongoing
        usleep(500000);
        $this->deletePackageCdnMetadata($packageName);
    }

    public function deletePackageMetadata(string $packageName): void
    {
        $metadataV2 = $this->metadataDir.'/p2/'.strtolower($packageName).'.json';
        if (file_exists($metadataV2)) {
            @unlink($metadataV2);
        }
        if (file_exists($metadataV2.'.gz')) {
            @unlink($metadataV2.'.gz');
        }
        $metadataV2Dev = $this->metadataDir.'/p2/'.strtolower($packageName).'~dev.json';
        if (file_exists($metadataV2Dev)) {
            @unlink($metadataV2Dev);
        }
        if (file_exists($metadataV2Dev.'.gz')) {
            @unlink($metadataV2Dev.'.gz');
        }

        $this->redis->zadd('metadata-deletes', [strtolower($packageName) => round(microtime(true) * 10000)]);
    }

    public function deletePackageCdnMetadata(string $packageName): void
    {
        $this->cdnClient->deleteMetadata('p2/'.strtolower($packageName.'.json'));
        $this->cdnClient->deleteMetadata('p2/'.strtolower($packageName.'~dev.json'));
    }

    public function deletePackageSearchIndex(string $packageName): void
    {
        try {
            $this->packageIndex->deleteRecord($packageName);
        } catch (AlgoliaException|\InvalidArgumentException $e) {
        }
    }

    public function notifyUpdateFailure(Package $package, \Exception $e, ?string $details = null): bool
    {
        return $this->notifyFailureOnce($package, $package->getName().' failed to update, invalid composer.json data', function () use ($package, $e, $details): string {
            $details = strip_tags($details ?? '');
            $details = Preg::replace('{(?<=\n|^)Found cached composer\.json .*\n}', '', $details);
            $details = Preg::replace('{(?<=\n|^)Reading composer\.json .*\n}', '', $details);
            $details = Preg::replace('{(?<=\n|^)Importing (tag|branch) .*\n}', '', $details);

            return $this->twig->render('email/update_failed.txt.twig', [
                'package' => $package,
                'exception' => $e::class,
                'exceptionMessage' => $e->getMessage(),
                'details' => $details,
            ]);
        });
    }

    /**
     * For when git cannot read a repository that the host's API says exists
     */
    public function notifyRepositoryUnreadable(Package $package): bool
    {
        return $this->notifyFailureOnce($package, $package->getName().' failed to update, repository could not be read', fn (): string => $this->twig->render('email/repository_unreadable.txt.twig', [
            'package' => $package,
            'packageUrl' => $this->urlGenerator->generate('view_package', ['name' => $package->getName()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]));
    }

    /**
     * Mails the maintainers once until the next successful update, and records the failed crawl
     *
     * @param callable(): string $renderBody
     */
    private function notifyFailureOnce(Package $package, string $subject, callable $renderBody): bool
    {
        if (!$package->isUpdateFailureNotified()) {
            $recipients = [];
            foreach ($package->getMaintainers() as $maintainer) {
                $mail = $maintainer->getEmail();
                if ($mail && $maintainer->isNotifiableForFailures()) {
                    $recipients[$mail] = new Address($mail, $maintainer->getUsername());
                }
            }

            if ($recipients) {
                $message = new Email()
                    ->subject($subject)
                    ->from(new Address($this->options['from'], $this->options['fromName']))
                    ->to(...array_values($recipients))
                    ->text($renderBody())
                ;

                $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, DR, RN, NRN, AutoReply');

                try {
                    $this->mailer->send($message);
                } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
                    $this->logger->error('['.$e::class.'] '.$e->getMessage());

                    return false;
                }
            }

            $package->setUpdateFailureNotified(true);
        }

        $this->recordFailedCrawl($package);

        return true;
    }

    /**
     * A failed crawl must still move crawledAt, or packagist:update re-selects the package on its next
     * tick and retries it every ten minutes for as long as upstream is broken. A future-dated crawledAt
     * (an unreachable host parked for a week) is left alone.
     */
    public function recordFailedCrawl(Package $package): void
    {
        if (!$package->getCrawledAt() || $package->getCrawledAt() < new \DateTimeImmutable()) {
            $package->setCrawledAt(new \DateTimeImmutable());
        }
        $this->doctrine->getManager()->flush();
    }

    /**
     * Notify maintainers that an upstream re-tag was blocked because the affected stable version is immutable.
     * Emits one message per (version, attempted reference); the Updater dedupes via Version::$lastBlockedReference.
     */
    public function notifyVersionReferenceChangeBlocked(Package $package, string $prettyVersion, ?string $oldRef, string $newRef): bool
    {
        $recipients = [];
        foreach ($package->getMaintainers() as $maintainer) {
            $mail = $maintainer->getEmail();
            if ($mail && $maintainer->isNotifiableForFailures()) {
                $recipients[$mail] = new Address($mail, $maintainer->getUsername());
            }
        }

        if (!$recipients) {
            return false;
        }

        $body = $this->twig->render('email/version_reference_change_blocked.txt.twig', [
            'package' => $package,
            'version' => $prettyVersion,
            'oldRef' => $oldRef,
            'newRef' => $newRef,
            'packageUrl' => $this->urlGenerator->generate('view_package', ['name' => $package->getName()], UrlGeneratorInterface::ABSOLUTE_URL),
            'docUrl' => $this->urlGenerator->generate('about_version_immutability', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);

        $message = new Email()
            ->subject($package->getName().': re-tag of '.$prettyVersion.' blocked')
            ->from(new Address($this->options['from'], $this->options['fromName']))
            ->to(...array_values($recipients))
            ->text($body)
        ;
        $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, DR, RN, NRN, AutoReply');

        try {
            $this->mailer->send($message);
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            $this->logger->error('['.$e::class.'] '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Only for blocks a sync set: their reason is one of {@see AdvisoryBlockReason}, so no free text reaches the mail.
     * Packagist is copied to follow up with maintainers, and still told when no maintainer can be mailed.
     */
    public function notifySecurityAdvisoryBlocked(Package $package, SecurityAdvisory $advisory): bool
    {
        $reason = AdvisoryBlockReason::tryFrom((string) $advisory->getBlockedReason());
        if (null === $reason) {
            return false;
        }

        $recipients = [];
        foreach ($package->getMaintainers() as $maintainer) {
            $mail = $maintainer->getEmail();
            if ($mail && $maintainer->isNotifiableForFailures()) {
                $recipients[$mail] = new Address($mail, $maintainer->getUsername());
            }
        }

        $block = $advisory->syncBlock;
        $body = $this->twig->render('email/security_advisory_blocked.txt.twig', [
            'package' => $package,
            'reason' => $reason,
            'affectedVersions' => self::mailableConstraint($advisory->getAffectedVersions()),
            'range' => self::mailableConstraint($block?->range),
            'fixedVersion' => self::mailableConstraint($block?->fixedVersion),
            'toMaintainers' => [] !== $recipients,
            'source' => match ($advisory->getSource()) {
                FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME => 'friendsofphp',
                GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME => 'repository',
                default => 'github',
            },
            'ghsaUrl' => AdvisoryParser::isValidGhsa($advisory->getRemoteId()) ? 'https://github.com/advisories/'.$advisory->getRemoteId() : 'https://github.com/advisories',
            'advisoryUrl' => $this->urlGenerator->generate('view_advisory', ['id' => $advisory->getPackagistAdvisoryId()], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);

        $message = new Email()
            ->subject($package->getName().': security advisory '.$advisory->getPackagistAdvisoryId().' blocked')
            ->from(new Address($this->options['from'], $this->options['fromName']))
            ->text($body)
        ;
        if ([] !== $recipients) {
            $message->to(...array_values($recipients))->cc(self::SECURITY_ADVISORY_CONTACT);
        } else {
            $message->to(self::SECURITY_ADVISORY_CONTACT);
        }
        $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, DR, RN, NRN, AutoReply');

        try {
            $this->mailer->send($message);
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            $this->logger->error('['.$e::class.'] '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Source data reaches the mail only when it looks like a version constraint, so it cannot carry prose or links
     */
    private static function mailableConstraint(?string $constraint): ?string
    {
        return null !== $constraint && Preg::isMatch('{^[a-zA-Z0-9 .,_|<>=!~^*@+-]{1,200}$}', $constraint) ? $constraint : null;
    }

    public function notifyNewMaintainer(User $user, Package $package): bool
    {
        $body = $this->twig->render('email/maintainer_added.txt.twig', [
            'package_name' => $package->getName(),
        ]);

        $message = new Email()
            ->subject('You have been added to '.$package->getName().' as a maintainer')
            ->from(new Address($this->options['from'], $this->options['fromName']))
            ->to((string) $user->getEmail())
            ->text($body)
        ;

        $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, DR, RN, NRN, AutoReply');

        try {
            $this->mailer->send($message);
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            $this->logger->error('['.$e::class.'] '.$e->getMessage());

            return false;
        }

        return true;
    }

    public function notifyRemovedMaintainer(User $user, Package $package): bool
    {
        $body = $this->twig->render('email/maintainer_removed.txt.twig', [
            'package_name' => $package->getName(),
        ]);

        $message = new Email()
            ->subject('You have been removed from '.$package->getName().' as a maintainer')
            ->from(new Address($this->options['from'], $this->options['fromName']))
            ->to((string) $user->getEmail())
            ->text($body)
        ;

        $message->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, DR, RN, NRN, AutoReply');

        try {
            $this->mailer->send($message);
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            $this->logger->error('['.$e::class.'] '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * @throws MaintainerChangeException
     */
    public function addMaintainer(Package $package, User $maintainer, ?User $actor): bool
    {
        if ($package->isMaintainer($maintainer)) {
            return false;
        }

        $this->assertCanAddMaintainers($package->getMaintainers()->count() + 1, [$maintainer], true);

        $package->addMaintainer($maintainer);
        $this->doctrine->getManager()->persist(AuditRecord::maintainerAdded($package, $maintainer, $actor));
        $this->notifyNewMaintainer($maintainer, $package);
        $this->maintainerRateLimiter->recordAddition($maintainer);

        return true;
    }

    /**
     * @throws MaintainerChangeException
     */
    public function removeMaintainer(Package $package, User $maintainer, ?User $actor): bool
    {
        if (!$package->isMaintainer($maintainer)) {
            return false;
        }

        if ($package->getMaintainers()->count() <= 1) {
            throw new MaintainerChangeException('A package must keep at least one maintainer');
        }

        $package->getMaintainers()->removeElement($maintainer);
        $this->doctrine->getManager()->persist(AuditRecord::maintainerRemoved($package, $maintainer, $actor));
        if ($actor?->getId() !== $maintainer->getId()) {
            $this->notifyRemovedMaintainer($maintainer, $package);
        }

        return true;
    }

    /**
     * @param array<User> $addedMaintainers
     *
     * @throws MaintainerChangeException
     */
    private function assertCanAddMaintainers(int $resultingCount, array $addedMaintainers, bool $rateLimited): void
    {
        if ($resultingCount > Package::MAX_MAINTAINERS) {
            throw new MaintainerChangeException('A package can have at most '.Package::MAX_MAINTAINERS.' maintainers');
        }
        foreach ($addedMaintainers as $maintainer) {
            if (!$maintainer->isAccountActive()) {
                throw new MaintainerChangeException('Inactive accounts can not be added as maintainers');
            }
            if ($rateLimited && $this->maintainerRateLimiter->isLimited($maintainer)) {
                throw new MaintainerAdditionRateLimitedException('Too many maintainer additions, try again later');
            }
        }
    }

    /**
     * @param array<User> $newMaintainers
     *
     * @throws MaintainerChangeException
     */
    public function transferPackage(?User $actor, Package $package, array $newMaintainers, bool $notifyMaintainers): bool
    {
        $oldMaintainers = $package->getMaintainers()->toArray();
        $normalizedOldMaintainers = array_values(array_map(static fn (User $user) => $user->getId(), $oldMaintainers));
        sort($normalizedOldMaintainers, \SORT_NUMERIC);

        $normalizedMaintainers = array_values(array_map(static fn (User $user) => $user->getId(), $newMaintainers));
        sort($normalizedMaintainers, \SORT_NUMERIC);

        if ($normalizedMaintainers === $normalizedOldMaintainers) {
            return false;
        }

        $addedMaintainers = array_filter($newMaintainers, static fn (User $user) => !\in_array($user->getId(), $normalizedOldMaintainers, true));
        $this->assertCanAddMaintainers(\count($newMaintainers), $addedMaintainers, $notifyMaintainers);

        $package->getMaintainers()->clear();
        foreach ($newMaintainers as $maintainer) {
            $package->addMaintainer($maintainer);
        }
        if ($notifyMaintainers) {
            foreach ($addedMaintainers as $maintainer) {
                $this->notifyNewMaintainer($maintainer, $package);
                $this->maintainerRateLimiter->recordAddition($maintainer);
            }
            foreach ($oldMaintainers as $oldMaintainer) {
                if (!\in_array($oldMaintainer->getId(), $normalizedMaintainers, true) && $actor?->getId() !== $oldMaintainer->getId()) {
                    $this->notifyRemovedMaintainer($oldMaintainer, $package);
                }
            }
        }

        $this->doctrine->getManager()->persist(AuditRecord::packageTransferred($package, $actor, $oldMaintainers, $newMaintainers));

        return true;
    }
}
