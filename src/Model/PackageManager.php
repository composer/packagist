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
use App\Entity\MaintainerInvitation;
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
    private const string SECURITY_ADVISORY_CONTACT = 'contact@packagist.org';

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
            $message->to(...array_values($recipients));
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

    public function sendMaintainerInvitationEmail(MaintainerInvitation $invitation): bool
    {
        $package = $invitation->package;
        $body = $this->twig->render('email/maintainer_invited.txt.twig', [
            'package_name' => $package->getName(),
            'invitation_url' => $this->urlGenerator->generate('maintainer_invitation_show', ['name' => $package->getName()], UrlGeneratorInterface::ABSOLUTE_URL),
            'expires_at' => $invitation->expiresAt,
        ]);

        return $this->sendEmailToInvitee($invitation->user, 'You have been invited to maintain '.$package->getName(), $body);
    }

    /**
     * Sends one email to $invitee for invitations to many packages, for example from
     * packagist:transfer-ownership. The email links to the profile page, which lists the invitations.
     *
     * @param non-empty-list<MaintainerInvitation> $invitations
     */
    public function sendMaintainerInvitationsEmail(User $invitee, array $invitations): bool
    {
        if (\count($invitations) === 1) {
            return $this->sendMaintainerInvitationEmail($invitations[0]);
        }

        $packageNames = array_map(static fn (MaintainerInvitation $invitation) => $invitation->package->getName(), $invitations);
        sort($packageNames);
        $body = $this->twig->render('email/maintainer_invited_bulk.txt.twig', [
            'package_names' => $packageNames,
            'invitations_url' => $this->urlGenerator->generate('my_profile', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'expires_at' => min(array_map(static fn (MaintainerInvitation $invitation) => $invitation->expiresAt, $invitations)),
        ]);

        return $this->sendEmailToInvitee($invitee, 'You have been invited to maintain '.\count($invitations).' packages', $body);
    }

    private function sendEmailToInvitee(User $invitee, string $subject, string $body): bool
    {
        $message = new Email()
            ->subject($subject)
            ->from(new Address($this->options['from'], $this->options['fromName']))
            ->to((string) $invitee->getEmail())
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
     * Invites a user to become a maintainer. Does not send the email. Flush first, then call
     * sendMaintainerInvitationEmail(), so that no email is sent if saving fails.
     *
     * @return ?MaintainerInvitation null if the user already maintains the package or already has an invitation they can accept
     *
     * @throws MaintainerChangeException
     */
    public function inviteMaintainer(Package $package, User $invitee, User $actor): ?MaintainerInvitation
    {
        if ($package->isMaintainer($invitee)) {
            return null;
        }

        $invitation = $this->getEM()->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $invitee);
        if ($invitation?->isAcceptable()) {
            return null;
        }

        $this->assertCanAddMaintainers($this->countMaintainersAndOpenInvitations($package) + 1, [$invitee], true);

        return $this->createInvitation($package, $invitee, $actor, false, $invitation);
    }

    /**
     * Creates the invitation, or renews $oldInvitation, without checking the limits.
     *
     * Invitations from the packagist:transfer-ownership command ($byPackagistAdmin) do not count
     * for the rate limit.
     */
    private function createInvitation(Package $package, User $invitee, ?User $actor, bool $byPackagistAdmin, ?MaintainerInvitation $oldInvitation): MaintainerInvitation
    {
        if ($oldInvitation !== null) {
            $invitation = $oldInvitation;
            $invitation->renew($actor, $byPackagistAdmin);
        } else {
            $invitation = new MaintainerInvitation($package, $invitee, $actor, $byPackagistAdmin);
            $this->getEM()->persist($invitation);
        }
        $this->getEM()->persist(AuditRecord::maintainerInvited($package, $invitee, $actor));
        if (!$byPackagistAdmin) {
            $this->maintainerRateLimiter->recordAddition($invitee);
        }

        return $invitation;
    }

    /**
     * Makes the invited user a maintainer. The audit records name the invited user as the actor,
     * because that user accepts in this request. The invited_by attribute names the inviting user.
     *
     * @throws MaintainerChangeException
     */
    public function acceptMaintainerInvitation(MaintainerInvitation $invitation): void
    {
        $package = $invitation->package;
        $invitee = $invitation->user;

        if ($invitation->isExpired()) {
            throw new MaintainerChangeException('This invitation has expired, ask a maintainer of '.$package->getName().' to invite you again');
        }
        if ($package->getFreezeReason()?->suppressesPackage()) {
            throw new MaintainerChangeException('This package is frozen, so its maintainers can not change');
        }
        if (!$invitation->hasValidInviter()) {
            throw new MaintainerChangeException('This invitation is no longer valid, ask a maintainer of '.$package->getName().' to invite you again');
        }

        $toRemove = array_values(array_filter(
            $package->getMaintainers()->toArray(),
            static fn (User $user) => \in_array($user->getId(), $invitation->maintainerIdsToRemove, true) && $user->getId() !== $invitee->getId(),
        ));
        $previousMaintainers = array_values($package->getMaintainers()->toArray());

        if (!$package->isMaintainer($invitee)) {
            $this->assertCanAddMaintainers($package->getMaintainers()->count() - \count($toRemove) + 1, [$invitee], false);
            $package->addMaintainer($invitee);
            $this->getEM()->persist(AuditRecord::maintainerAdded($package, $invitee, $invitee, $invitation));
        }

        if ($toRemove) {
            foreach ($toRemove as $maintainer) {
                $package->getMaintainers()->removeElement($maintainer);
                // packagist:transfer-ownership does not email removed maintainers.
                if (!$invitation->invitedByPackagistAdmin && $invitation->invitedBy?->getId() !== $maintainer->getId()) {
                    $this->notifyRemovedMaintainer($maintainer, $package);
                }
            }
            // Accepting a transfer creates two log entries: one for the new maintainer (above), and
            // this one with the maintainers before and after.
            $this->getEM()->persist(AuditRecord::packageTransferred($package, $invitee, $previousMaintainers, array_values($package->getMaintainers()->toArray()), $invitation));
        }

        // The first user to accept completes the transfer:
        //  - Other users invited in the same transfer can still accept. They only join, no one else is removed.
        //  - The removed maintainers may have invited other users too. Those invitations are cancelled.
        if ($invitation->completesTransfer()) {
            $removedIds = array_map(static fn (User $user) => $user->getId(), $toRemove);
            foreach ($this->getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package) as $other) {
                if ($other === $invitation || $other->isExpired()) {
                    continue;
                }
                if ($other->completesTransfer()) {
                    $other->setMaintainersToRemove([]);
                } elseif ($other->invitedBy !== null && \in_array($other->invitedBy->getId(), $removedIds, true)) {
                    $this->cancelMaintainerInvitation($other, $invitee);
                }
            }
        }

        $this->getEM()->remove($invitation);
    }

    public function declineMaintainerInvitation(MaintainerInvitation $invitation): void
    {
        $this->getEM()->persist(AuditRecord::maintainerInvitationDeclined($invitation->package, $invitation->user));
        $this->getEM()->remove($invitation);
    }

    public function cancelMaintainerInvitation(MaintainerInvitation $invitation, ?User $actor): void
    {
        $this->getEM()->persist(AuditRecord::maintainerInvitationCancelled($invitation->package, $invitation->user, $actor));
        $this->getEM()->remove($invitation);
    }

    /**
     * @param bool $allowLastMaintainer true lets an admin remove the last maintainer. The package
     *                                  then has no maintainer until an invited user accepts.
     *
     * @throws MaintainerChangeException
     */
    public function removeMaintainer(Package $package, User $maintainer, ?User $actor, bool $allowLastMaintainer = false): bool
    {
        if (!$package->isMaintainer($maintainer)) {
            return false;
        }

        if (!$allowLastMaintainer && $package->getMaintainers()->count() <= 1) {
            throw new MaintainerChangeException('A package must keep at least one maintainer');
        }

        $package->getMaintainers()->removeElement($maintainer);
        $this->doctrine->getManager()->persist(AuditRecord::maintainerRemoved($package, $maintainer, $actor));
        if ($actor?->getId() !== $maintainer->getId()) {
            $this->notifyRemovedMaintainer($maintainer, $package);
        }

        // Cancels the open invitations that the removed maintainer sent, so that they do not let
        // anyone in later.
        foreach ($this->getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package) as $invitation) {
            if (!$invitation->isExpired() && $invitation->invitedBy?->getId() === $maintainer->getId()) {
                $this->cancelMaintainerInvitation($invitation, $actor);
            }
        }

        return true;
    }

    /**
     * Transfers the package to the users in $newMaintainers:
     *  - Current maintainers in the list stay.
     *  - Other users in the list are invited, unless they already have an open invitation.
     *  - Current maintainers who are not in the list are removed. If none of the current maintainers
     *    stay, they are removed only when the first invited user accepts.
     *  - Open invitations for users who are not in the list are cancelled.
     *
     * Does not send the emails. Flush first, then call sendMaintainerInvitationEmail() for each
     * invitation in the result.
     *
     * @param ?User       $actor                       null only with $byPackagistAdmin
     * @param array<User> $newMaintainers
     * @param bool        $removeCurrentMaintainersNow true removes the maintainers now, also when no
     *                                                 current maintainer stays. Only admins may use
     *                                                 it. The package then has no maintainer until
     *                                                 an invited user accepts.
     * @param bool        $byPackagistAdmin            true for the packagist:transfer-ownership
     *                                                 command. Its invitations skip the rate limit,
     *                                                 and removed maintainers get no email.
     *
     * @return array{removed: list<User>, invited: list<User>, invitations: list<MaintainerInvitation>, cancelled: list<User>, removalPending: list<User>}
     *
     * @throws MaintainerChangeException
     */
    public function transferPackageByInvitation(?User $actor, Package $package, array $newMaintainers, bool $removeCurrentMaintainersNow = false, bool $byPackagistAdmin = false): array
    {
        if (($actor === null) !== $byPackagistAdmin) {
            throw new \LogicException('A transfer needs either an acting user or $byPackagistAdmin');
        }

        $uniqueMaintainers = [];
        foreach ($newMaintainers as $user) {
            $uniqueMaintainers[$user->getId()] = $user;
        }
        $newMaintainers = array_values($uniqueMaintainers);

        $oldMaintainers = array_values($package->getMaintainers()->toArray());
        $oldIds = array_map(static fn (User $user) => $user->getId(), $oldMaintainers);
        $newIds = array_map(static fn (User $user) => $user->getId(), $newMaintainers);

        $kept = array_values(array_filter($oldMaintainers, static fn (User $user) => \in_array($user->getId(), $newIds, true)));
        $removed = array_values(array_filter($oldMaintainers, static fn (User $user) => !\in_array($user->getId(), $newIds, true)));
        $added = array_values(array_filter($newMaintainers, static fn (User $user) => !\in_array($user->getId(), $oldIds, true)));

        $invitations = [];
        foreach ($this->getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package) as $invitation) {
            $invitations[$invitation->user->getId()] = $invitation;
        }
        $removedIds = array_map(static fn (User $user) => $user->getId(), $removed);
        // Open invitations stay, except those from a removed maintainer. $actor sends these again.
        $keptInvitations = [];
        foreach ($newMaintainers as $user) {
            $invitation = $invitations[$user->getId()] ?? null;
            $inviterIsRemoved = \in_array($invitation?->invitedBy?->getId(), $removedIds, true);
            if ($invitation?->isAcceptable() && !$inviterIsRemoved) {
                $keptInvitations[$user->getId()] = $invitation;
            }
        }
        $toInvite = array_values(array_filter($added, static fn (User $user) => !isset($keptInvitations[$user->getId()])));

        $this->assertCanAddMaintainers(\count($kept) + \count($keptInvitations) + \count($toInvite), $toInvite, !$byPackagistAdmin);

        $cancelled = [];
        foreach ($invitations as $invitation) {
            if (!$invitation->isExpired() && !\in_array($invitation->user->getId(), $newIds, true)) {
                $this->cancelMaintainerInvitation($invitation, $actor);
                $cancelled[] = $invitation->user;
            }
        }

        // When no current maintainer stays, the removals wait for the first acceptance. The
        // invitations of this transfer carry the removals, and replace those of an earlier transfer.
        $removalPending = $kept || $removeCurrentMaintainersNow ? [] : $removed;
        foreach ($keptInvitations as $invitation) {
            $invitation->setMaintainersToRemove($removalPending);
        }
        $newInvitations = [];
        foreach ($toInvite as $invitee) {
            $invitation = $this->createInvitation($package, $invitee, $actor, $byPackagistAdmin, $invitations[$invitee->getId()] ?? null);
            $invitation->setMaintainersToRemove($removalPending);
            $newInvitations[] = $invitation;
        }

        if ($removalPending) {
            return ['removed' => [], 'invited' => $toInvite, 'invitations' => $newInvitations, 'cancelled' => $cancelled, 'removalPending' => $removalPending];
        }

        if ($removed) {
            foreach ($removed as $maintainer) {
                $package->getMaintainers()->removeElement($maintainer);
                if (!$byPackagistAdmin && $actor?->getId() !== $maintainer->getId()) {
                    $this->notifyRemovedMaintainer($maintainer, $package);
                }
            }
            $this->getEM()->persist(AuditRecord::packageTransferred($package, $actor, $oldMaintainers, $kept));
        }

        return ['removed' => $removed, 'invited' => $toInvite, 'invitations' => $newInvitations, 'cancelled' => $cancelled, 'removalPending' => []];
    }

    private function countMaintainersAndOpenInvitations(Package $package): int
    {
        $openInvitations = array_filter(
            $this->getEM()->getRepository(MaintainerInvitation::class)->findByPackage($package),
            static fn (MaintainerInvitation $invitation) => $invitation->isAcceptable(),
        );

        return $package->getMaintainers()->count() + \count($openInvitations);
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
}
