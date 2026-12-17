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

use App\Log\ActorLabel;
use App\Package\Git\RepositoryNotFoundException;
use App\Package\RemoteRepositoryIdentity;
use App\Package\VcsRepositoryFactory;
use App\Util\HttpDownloaderOptionsFactory;
use App\Validator\Copyright;
use App\Validator\PopularPackageSafety;
use App\Validator\TypoSquatters;
use App\Validator\UniquePackage;
use App\Validator\ValidPackageRepository;
use App\Validator\VendorWritable;
use Composer\IO\NullIO;
use Composer\Pcre\Preg;
use Composer\Repository\Vcs\GitHubDriver;
use Composer\Repository\Vcs\VcsDriverInterface;
use Composer\Util\HttpDownloader;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

enum PackageFreezeReason: string
{
    case Spam = 'spam';
    case Malware = 'malware';
    case RemoteIdMismatch = 'remote_id';
    case Gone = 'gone';
    case Temporary = 'temporary';

    public function translationKey(): string
    {
        return 'freezing_reasons.'.$this->value;
    }

    /**
     * Whether the package should be hidden from the public entirely: skipped by the dumper, removed
     * from the search index, and 404'd on the package page/API. Gentle freezes (a moving/gone
     * canonical repo, or a temporary hold) keep their metadata served — they are just not updated.
     */
    public function suppressesPackage(): bool
    {
        return \in_array($this, self::suppressingCases(), true);
    }

    /**
     * The freeze reasons that suppress a package (hide it from the public).
     *
     * @return list<self>
     */
    public static function suppressingCases(): array
    {
        return [self::Spam, self::Malware];
    }

    /**
     * The backing string values of the suppressing freeze reasons, for raw SQL (DBAL) IN/NOT IN
     * clauses where enum instances cannot be bound directly.
     *
     * @return list<string>
     */
    public static function suppressingValues(): array
    {
        return array_map(static fn (self $reason): string => $reason->value, self::suppressingCases());
    }

    /**
     * The complement of the suppressing reasons: a suppressed package 404s even for its maintainer.
     *
     * @return list<self>
     */
    public static function appealableCases(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $reason): bool => !$reason->suppressesPackage()));
    }

    /**
     * Freeze reasons a package moderator may apply through the UI, given whether they hold
     * ROLE_DISABLE_PACKAGES. Gone is offered here as well as being crawler-set, for repos which are
     * gone in a way the 404 detection cannot conclude on its own. Excludes RemoteIdMismatch, which
     * is set by the crawler only, never chosen by a human.
     *
     * @return list<self>
     */
    public static function casesForRole(bool $mayDisablePackages): array
    {
        return $mayDisablePackages ? [self::Spam, self::Malware, self::Gone, self::Temporary] : [];
    }
}

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 *
 * @phpstan-import-type VersionArray from Version
 */
#[ORM\Entity(repositoryClass: 'App\Entity\PackageRepository')]
#[ORM\Table(name: 'package')]
#[ORM\UniqueConstraint(name: 'package_name_idx', columns: ['name'])]
#[ORM\Index(name: 'indexed_idx', columns: ['indexedAt'])]
#[ORM\Index(name: 'crawled_idx', columns: ['crawledAt'])]
#[ORM\Index(name: 'repository_idx', columns: ['repository'])]
#[ORM\Index(name: 'remoteid_idx', columns: ['remoteId'])]
#[ORM\Index(name: 'advisory_monorepo_idx', columns: ['advisoryMonorepoId'])]
#[ORM\Index(name: 'dumped2_requested_crawled_frozen_idx', columns: ['dumpedAtV2', 'dumpRequestedAt', 'crawledAt', 'frozen'])]
#[ORM\Index(name: 'dump_requested_idx', columns: ['dumpRequestedAt'])]
#[ORM\Index(name: 'vendor_idx', columns: ['vendor'])]
#[ORM\Index(name: 'frozen_idx', columns: ['frozen'])]
#[ORM\Index(name: 'type_frozen_idx', columns: ['type', 'frozen'])]
#[UniquePackage(groups: ['Create'])]
#[VendorWritable(groups: ['Create'])]
#[ValidPackageRepository(groups: ['Update', 'Default'])]
#[TypoSquatters(groups: ['Create'])]
#[Copyright(groups: ['Create'])]
#[PopularPackageSafety(groups: ['Update'])]
class Package
{
    public const AUTO_NONE = 0;
    public const AUTO_MANUAL_HOOK = 1;
    public const AUTO_GITHUB_HOOK = 2;

    public const int MAX_MAINTAINERS = 10;

    /** Stored as {@see $remoteOwnerId} for a repository that was deleted before its owner was known */
    public const string REMOTE_OWNER_GONE = 'gone';

    public const string PACKAGE_NAME_REGEX = '[a-zA-Z0-9]++(?:[_.-]?[a-zA-Z0-9]++)*+/[a-zA-Z0-9]++(?:[_.-]?[a-zA-Z0-9]++)*+';
    public const string PACKAGE_NAME_OR_EXT_REGEX = '(?:[a-zA-Z0-9]++(?:[_.-]?[a-zA-Z0-9]++)*+/[a-zA-Z0-9]++(?:[_.-]?[a-zA-Z0-9]++)*+|ext-[A-Za-z0-9_.-]+)';
    // This is needed if you have `.{_format}` or similar following the regex, as the regex above will eat up the trailing format
    public const string LENIENT_PACKAGE_NAME_REGEX = '[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?';

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    private int $id;

    /**
     * Unique package name
     */
    #[ORM\Column(length: 191)]
    private string $name = '';

    #[ORM\Column(length: 191)]
    private string $vendor = '';

    #[ORM\Column(nullable: true)]
    private ?string $type = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $language = null;

    #[ORM\Column(type: 'integer', nullable: true, name: 'github_stars')]
    private ?int $gitHubStars = null;

    #[ORM\Column(type: 'integer', nullable: true, name: 'github_watches')]
    private ?int $gitHubWatches = null;

    #[ORM\Column(type: 'integer', nullable: true, name: 'github_forks')]
    private ?int $gitHubForks = null;

    #[ORM\Column(type: 'integer', nullable: true, name: 'github_open_issues')]
    private ?int $gitHubOpenIssues = null;

    /**
     * @var Collection<int, Version>&Selectable<int, Version>
     */
    #[ORM\OneToMany(targetEntity: Version::class, mappedBy: 'package')]
    private Collection $versions;

    /**
     * @var Collection<int, User>&Selectable<int, User>
     */
    #[ORM\ManyToMany(targetEntity: User::class, inversedBy: 'packages')]
    #[ORM\JoinTable(name: 'maintainers_packages')]
    private Collection $maintainers;

    #[ORM\Column]
    #[Assert\NotBlank(groups: ['Update', 'Default'])]
    private string $repository;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $crawledAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $indexedAt = null;

    /**
     * The latest change to the GitHub repository's own advisories that was fetched, see GitHubRepositorySecurityAdvisoriesSource::getChangeKey()
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $repositoryAdvisoriesChangeKey = null;

    // Keep the GitHub id pinned while the default branch declares the same support.source.
    #[ORM\Column(nullable: true)]
    public private(set) ?string $advisoryMonorepoName = null;

    #[ORM\Column(type: 'bigint', nullable: true)]
    public private(set) ?int $advisoryMonorepoId = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $monorepoAdvisoriesChangeKey = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dumpedAtV2 = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $dumpRequestedAt = null;

    /**
     * @var Collection<int, Download>&Selectable<int, Download>
     */
    #[ORM\OneToMany(targetEntity: Download::class, mappedBy: 'package')]
    private Collection $downloads;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $remoteId = null;

    /**
     * Host id of the account owning the repository behind {@see $remoteId}, as account names can be re-registered,
     * or {@see self::REMOTE_OWNER_GONE}
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    public private(set) ?string $remoteOwnerId = null;

    /**
     * @var int one of self::AUTO_*
     */
    #[ORM\Column(type: 'smallint')]
    private int $autoUpdated = 0;

    #[ORM\Column(type: 'boolean')]
    private bool $abandoned = false;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $replacementPackage = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $updateFailureNotified = false;

    /**
     * First of a run of update failures that escalate to a gone freeze if they persist, cleared once the repository is reachable again
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $unreachableSince = null;

    /**
     * If set, the content is the reason for being marked suspicious
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $suspect = null;

    /**
     * If set, the content is the reason for being frozen
     */
    #[ORM\Column(nullable: true)]
    private ?PackageFreezeReason $frozen = null;

    /**
     * @internal
     *
     * @var true|VcsDriverInterface|null
     */
    public VcsDriverInterface|bool|null $vcsDriver = true;
    /**
     * @internal
     */
    public ?string $vcsDriverError = null;

    /**
     * @var array<string, Version>|null lookup table for versions
     */
    private ?array $cachedVersions = null;

    /**
     * Transient (not persisted): optional reasons carried into PackageListener::preRemove so the
     * PackageDeleted audit record can document why a package was deleted.
     */
    private ?string $auditDeletionReason = null;

    /**
     * Transient (not persisted): admin-only deletion reason. Never shown publicly (audit log view
     * restricted to ROLE_AUDITOR), may contain private notes/PII.
     */
    private ?string $auditDeletionInternalReason = null;

    /**
     * Transient (not persisted): the user a moderator assigned the package to at submission time.
     * Only ever set through the admin-gated form field, and it is what waives the vendor ownership
     * check in VendorWritableValidator.
     */
    private ?User $submittedOnBehalfOf = null;

    /**
     * Transient (not persisted): audit actor label used when no user is logged in, e.g.
     * 'packagist-admin' for (un)freezes done from the CLI. Defaults to 'automation' in the audit record.
     */
    public ?ActorLabel $auditActorFallback = null;

    /**
     * Transient (not persisted): admin-only explanation of a freeze, e.g. the update error or a moderator's notes
     */
    public ?string $auditFreezeInternalReason = null;

    public function __construct()
    {
        $this->versions = new ArrayCollection();
        $this->maintainers = new ArrayCollection();
        $this->downloads = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function setAuditDeletionReason(?string $reason): void
    {
        $this->auditDeletionReason = $reason;
    }

    public function getAuditDeletionReason(): ?string
    {
        return $this->auditDeletionReason;
    }

    public function setAuditDeletionInternalReason(?string $reason): void
    {
        $this->auditDeletionInternalReason = $reason;
    }

    public function getAuditDeletionInternalReason(): ?string
    {
        return $this->auditDeletionInternalReason;
    }

    public function setSubmittedOnBehalfOf(?User $user): void
    {
        // clearing the collection on a managed package would delete every maintainers_packages row
        // without any audit trail, so this is submission-time only
        if (isset($this->id)) {
            throw new \LogicException('setSubmittedOnBehalfOf() can only be used on a package that is not persisted yet');
        }

        $this->submittedOnBehalfOf = $user;

        // swap ownership here rather than in the controller so the fetch-info check step and the
        // real submit validate the same maintainer
        if ($user !== null) {
            $this->maintainers->clear();
            $this->addMaintainer($user);
        }
    }

    public function getSubmittedOnBehalfOf(): ?User
    {
        return $this->submittedOnBehalfOf;
    }

    /**
     * @param VersionRepository|array<string,VersionArray> $versionRepo Version repo or an already array-ified version dataset
     *
     * @return array{
     *     name: string,
     *     description: string|null,
     *     time: truthy-string,
     *     maintainers: list<array{name: string, avatar_url: string}>,
     *     versions: array<string, VersionArray>,
     *     type: string|null,
     *     repository: string,
     *     github_stars: int|null,
     *     github_watchers: int|null,
     *     github_forks: int|null,
     *     github_open_issues: int|null,
     *     language: string|null,
     *     abandoned?: string|true,
     * }
     */
    public function toArray(VersionRepository|array $versionRepo, bool $serializeForApi = false): array
    {
        $maintainers = [];
        foreach ($this->getMaintainers() as $maintainer) {
            $maintainers[] = $maintainer->toArray();
        }

        if (\is_array($versionRepo)) {
            $versions = $versionRepo;
        } else {
            $versions = [];
            $partialVersions = $this->getInstallableVersions();
            while ($partialVersions) {
                $versionRepo->getEntityManager()->clear();

                $slice = array_splice($partialVersions, 0, 100);
                $fullVersions = $versionRepo->refreshVersions($slice);
                $versionData = $versionRepo->getVersionData(array_map(static function ($v) {
                    return $v->getId();
                }, $fullVersions));
                $versions = array_merge($versions, $versionRepo->detachToArray($fullVersions, $versionData, $serializeForApi));
            }
        }

        $data = [
            'name' => $this->getName(),
            'description' => $this->getDescription(),
            'time' => $this->getCreatedAt()->format('c'),
            'maintainers' => $maintainers,
            'versions' => $versions,
            'type' => $this->getType(),
            'repository' => $this->getRepository(),
            'github_stars' => $this->getGitHubStars(),
            'github_watchers' => $this->getGitHubWatches(),
            'github_forks' => $this->getGitHubForks(),
            'github_open_issues' => $this->getGitHubOpenIssues(),
            'language' => $this->getLanguage(),
        ];

        if ($this->isAbandoned()) {
            $data['abandoned'] = $this->getReplacementPackage() ?? true;
        }

        return $data;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
        $this->vendor = Preg::replace('{/.*$}', '', $this->name);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get vendor prefix
     */
    public function getVendor(): string
    {
        return $this->vendor;
    }

    /**
     * @return array<string>|null Vendor and package name
     */
    public function getGitHubComponents(): ?array
    {
        if (Preg::isMatchStrictGroups('{^(?:git://|git@|https?://)github.com[:/]([^/]+)/(.+?)(?:\.git|/)?$}i', $this->getRepository(), $match)) {
            return $match;
        }

        return null;
    }

    /**
     * @return array<string>|null Vendor and package name
     */
    public function getGitLabComponents(): ?array
    {
        if (Preg::isMatchStrictGroups('{^(?:git://|git@|https?://)gitlab.com[:/]([^/]+)/(.+?)(?:\.git|/)?$}i', $this->getRepository(), $match)) {
            return $match;
        }

        return null;
    }

    public function isGitHub(): bool
    {
        return (bool) $this->getGitHubComponents();
    }

    public function isGitLab(): bool
    {
        return (bool) $this->getGitLabComponents();
    }

    /**
     * Get package name without vendor
     */
    public function getPackageName(): string
    {
        return Preg::replace('{^[^/]*/}', '', $this->name);
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setLanguage(string $language): void
    {
        $this->language = $language;
    }

    public function getLanguage(): ?string
    {
        return $this->language;
    }

    public function setGitHubStars(?int $val): void
    {
        $this->gitHubStars = $val;
    }

    public function getGitHubStars(): ?int
    {
        return $this->gitHubStars;
    }

    public function getGitHubStarsUrl(): ?string
    {
        if ($this->isGitHub()) {
            return $this->getBrowsableRepository().'/stargazers';
        }
        if ($this->isGitLab()) {
            return $this->getBrowsableRepository().'/-/starrers';
        }

        return null;
    }

    public function setGitHubWatches(?int $val): void
    {
        $this->gitHubWatches = $val;
    }

    public function getGitHubWatches(): ?int
    {
        return $this->gitHubWatches;
    }

    public function setGitHubForks(?int $val): void
    {
        $this->gitHubForks = $val;
    }

    public function getGitHubForks(): ?int
    {
        return $this->gitHubForks;
    }

    public function getGitHubForksUrl(): ?string
    {
        if ($this->isGitHub()) {
            return $this->getBrowsableRepository().'/forks';
        }
        if ($this->isGitLab()) {
            return $this->getBrowsableRepository().'/-/forks';
        }

        return null;
    }

    public function setGitHubOpenIssues(?int $val): void
    {
        $this->gitHubOpenIssues = $val;
    }

    public function getGitHubOpenIssues(): ?int
    {
        return $this->gitHubOpenIssues;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * The rewrites setRepository() applies before storing, without its network probe.
     */
    public static function normalizeRepositoryUrl(string $repoUrl): string
    {
        $repoUrl = Preg::replace('{^git@github.com:}i', 'https://github.com/', $repoUrl);
        $repoUrl = Preg::replace('{^git://github.com/}i', 'https://github.com/', $repoUrl);
        $repoUrl = Preg::replace('{^(https://github.com/.*?)\.git$}i', '$1', $repoUrl);
        $repoUrl = Preg::replace('{^(https://github.com/.*?)/$}i', '$1', $repoUrl);
        // support urls like https://github.com/foo/bar/tree/main/baz or other sub-URLs in a repo
        $repoUrl = Preg::replace('{^(https://github.com/[^/]+/[^/]++).+$}i', '$1', $repoUrl);

        $repoUrl = Preg::replace('{^git@gitlab.com:}i', 'https://gitlab.com/', $repoUrl);
        $repoUrl = Preg::replace('{^https?://(?:www\.)?gitlab\.com/(.*?)\.git$}i', 'https://gitlab.com/$1', $repoUrl);

        $repoUrl = Preg::replace('{^git@+(?:ssh\.)?bitbucket.org:}i', 'https://bitbucket.org/', $repoUrl);
        $repoUrl = Preg::replace('{^ssh://git@(?:ssh\.)?bitbucket.org/}i', 'https://bitbucket.org/', $repoUrl);
        $repoUrl = Preg::replace('{^bitbucket.org:}i', 'https://bitbucket.org/', $repoUrl);
        $repoUrl = Preg::replace('{^https://[a-z0-9_-]*@bitbucket.org/}i', 'https://bitbucket.org/', $repoUrl);
        $repoUrl = Preg::replace('{^(https://bitbucket.org/[^/]+/[^/]+)/src/[^.]+}i', '$1.git', $repoUrl);

        // normalize protocol case
        $repoUrl = Preg::replaceCallbackStrictGroups('{^(https?|git|svn)://}i', static fn ($match) => strtolower($match[1]).'://', $repoUrl);

        return $repoUrl;
    }

    public function setRepository(string $repoUrl): void
    {
        $this->vcsDriver = null;

        $repoUrl = self::normalizeRepositoryUrl($repoUrl);

        $this->repository = $repoUrl;
        $this->setRemoteId(null);
        $this->unreachableSince = null;

        // prevent local filesystem URLs
        if (Preg::isMatch('{^(\.|[a-z]:|/|file:)}i', $repoUrl)) {
            return;
        }

        // only https is supported, ValidPackageRepositoryValidator reports anything else
        if (!str_starts_with($repoUrl, 'https://')) {
            return;
        }

        // avoid user@host URLs
        if (Preg::isMatch('{https?://.+@}', $repoUrl)) {
            return;
        }

        // validate that this is a somewhat valid URL
        if (!Preg::isMatch('{^([a-z0-9][^@\s]+@[a-z0-9-_.]+:\S+ | [a-z0-9]+://\S+)$}Dx', $repoUrl)) {
            return;
        }

        // block env vars & ~ prefixes
        if (Preg::isMatch('{^[%$~]}', $repoUrl)) {
            return;
        }

        try {
            $io = new NullIO();
            $config = VcsRepositoryFactory::createConfig();
            $io->loadConfiguration($config);
            $httpDownloader = new HttpDownloader($io, $config, HttpDownloaderOptionsFactory::getOptions());
            $repository = VcsRepositoryFactory::create($this->repository, $io, $config, $httpDownloader);

            $driver = $this->vcsDriver = $repository->getDriver();
            if (!$driver) {
                return;
            }
            $information = $driver->getComposerInformation($driver->getRootIdentifier());
            if (!isset($information['name']) || !\is_string($information['name'])) {
                return;
            }
            if ('' === $this->name) {
                $this->setName(trim($information['name']));
            }
            if ($driver instanceof GitHubDriver) {
                $this->repository = $driver->getRepositoryUrl();
            }
            if ($identity = RemoteRepositoryIdentity::fromDriver($driver)) {
                $this->setRemoteId($identity->remoteId, $identity->ownerId);
            }

            // when a package URL is updated to a new one we should assume it is now valid and not gone anymore
            if ($this->isFrozen() && $this->getFreezeReason() === PackageFreezeReason::Gone) {
                $this->unfreeze();
            }
        } catch (RepositoryNotFoundException) {
            // reported as no valid repository found, like a URL no driver supports
        } catch (\Exception $e) {
            $e = VcsRepositoryFactory::unwrapDisabledGitFallback($e);
            $this->vcsDriverError = '['.$e::class.'] '.$e->getMessage();
        }
    }

    /**
     * Follows the same repository to the URL its host now serves it at, unlike {@see setRepository()} keeping its remote id
     */
    public function moveRepositoryTo(string $url): void
    {
        $this->vcsDriver = null;
        $this->repository = self::normalizeRepositoryUrl($url);
    }

    /**
     * Get repository
     *
     * @return string $repository
     */
    public function getRepository(): string
    {
        return $this->repository;
    }

    /**
     * Get a user-browsable version of the repository URL
     *
     * @return string $repository
     */
    public function getBrowsableRepository(): string
    {
        if (Preg::isMatch('{(://|@)bitbucket.org[:/]}i', $this->repository)) {
            return Preg::replace('{^(?:git@|https://|git://)bitbucket.org[:/](.+?)(?:\.git)?$}i', 'https://bitbucket.org/$1', $this->repository);
        }

        if (Preg::isMatch('{(://|@)github.com[:/]}i', $this->repository)) {
            return Preg::replace('{^(git://github.com/|git@github.com:)}', 'https://github.com/', $this->repository);
        }

        if (Preg::isMatch('{(://|@)gitlab.com[:/]}i', $this->repository)) {
            return Preg::replace('{^(git://gitlab.com/|git@gitlab.com:)}', 'https://gitlab.com/', $this->repository);
        }

        return $this->repository;
    }

    public function addVersion(Version $version): void
    {
        $this->versions[] = $version;
    }

    /**
     * @return Collection<int, Version>&Selectable<int, Version>
     */
    public function getVersions(): Collection
    {
        return $this->versions;
    }

    /**
     * The versions that belong in metadata and on the public JSON endpoint, see Version::isInstallable().
     *
     * @return list<Version>
     */
    public function getInstallableVersions(): array
    {
        return array_values(array_filter(
            $this->versions->toArray(),
            static fn (Version $v): bool => $v->isInstallable(),
        ));
    }

    public function getVersion(string $normalizedVersion): ?Version
    {
        if (null === $this->cachedVersions) {
            $this->cachedVersions = [];
            foreach ($this->getVersions() as $version) {
                $this->cachedVersions[strtolower($version->getNormalizedVersion())] = $version;
            }
        }

        if (isset($this->cachedVersions[strtolower($normalizedVersion)])) {
            return $this->cachedVersions[strtolower($normalizedVersion)];
        }

        return null;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
        $this->setUpdateFailureNotified(false);
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function wasUpdatedInTheLast24Hours(): bool
    {
        return $this->updatedAt && $this->updatedAt > new \DateTimeImmutable('-24 hours');
    }

    public function getRepositoryAdvisoriesChangeKey(): ?string
    {
        return $this->repositoryAdvisoriesChangeKey;
    }

    public function setRepositoryAdvisoriesChangeKey(?string $changeKey): void
    {
        $this->repositoryAdvisoriesChangeKey = $changeKey;
    }

    public function setCrawledAt(?\DateTimeImmutable $crawledAt): void
    {
        $this->crawledAt = $crawledAt;
    }

    public function getCrawledAt(): ?\DateTimeImmutable
    {
        return $this->crawledAt;
    }

    public function setIndexedAt(?\DateTimeImmutable $indexedAt): void
    {
        $this->indexedAt = $indexedAt;
    }

    public function getIndexedAt(): ?\DateTimeImmutable
    {
        return $this->indexedAt;
    }

    /**
     * For tests only — V2Dumper records dump times in bulk SQL, production code marks via
     * markForDump() / forceDump(). Not nullable as a null dumpedAtV2 means "re-write no matter what".
     */
    public function setDumpedAtV2(\DateTimeImmutable $dumpedAt): void
    {
        $this->dumpedAtV2 = $dumpedAt;
    }

    public function getDumpedAtV2(): ?\DateTimeImmutable
    {
        return $this->dumpedAtV2;
    }

    /**
     * Request a fresh metadata dump.
     *
     * Deliberately does not touch dumpedAtV2, which V2Dumper writes once at the end of a run: nulling
     * it here would let an in-flight dump overwrite the mark and lose it. Recording the request
     * separately keeps marking monotonic, so a mark landing mid-run survives.
     */
    public function markForDump(): void
    {
        $this->dumpRequestedAt = new \DateTimeImmutable();
    }

    /**
     * Request a dump that re-writes the files even if their content is byte-identical, which busts the
     * CDN cache and can shake a stuck storage replication loose. Use it for the deliberate "make it
     * publish again" paths — a manual update, an unfreeze, a version being pulled or restored, and so
     * on — not for ordinary content changes, which markForDump() covers at a fraction of the cost.
     *
     * The null dumpedAtV2 is what V2Dumper reads as "write this no matter what". Nulling is
     * destructive, so this marks as well, or an in-flight dump run would overwrite the null and lose
     * the request. That race can still cost the forcing itself, but never the re-dump.
     */
    public function forceDump(): void
    {
        $this->dumpedAtV2 = null;
        $this->markForDump();
    }

    public function getDumpRequestedAt(): ?\DateTimeImmutable
    {
        return $this->dumpRequestedAt;
    }

    /**
     * Whether the next dump must re-write the files even if their content is unchanged. See forceDump().
     */
    public function isDumpForced(): bool
    {
        return $this->dumpedAtV2 === null;
    }

    /**
     * Whether something requested a re-dump since the package was last dumped.
     *
     * Deliberately NOT a mirror of PackageRepository::getStalePackagesForDumpingV2(), which also sweeps
     * in packages whose crawledAt is newer than their dump. Folding that clause in here would make
     * every package "requested" and the metadata_dump.file{requested} tag useless.
     */
    public function isDumpRequested(): bool
    {
        return $this->dumpedAtV2 === null
            || ($this->dumpRequestedAt !== null && $this->dumpRequestedAt >= $this->dumpedAtV2);
    }

    public function addMaintainer(User $maintainer): void
    {
        $this->maintainers[] = $maintainer;
    }

    /**
     * @return Collection<int, User>&Selectable<int, User>
     */
    public function getMaintainers(): Collection
    {
        return $this->maintainers;
    }

    public function isMaintainer(?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return $this->maintainers->contains($user);
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function getInstallCommand(?Version $version = null): string
    {
        if ($this->isPiePackage()) {
            return 'pie install '.$this->getName();
        }

        $command = 'create-project';

        if ('project' !== $this->getType()) {
            $command = 'require';

            if (null !== $version && $version->hasDevTag()) {
                $command .= ' --dev';
            }
        }

        return \sprintf('composer %s %s', $command, $this->getName());
    }

    public function isPiePackage(): bool
    {
        return \in_array($this->getType(), ['php-ext', 'php-ext-zend'], true);
    }

    /**
     * Whether the repository was found deleted while backfilling remote ids, so a new one must not be adopted blindly
     */
    public function isRemoteRepositoryGone(): bool
    {
        return self::REMOTE_OWNER_GONE === $this->remoteOwnerId;
    }

    public function setRemoteId(?string $remoteId, ?string $ownerId = null): void
    {
        if ($this->remoteId !== $remoteId) {
            $this->setAdvisoryMonorepo(null, null);
        }
        $this->remoteId = $remoteId;
        $this->remoteOwnerId = null === $remoteId ? null : $ownerId;
    }

    public function setAdvisoryMonorepo(?string $name, ?int $id): void
    {
        $this->advisoryMonorepoName = $name;
        $this->advisoryMonorepoId = $id;
        $this->monorepoAdvisoriesChangeKey = null;
    }

    public function getRemoteId(): ?string
    {
        return $this->remoteId;
    }

    /**
     * @param self::AUTO_* $autoUpdated
     */
    public function setAutoUpdated(int $autoUpdated): void
    {
        $this->autoUpdated = $autoUpdated;
    }

    /**
     * @return self::AUTO_*
     */
    public function getAutoUpdated(): int
    {
        \assert(\in_array($this->autoUpdated, [self::AUTO_NONE, self::AUTO_MANUAL_HOOK, self::AUTO_GITHUB_HOOK], true));

        return $this->autoUpdated;
    }

    /**
     * Get autoUpdated
     */
    public function isAutoUpdated(): bool
    {
        return $this->autoUpdated > 0;
    }

    /**
     * Set updateFailureNotified
     */
    public function setUpdateFailureNotified(bool $updateFailureNotified): void
    {
        $this->updateFailureNotified = $updateFailureNotified;
    }

    /**
     * Get updateFailureNotified
     */
    public function isUpdateFailureNotified(): bool
    {
        return $this->updateFailureNotified;
    }

    public function setSuspect(?string $reason): void
    {
        $this->suspect = $reason;
    }

    public function isSuspect(): bool
    {
        return null !== $this->suspect;
    }

    public function getSuspect(): ?string
    {
        return $this->suspect;
    }

    /**
     * Freezing a package means it will not be updated anymore nor will its metadata be dumped
     */
    public function freeze(PackageFreezeReason $reason, ?string $internalReason = null): void
    {
        $this->frozen = $reason;
        $this->auditFreezeInternalReason = $internalReason;
        // force re-indexing for suppressed packages to ensure they get deleted from the search index
        if ($reason->suppressesPackage()) {
            $this->setIndexedAt(null);
        }
    }

    /**
     * @param string|null $confirmedRemoteId for a remote id mismatch, the id to keep instead of adopting whatever the next crawl finds
     */
    public function unfreeze(?string $confirmedRemoteId = null): void
    {
        if ($this->frozen === PackageFreezeReason::RemoteIdMismatch) {
            $this->setRemoteId($confirmedRemoteId);
        }
        $this->frozen = null;
        $this->setCrawledAt(null);
        $this->unreachableSince = null;
        // Forcing regardless of the freeze reason: a suppressing freeze purged the published metadata,
        // so it has to be written out again even though the content did not change. For the gentle
        // reasons the re-write is redundant, but cheap insurance on a handful of packages.
        $this->forceDump();
    }

    public function isFrozen(): bool
    {
        return null !== $this->frozen;
    }

    public function getFreezeReason(): ?PackageFreezeReason
    {
        return $this->frozen;
    }

    public function isAbandoned(): bool
    {
        return $this->abandoned;
    }

    public function setAbandoned(bool $abandoned): void
    {
        $this->abandoned = $abandoned;
    }

    public function getReplacementPackage(): ?string
    {
        return $this->replacementPackage;
    }

    public function setReplacementPackage(?string $replacementPackage): void
    {
        // a package name or URL never contains markup, and Composer renders this through its console formatter
        if (null !== $replacementPackage) {
            $replacementPackage = strip_tags($replacementPackage);
        }

        if ('' === $replacementPackage) {
            $this->replacementPackage = null;
        } else {
            $this->replacementPackage = $replacementPackage;
        }
    }

    public static function sortVersions(VersionSummary $a, VersionSummary $b): int
    {
        $aVersion = $a->getNormalizedVersion();
        $bVersion = $b->getNormalizedVersion();

        // use branch alias for sorting if one is provided
        if (isset($a->getExtra()['branch-alias'][$aVersion])) {
            $aVersion = Preg::replace('{(.x)?-dev$}', '.9999999-dev', $a->getExtra()['branch-alias'][$aVersion]);
        }
        if (isset($b->getExtra()['branch-alias'][$bVersion])) {
            $bVersion = Preg::replace('{(.x)?-dev$}', '.9999999-dev', $b->getExtra()['branch-alias'][$bVersion]);
        }

        $aVersion = Preg::replace('{^dev-.*}', '0.0.0-alpha', $aVersion);
        $bVersion = Preg::replace('{^dev-.*}', '0.0.0-alpha', $bVersion);

        // sort default branch first if it is non numeric
        if ($aVersion === '0.0.0-alpha' && $a->isDefaultBranch()) {
            return -1;
        }
        if ($bVersion === '0.0.0-alpha' && $b->isDefaultBranch()) {
            return 1;
        }

        if ($aVersion !== $bVersion && 0 !== ($result = version_compare($bVersion, $aVersion))) {
            return $result;
        }

        // equal versions are sorted by date, including distinct ones version_compare() treats as equal (0.0.70 vs 0.0.070)
        if ($a->getReleasedAt() == $b->getReleasedAt()) {
            // make sure sort is stable
            return $a->getNormalizedVersion() <=> $b->getNormalizedVersion();
        }

        return $b->getReleasedAt() > $a->getReleasedAt() ? 1 : -1;
    }
}
