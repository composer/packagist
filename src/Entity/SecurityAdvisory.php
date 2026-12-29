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

use App\SecurityAdvisory\AdvisoryBlock;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\AdvisoryParser;
use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\Severity;
use App\Service\IdGenerator;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: 'App\Entity\SecurityAdvisoryRepository')]
#[ORM\Table(name: 'security_advisory')]
#[ORM\UniqueConstraint(name: 'source_remoteid_package_idx', columns: ['source', 'remoteId', 'packageName'])]
#[ORM\UniqueConstraint(name: 'package_name_cve_idx', columns: ['packageName', 'cve'])]
#[ORM\Index(name: 'package_name_idx', columns: ['packageName'])]
#[ORM\Index(name: 'updated_at_idx', columns: ['updatedAt'])]
class SecurityAdvisory
{
    public const string PACKAGIST_ORG = 'https://packagist.org';

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    private int $id;

    #[ORM\Column(type: 'string', unique: true)]
    private string $packagistAdvisoryId;

    #[ORM\Column(type: 'string')]
    private string $remoteId;

    #[ORM\Column(type: 'string')]
    private string $packageName;

    #[ORM\Column(type: 'string')]
    private string $title;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $link = null;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $cve = null;

    #[ORM\Column(type: 'text')]
    private string $affectedVersions;

    /** Set while the advisory must not be published (metadata, API), by a sync ({@see AdvisoryBlockReason}) or an admin */
    #[ORM\Column(nullable: true)]
    private ?string $blockedReason = null;

    /** Not persisted: what the last sync found broken, for the block notification */
    public private(set) ?AdvisoryBlock $syncBlock = null;

    #[ORM\Column(type: 'string')]
    private string $source;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $reportedAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $composerRepository = null;

    #[ORM\Column(nullable: true)]
    private ?Severity $severity = null;

    /**
     * @var Collection<int, SecurityAdvisorySource>&Selectable<int, SecurityAdvisorySource>
     */
    #[ORM\OneToMany(targetEntity: SecurityAdvisorySource::class, mappedBy: 'securityAdvisory', cascade: ['persist'], orphanRemoval: true)]
    private Collection $sources;

    /** Not persisted: set before removal so the audit log records a merge rather than a withdrawal */
    public ?SecurityAdvisory $mergedInto = null;

    public function __construct(RemoteSecurityAdvisory $advisory, string $source)
    {
        $this->sources = new ArrayCollection();

        $this->source = $source;
        $this->assignPackagistAdvisoryId();

        $this->updatedAt = new \DateTimeImmutable();

        $this->copyAdvisory($advisory, true);
        $this->addSource($advisory->id, $source, $advisory->severity, $advisory->aliases);
    }

    public function updateAdvisory(RemoteSecurityAdvisory $advisory): void
    {
        $source = $this->findSecurityAdvisorySource($advisory->source);
        if (null !== $source) {
            $this->refreshSource($source, $advisory);
        }

        $now = new \DateTimeImmutable();

        // Reapply source priority on sync in case the priority order is changed
        if (null !== $source && self::getSourcePriority($source->getSource()) > self::getSourcePriority($this->source)) {
            $this->source = $source->getSource();
            $this->updatedAt = $now;
        }

        $allSeverities = $this->sources->map(static fn (SecurityAdvisorySource $source): ?Severity => $source->getSeverity())->toArray();
        if ($advisory->severity && (!$this->severity || !\in_array($this->severity, $allSeverities, true))) {
            $this->updatedAt = $now;
            $this->severity = $advisory->severity;
        }

        // a CVE is often only assigned later, and is what users ignore advisories by, so any source may fill it in
        if (null === $this->cve && null !== $advisory->cve) {
            $this->updatedAt = $now;
            $this->cve = $advisory->cve;
        }

        if (!\in_array($advisory->source, [null, $this->source], true)) {
            return;
        }

        if (
            $this->remoteId !== $advisory->id
            || $this->packageName !== $advisory->packageName
            || $this->title !== $advisory->title
            || $this->link !== $advisory->link
            || $this->cve !== $this->resolveCve($advisory)
            || $this->reportedAt != $advisory->date
            || $this->composerRepository !== $advisory->composerRepository
            || ($this->severity !== $advisory->severity && $advisory->severity)
        ) {
            $this->updatedAt = $now;
        }

        $affectedVersions = $this->affectedVersions;
        $blockedReason = $this->blockedReason;
        $this->copyAdvisory($advisory, false);
        if ($affectedVersions !== $this->affectedVersions || $blockedReason !== $this->blockedReason) {
            $this->updatedAt = $now;
        }
    }

    private function copyAdvisory(RemoteSecurityAdvisory $advisory, bool $initialCopy): void
    {
        $this->remoteId = $advisory->id;
        $this->packageName = $advisory->packageName;
        $this->title = $advisory->title;
        $this->link = $advisory->link;
        $this->cve = $initialCopy ? $advisory->cve : $this->resolveCve($advisory);
        $this->affectedVersions = $advisory->affectedVersions;
        // a block an admin set stays until an admin lifts it
        if (null === $this->blockedReason || null !== AdvisoryBlockReason::tryFrom($this->blockedReason)) {
            $this->syncBlock = $advisory->getBlock();
            $this->blockedReason = $this->syncBlock?->reason->value;
        }
        $this->composerRepository = $advisory->composerRepository;

        // only update if the date is different to avoid ending up with a new datetime object which doctrine will want to update in the DB for nothing
        if ($initialCopy || $this->reportedAt != $advisory->date) {
            $this->reportedAt = $advisory->date;
        }

        if ($initialCopy && $advisory->severity) {
            $this->severity = $advisory->severity;
        }
    }

    /**
     * The main source's CVE. Without one, the current CVE is kept while another source still reports it: the
     * maintainer's copy often lacks the CVE assigned later, but a CVE no source reports anymore must go.
     */
    private function resolveCve(RemoteSecurityAdvisory $advisory): ?string
    {
        $cve = $this->getCve();
        if (null !== $advisory->cve || null === $cve) {
            return $advisory->cve;
        }

        foreach ($this->sources as $source) {
            if ($source->getSource() !== $advisory->source && \in_array(strtoupper($cve), AdvisoryParser::normalizeIdentifiers($source->getAliases()), true)) {
                return $cve;
            }
        }

        return null;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getPackagistAdvisoryId(): string
    {
        return $this->packagistAdvisoryId;
    }

    public function getRemoteId(): string
    {
        return $this->remoteId;
    }

    public function getPackageName(): string
    {
        return $this->packageName;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getLink(): ?string
    {
        return $this->link;
    }

    public function getCve(): ?string
    {
        // Cleanup invalid CVE ids stored in the database
        if (!AdvisoryParser::isValidCve($this->cve)) {
            $this->cve = null;
        }

        return $this->cve;
    }

    public function getReportedAt(): \DateTimeImmutable
    {
        return $this->reportedAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getAffectedVersions(): string
    {
        return $this->affectedVersions;
    }

    public function getBlockedReason(): ?string
    {
        return $this->blockedReason;
    }

    public function isBlocked(): bool
    {
        return null !== $this->blockedReason;
    }

    public function isAutomaticallyBlocked(): bool
    {
        return null !== $this->blockedReason && null !== AdvisoryBlockReason::tryFrom($this->blockedReason);
    }

    public function block(string $reason): void
    {
        $this->blockedReason = $reason;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function unblock(): void
    {
        $this->blockedReason = null;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function calculateDifferenceScore(RemoteSecurityAdvisory $advisory): int
    {
        // Regard advisories where a global identifier (CVE, GHSA, ...) + package name match as identical as the remaining data on GitHub and FriendsOfPhp can be quite different
        if ($advisory->packageName === $this->getPackageName() && array_intersect($advisory->getIdentifiers(), $this->getIdentifiers()) !== []) {
            return 0;
        }

        $score = 0;
        if ($advisory->id !== $this->getRemoteId() && $this->getSource() === $advisory->source) {
            $score++;
        }

        if ($advisory->packageName !== $this->getPackageName()) {
            $score += 99;
        }

        if ($advisory->title !== $this->getTitle()) {
            $increase = 1;

            // Do not increase the score if the title was just renamed to add a CVE e.g. from CVE-2022-xxx to CVE-2022-99999999
            if (AdvisoryParser::titleWithoutCve($this->getTitle()) === AdvisoryParser::titleWithoutCve($advisory->title)) {
                $increase = 0;
            }

            $score += $increase;
        }

        if ($advisory->link !== $this->getLink() && !\in_array($this->getLink(), $advisory->references, true)) {
            $score++;
        }

        if ($advisory->cve !== $this->getCve()) {
            $score++;

            // CVE ID changed from not null to different not-null value
            if ($advisory->cve !== null && $this->getCve() !== null) {
                $score += 99;
            }
        }

        if ($advisory->affectedVersions !== $this->getAffectedVersions()) {
            $score++;
        }

        if ($advisory->composerRepository !== $this->composerRepository) {
            $score++;
        }

        if ($advisory->date != $this->reportedAt) {
            $score++;
        }

        return $score;
    }

    private function assignPackagistAdvisoryId(): void
    {
        $this->packagistAdvisoryId = IdGenerator::generateSecurityAdvisoryId();
    }

    public function getSeverity(): ?Severity
    {
        return $this->severity;
    }

    public function hasSources(): bool
    {
        return !$this->sources->isEmpty();
    }

    /**
     * @param list<string> $aliases
     */
    public function addSource(string $remoteId, string $source, ?Severity $severity, array $aliases = []): void
    {
        if (null === $this->getSourceRemoteId($source)) {
            $this->sources->add(new SecurityAdvisorySource($this, $remoteId, $source, $severity, $aliases));
            $this->updatedAt = new \DateTimeImmutable();

            if (self::getSourcePriority($source) > self::getSourcePriority($this->source)) {
                $this->source = $source;
                $this->remoteId = $remoteId;
            }
        }
    }

    /**
     * FriendsOfPHP is curated by PHP developers and can override the maintainers' repository advisory.
     * The maintainer's advisory takes precedence over the GitHub Advisory Database.
     */
    private static function getSourcePriority(string $sourceName): int
    {
        return match (true) {
            FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME === $sourceName => 3,
            GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME === $sourceName => 2,
            GitHubSecurityAdvisoriesSource::SOURCE_NAME === $sourceName => 1,
            default => 0,
        };
    }

    /**
     * Global identifiers (CVE, GHSA, ...) of this advisory across all its sources
     *
     * @return list<string>
     */
    public function getIdentifiers(): array
    {
        $identifiers = [$this->getCve()];
        foreach ($this->sources as $source) {
            array_push($identifiers, ...$source->getAliases());
        }

        return AdvisoryParser::normalizeIdentifiers($identifiers);
    }

    /**
     * Takes over the sources of an advisory describing the same vulnerability. The caller must
     * delete $other (and flush) first, as its unique keys may be reused here. If a source gets
     * promoted to main source, its data is copied on its next {@see self::updateAdvisory()}.
     */
    public function absorbSources(SecurityAdvisory $other): void
    {
        foreach ($other->getSources() as $source) {
            $this->addSource($source->getRemoteId(), $source->getSource(), $source->getSeverity(), $source->getAliases());
        }

        $this->updatedAt = new \DateTimeImmutable();
    }

    public function refreshSource(SecurityAdvisorySource $source, RemoteSecurityAdvisory $advisory): void
    {
        if ($source->update($advisory)) {
            $this->updatedAt = new \DateTimeImmutable();
        }
    }

    public function removeSource(string $sourceName): bool
    {
        foreach ($this->sources as $source) {
            if ($source->getSource() === $sourceName) {
                $this->sources->removeElement($source);
                $this->updatedAt = new \DateTimeImmutable();

                // Removing the main source that is used synchronize all the data needs "promote" a new source to make sure the advisory keeps getting updated
                if ($sourceName === $this->source) {
                    $newMainSource = null;
                    foreach ($this->sources as $candidate) {
                        if (null === $newMainSource || self::getSourcePriority($candidate->getSource()) > self::getSourcePriority($newMainSource->getSource())) {
                            $newMainSource = $candidate;
                        }
                    }
                    if (null !== $newMainSource) {
                        $this->remoteId = $newMainSource->getRemoteId();
                        $this->source = $newMainSource->getSource();
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, SecurityAdvisorySource>&Selectable<int, SecurityAdvisorySource>
     */
    public function getSources(): Collection
    {
        return $this->sources;
    }

    public function getSourceRemoteId(string $source): ?string
    {
        foreach ($this->sources as $advisorySource) {
            if ($advisorySource->getSource() === $source) {
                return $advisorySource->getRemoteId();
            }
        }

        return null;
    }

    public function setupSource(): void
    {
        if (!$this->getSourceRemoteId($this->source)) {
            $this->addSource($this->remoteId, $this->source, null);
        }
    }

    public function findSecurityAdvisorySource(string $search): ?SecurityAdvisorySource
    {
        foreach ($this->sources as $source) {
            if ($source->getSource() === $search) {
                return $source;
            }
        }

        return null;
    }
}
