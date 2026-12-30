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

use App\Audit\AbandonmentReason;
use App\Audit\AuditLogSearchType;
use App\Audit\UserRegistrationMethod;
use App\Audit\VersionDeletionReason;
use App\Log\ActorLabel;
use App\Log\AuditLogEventType;
use App\Log\Display\OrganizationDisplay;
use App\Package\RemoteIdMismatchVerdict;
use Composer\Pcre\Preg;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Uid\Ulid;

/**
 * @phpstan-import-type VersionArray from Version
 *
 * @phpstan-type FilterListEntryData array{package_name: string, version: string, list: string, reason: string|null, source: string, link: string|null, disabled: bool, remote_version: string, overwrite_version: string|null, internal_note: string|null, public_id: string|null}
 */
#[ORM\Entity(repositoryClass: AuditRecordRepository::class)]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(name: 'type_idx', columns: ['type'])]
#[ORM\Index(name: 'datetime_idx', columns: ['datetime'])]
#[ORM\Index(name: 'vendor_idx', columns: ['vendor'])]
#[ORM\Index(name: 'organization_idx', columns: ['organizationId'])]
class AuditRecord
{
    #[ORM\Id]
    #[ORM\Column(type: 'ulid')]
    public readonly Ulid $id;

    #[ORM\Column]
    public readonly \DateTimeImmutable $datetime;

    #[ORM\Column(nullable: true, type: 'ipaddress')]
    // @phpstan-ignore property.uninitializedReadonly
    public readonly ?string $ip;

    private function __construct(
        #[ORM\Column]
        public readonly AuditLogEventType $type,

        /**
         * Special attribute names have special meaning:
         *
         *  - name = package name
         *  - user.username = user name
         *  - organization.org_slug = org slug
         *  - actor.username = actor name
         *
         * @var array<string, mixed>
         */
        #[ORM\Column(type: Types::JSON)]
        public readonly array $attributes,
        #[ORM\Column(nullable: true)]
        public readonly ?int $actorId = null,
        #[ORM\Column(nullable: true)]
        public readonly ?string $vendor = null,
        #[ORM\Column(nullable: true)]
        public readonly ?int $packageId = null,
        #[ORM\Column(nullable: true)]
        public readonly ?int $userId = null,
        #[ORM\Column(type: 'ulid', nullable: true)]
        public readonly ?Ulid $organizationId = null,
    ) {
        $this->id = new Ulid();
        $this->datetime = new \DateTimeImmutable();
    }

    public function setIp(?string $ip): void
    {
        // @phpstan-ignore property.readOnlyAssignNotInConstructor
        $this->ip = $ip;
    }

    /**
     * The names this record references, keyed by role, for the audit_log_search index.
     *
     * Derived generically from the JSON attributes by key presence, so it stays correct as new
     * record types reuse the same keys (the shapes mirror what AuditLogDisplayFactory reads).
     * Names are lowercased to match the case-insensitive lookup the transparency-log filters do
     * (usernames are canonically lowercased anyway). String actor/user sentinels such as
     * 'automation'/'self'/'anonymous' are not indexed — only real usernames and package names are.
     *
     * @return list<array{type: string, name: string}>
     */
    public function getSearchTerms(): array
    {
        $terms = [];
        $add = static function (AuditLogSearchType $type, mixed $name) use (&$terms): void {
            if (!\is_string($name) || $name === '') {
                return;
            }
            $lower = mb_strtolower($name);
            // keyed to de-duplicate (e.g. user.username === username_to on a rename)
            $terms[$type->value."\0".$lower] = ['type' => $type->value, 'name' => $lower];
        };

        $add(AuditLogSearchType::Package, $this->attributes['name'] ?? null);

        $userData = $this->attributes['user'] ?? null;
        if (\is_array($userData)) {
            $add(AuditLogSearchType::User, $userData['username'] ?? null);
        }

        // package ownership transfers store maintainer snapshots as arrays of {id, username}
        foreach (['current_maintainers', 'previous_maintainers'] as $key) {
            $maintainers = $this->attributes[$key] ?? null;
            if (\is_array($maintainers)) {
                foreach ($maintainers as $maintainer) {
                    if (\is_array($maintainer)) {
                        $add(AuditLogSearchType::User, $maintainer['username'] ?? null);
                    }
                }
            }
        }

        // index both sides of a username change so searching either handle surfaces the rename
        $add(AuditLogSearchType::User, $this->attributes['username_from'] ?? null);
        $add(AuditLogSearchType::User, $this->attributes['username_to'] ?? null);

        $actorData = $this->attributes['actor'] ?? null;
        if (\is_array($actorData)) {
            $add(AuditLogSearchType::Actor, $actorData['username'] ?? null);
        }

        // Makes the entry findable by the user who sent the invitation, not only by the one who accepted.
        $inviterData = $this->attributes['invited_by'] ?? null;
        if (\is_array($inviterData)) {
            $add(AuditLogSearchType::Actor, $inviterData['username'] ?? null);
        }

        // organizations are searchable by slug only (never the display name); see OrganizationDisplay
        $orgData = $this->attributes['organization'] ?? null;
        if (\is_array($orgData)) {
            $add(AuditLogSearchType::Organization, $orgData['org_slug'] ?? null);
        }

        // index both sides of a slug change so searching either slug surfaces the rename
        $add(AuditLogSearchType::Organization, $this->attributes['org_slug_from'] ?? null);
        $add(AuditLogSearchType::Organization, $this->attributes['org_slug_to'] ?? null);

        return array_values($terms);
    }

    public static function packageCreated(Package $package, ?User $actor, ?User $maintainer = null): self
    {
        $attributes = ['name' => $package->getName(), 'repository' => $package->getRepository(), 'remote_id' => $package->getRemoteId(), 'remote_owner_id' => $package->remoteOwnerId, 'actor' => self::getUserData($actor)];
        // only set when a moderator created the package for someone else, so the record shape stays
        // unchanged for ordinary submissions
        if ($maintainer !== null) {
            $attributes['user'] = self::getUserData($maintainer);
        }

        return new self(
            AuditLogEventType::PackageCreated,
            $attributes,
            $actor?->getId(),
            $package->getVendor(),
            $package->getId(),
            $maintainer?->getId()
        );
    }

    public static function packageDeleted(Package $package, ?User $actor, ?string $reason = null, ?string $internalReason = null): self
    {
        return new self(
            AuditLogEventType::PackageDeleted,
            ['name' => $package->getName(), 'repository' => $package->getRepository(), 'reason' => $reason, 'internalReason' => $internalReason, 'actor' => self::getUserData($actor, ActorLabel::Automation)],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function organizationCreated(Ulid $organizationId, string $slug, string $displayName, User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationCreated,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'actor' => self::getUserData($actor),
            ],
            $actor->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationNameChanged(Ulid $organizationId, string $slug, string $displayName, string $previousDisplayName, User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationNameChanged,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'org_name_from' => $previousDisplayName,
                'org_name_to' => $displayName,
                'actor' => self::getUserData($actor),
            ],
            $actor->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationSlugChanged(Ulid $organizationId, string $slug, string $displayName, string $previousSlug, User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationSlugChanged,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'org_slug_from' => $previousSlug,
                'org_slug_to' => $slug,
                'actor' => self::getUserData($actor),
            ],
            $actor->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationTeamCreated(Ulid $organizationId, string $slug, string $displayName, string $teamName, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationTeamCreated,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'team_name' => $teamName,
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationTeamRenamed(Ulid $organizationId, string $slug, string $displayName, string $previousName, string $newName, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationTeamRenamed,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'team_name_from' => $previousName,
                'team_name_to' => $newName,
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationTeamDeleted(Ulid $organizationId, string $slug, string $displayName, string $teamName, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationTeamDeleted,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'team_name' => $teamName,
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
        );
    }

    public static function organizationTeamMemberAdded(Ulid $organizationId, string $slug, string $displayName, string $teamName, User $member, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationTeamMemberAdded,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'team_name' => $teamName,
                'user' => self::getUserData($member),
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
            userId: $member->getId(),
        );
    }

    public static function organizationTeamMemberRemoved(Ulid $organizationId, string $slug, string $displayName, string $teamName, User $member, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationTeamMemberRemoved,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'team_name' => $teamName,
                'user' => self::getUserData($member),
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
            userId: $member->getId(),
        );
    }

    /**
     * A user became a member of the org (by accepting an invitation, or as the founding owner at
     * creation). The teams they landed in are logged separately as organization_team_member_added
     * entries. This member-facing entry identifies the member by username; the invitation lifecycle
     * itself (sent/resent/revoked/declined/accepted/expired, which carries the invited email) is logged
     * separately by the organization_invitation_* records.
     */
    public static function organizationMemberJoined(Ulid $organizationId, string $slug, string $displayName, User $member, User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationMemberJoined,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'user' => self::getUserData($member),
                'actor' => self::getUserData($actor),
            ],
            $actor->getId(),
            organizationId: $organizationId,
            userId: $member->getId(),
        );
    }

    public static function organizationMemberRemoved(Ulid $organizationId, string $slug, string $displayName, User $member, ?User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationMemberRemoved,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'user' => self::getUserData($member),
                'actor' => self::getUserData($actor),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
            userId: $member->getId(),
        );
    }

    public static function organizationMemberLeft(Ulid $organizationId, string $slug, string $displayName, User $member, User $actor): self
    {
        return new self(
            AuditLogEventType::OrganizationMemberLeft,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'user' => self::getUserData($member),
                'actor' => self::getUserData($actor),
            ],
            $actor->getId(),
            organizationId: $organizationId,
            userId: $member->getId(),
        );
    }

    /**
     * An owner invited an email address to the organization. The invited email is stored so members and
     * auditors can see who was invited; the display layer obfuscates it from everyone else.
     */
    public static function organizationInvitationSent(Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationSent, $organizationId, $slug, $displayName, $email, $actor);
    }

    public static function organizationInvitationResent(Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationResent, $organizationId, $slug, $displayName, $email, $actor);
    }

    public static function organizationInvitationRevoked(Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationRevoked, $organizationId, $slug, $displayName, $email, $actor);
    }

    public static function organizationInvitationDeclined(Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationDeclined, $organizationId, $slug, $displayName, $email, $actor);
    }

    /**
     * The invitee accepted; $actor is the joining member. A companion organization_member_joined entry
     * records the resulting membership by username, while this entry preserves the invited email.
     */
    public static function organizationInvitationAccepted(Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationAccepted, $organizationId, $slug, $displayName, $email, $actor);
    }

    /**
     * A pending invitation lapsed; recorded by automation with no acting user.
     */
    public static function organizationInvitationExpired(Ulid $organizationId, string $slug, string $displayName, string $email): self
    {
        return self::organizationInvitation(AuditLogEventType::OrganizationInvitationExpired, $organizationId, $slug, $displayName, $email, null);
    }

    private static function organizationInvitation(AuditLogEventType $type, Ulid $organizationId, string $slug, string $displayName, string $email, ?User $actor): self
    {
        return new self(
            $type,
            [
                'organization' => new OrganizationDisplay((string) $organizationId, $slug, $displayName)->toRecord(),
                'email' => $email,
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            $actor?->getId(),
            organizationId: $organizationId,
        );
    }

    public static function canonicalUrlChange(Package $package, ?User $actor, string $oldRepository, ?string $oldRemoteOwnerId = null): self
    {
        return new self(
            AuditLogEventType::CanonicalUrlChanged,
            ['name' => $package->getName(), 'repository_from' => $oldRepository, 'repository_to' => $package->getRepository(), 'remote_owner_id_from' => $oldRemoteOwnerId, 'remote_owner_id_to' => $package->remoteOwnerId, 'actor' => self::getUserData($actor)],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function remoteIdChanged(Package $package, string $oldRemoteId, ?string $oldRemoteOwnerId, RemoteIdMismatchVerdict $verdict): self
    {
        return new self(
            AuditLogEventType::RemoteIdChanged,
            ['name' => $package->getName(), 'repository' => $package->getRepository(), 'remote_id_from' => $oldRemoteId, 'remote_id_to' => $package->getRemoteId(), 'remote_owner_id_from' => $oldRemoteOwnerId, 'remote_owner_id_to' => $package->remoteOwnerId, 'reason' => $verdict->value, 'actor' => self::getUserData(null, ActorLabel::Automation)],
            vendor: $package->getVendor(),
            packageId: $package->getId()
        );
    }

    /**
     * Ids that became known without replacing a known id, or the ids a package had when they were first logged.
     */
    public static function remoteIdsRecorded(Package $package): self
    {
        return new self(
            AuditLogEventType::RemoteIdsRecorded,
            ['name' => $package->getName(), 'repository' => $package->getRepository(), 'remote_id' => $package->getRemoteId(), 'remote_owner_id' => $package->remoteOwnerId, 'actor' => self::getUserData(null, ActorLabel::Automation)],
            vendor: $package->getVendor(),
            packageId: $package->getId()
        );
    }

    /**
     * @param User[] $previousMaintainers
     * @param User[] $currentMaintainers
     */
    public static function packageTransferred(Package $package, ?User $actor, array $previousMaintainers, array $currentMaintainers, ?MaintainerInvitation $acceptedInvitation = null): self
    {
        $previous = array_values(array_map(self::getUserData(...), $previousMaintainers));
        $current = array_values(array_map(self::getUserData(...), $currentMaintainers));

        return new self(
            AuditLogEventType::PackageTransferred,
            ['name' => $package->getName(), 'actor' => self::getUserData($actor, ActorLabel::PackagistAdmin), 'previous_maintainers' => $previous, 'current_maintainers' => $current] + self::getInviterData($acceptedInvitation),
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    /**
     * @param VersionArray $metadata
     */
    public static function versionCreated(Version $version, array $metadata, ?User $actor): self
    {
        $package = $version->getPackage();

        return new self(
            AuditLogEventType::VersionCreated,
            ['name' => $package->getName(), 'version' => $version->getVersion(), 'actor' => self::getUserData($actor, ActorLabel::Automation), 'metadata' => $metadata],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function versionDeleted(Version $version, ?User $actor): self
    {
        $package = $version->getPackage();

        return new self(
            AuditLogEventType::VersionDeleted,
            ['name' => $package->getName(), 'version' => $version->getVersion(), 'actor' => self::getUserData($actor, ActorLabel::Automation)],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function versionSoftDeleted(Version $version, VersionDeletionReason $reason, ?string $reasonText, ?string $internalReasonText, ?User $actor): self
    {
        $package = $version->getPackage();

        return new self(
            AuditLogEventType::VersionSoftDeleted,
            ['name' => $package->getName(), 'version' => $version->getVersion(), 'reason' => $reason->value, 'reasonText' => $reasonText, 'internalReasonText' => $internalReasonText, 'actor' => self::getUserData($actor, ActorLabel::Automation)],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function versionRecovered(Version $version, VersionDeletionReason $previousReason, ?User $actor): self
    {
        $package = $version->getPackage();

        return new self(
            AuditLogEventType::VersionRecovered,
            ['name' => $package->getName(), 'version' => $version->getVersion(), 'previousReason' => $previousReason->value, 'actor' => self::getUserData($actor, ActorLabel::Automation)],
            $actor?->getId(),
            $package->getVendor(),
            $package->getId()
        );
    }

    public static function versionReferenceChangeBlocked(Package $package, string $prettyVersion, ?string $oldRef, string $newRef): self
    {
        return new self(
            AuditLogEventType::VersionReferenceChangeBlocked,
            ['name' => $package->getName(), 'version' => $prettyVersion, 'ref_from' => $oldRef, 'ref_to' => $newRef],
            vendor: $package->getVendor(),
            packageId: $package->getId()
        );
    }

    /**
     * @param ?MaintainerInvitation $acceptedInvitation the invitation that $maintainer accepted. Its inviting user goes into the invited_by attribute.
     */
    public static function maintainerAdded(Package $package, User $maintainer, ?User $actor, ?MaintainerInvitation $acceptedInvitation = null): self
    {
        return new self(AuditLogEventType::MaintainerAdded, ['name' => $package->getName(), 'user' => self::getUserData($maintainer), 'actor' => self::getUserData($actor)] + self::getInviterData($acceptedInvitation), $actor?->getId(), $package->getVendor(), $package->getId(), $maintainer->getId());
    }

    /**
     * @return array{}|array{invited_by: array{id: int, username: string}|string}
     */
    private static function getInviterData(?MaintainerInvitation $invitation): array
    {
        if ($invitation === null) {
            return [];
        }

        return ['invited_by' => self::getUserData($invitation->invitedBy, $invitation->invitedByPackagistAdmin ? ActorLabel::PackagistAdmin : ActorLabel::Unknown)];
    }

    public static function maintainerRemoved(Package $package, User $maintainer, ?User $actor): self
    {
        return new self(AuditLogEventType::MaintainerRemoved, ['name' => $package->getName(), 'user' => self::getUserData($maintainer), 'actor' => self::getUserData($actor)], $actor?->getId(), $package->getVendor(), $package->getId(), $maintainer->getId());
    }

    public static function maintainerInvited(Package $package, User $invitee, ?User $actor): self
    {
        return new self(AuditLogEventType::MaintainerInvited, ['name' => $package->getName(), 'user' => self::getUserData($invitee), 'actor' => self::getUserData($actor)], $actor?->getId(), $package->getVendor(), $package->getId(), $invitee->getId());
    }

    public static function maintainerInvitationDeclined(Package $package, User $invitee): self
    {
        return new self(AuditLogEventType::MaintainerInvitationDeclined, ['name' => $package->getName(), 'user' => self::getUserData($invitee), 'actor' => self::getUserData($invitee)], $invitee->getId(), $package->getVendor(), $package->getId(), $invitee->getId());
    }

    public static function maintainerInvitationCancelled(Package $package, User $invitee, ?User $actor): self
    {
        return new self(AuditLogEventType::MaintainerInvitationCancelled, ['name' => $package->getName(), 'user' => self::getUserData($invitee), 'actor' => self::getUserData($actor)], $actor?->getId(), $package->getVendor(), $package->getId(), $invitee->getId());
    }

    public static function packageAbandoned(Package $package, ?User $actor, ?string $replacementPackage, ?AbandonmentReason $reason = null): self
    {
        return new self(AuditLogEventType::PackageAbandoned, ['name' => $package->getName(), 'repository' => $package->getRepository(), 'replacement_package' => $replacementPackage, 'reason' => $reason?->value, 'actor' => self::getUserData($actor, ActorLabel::Automation)], $actor?->getId(), $package->getVendor(), $package->getId());
    }

    public static function packageUnabandoned(Package $package, ?User $actor): self
    {
        return new self(AuditLogEventType::PackageUnabandoned, ['name' => $package->getName(), 'repository' => $package->getRepository(), 'actor' => self::getUserData($actor, ActorLabel::Automation)], $actor?->getId(), $package->getVendor(), $package->getId());
    }

    public static function packageFrozen(Package $package, ?User $actor, PackageFreezeReason $reason, ActorLabel $fallbackActor = ActorLabel::Automation, ?string $internalReason = null): self
    {
        return new self(AuditLogEventType::PackageFrozen, ['name' => $package->getName(), 'repository' => $package->getRepository(), 'reason' => $reason->value, 'internalReason' => $internalReason, 'actor' => self::getUserData($actor, $fallbackActor)], $actor?->getId(), $package->getVendor(), $package->getId());
    }

    public static function packageUnfrozen(Package $package, ?User $actor, ActorLabel $fallbackActor = ActorLabel::Automation): self
    {
        return new self(AuditLogEventType::PackageUnfrozen, ['name' => $package->getName(), 'repository' => $package->getRepository(), 'actor' => self::getUserData($actor, $fallbackActor)], $actor?->getId(), $package->getVendor(), $package->getId());
    }

    public static function userCreated(User $user, UserRegistrationMethod $method): self
    {
        return new self(
            AuditLogEventType::UserCreated,
            [
                'user' => self::getUserData($user),
                'method' => $method->value,
                'actor' => 'self',
            ],
            userId: $user->getId(),
        );
    }

    public static function webAuthnCredentialChanged(WebAuthnCredential $credential, AuditLogEventType $type, ?User $actor = null, ?string $previousName = null): self
    {
        if (!\in_array($type, [AuditLogEventType::WebAuthnCredentialAdded, AuditLogEventType::WebAuthnCredentialRenamed, AuditLogEventType::WebAuthnCredentialDeleted], true)) {
            throw new \InvalidArgumentException('Expected a WebAuthn credential event type.');
        }
        if ($type === AuditLogEventType::WebAuthnCredentialRenamed && $previousName === null) {
            throw new \InvalidArgumentException('A credential rename requires its previous name.');
        }

        $actor ??= $credential->user;
        $attributes = [
            'user' => self::getUserData($credential->user),
            'actor' => self::getUserData($actor),
            'credentialId' => $credential->id,
            'credentialName' => $credential->name,
            'credentialType' => $credential->credentialType->value,
            'authenticatorDescription' => $credential->authenticatorDescription,
        ];

        if ($type === AuditLogEventType::WebAuthnCredentialRenamed) {
            $attributes['previousCredentialName'] = $previousName;
        }

        return new self(
            $type,
            $attributes,
            actorId: $actor->getId(),
            userId: $credential->user->getId(),
        );
    }

    public static function webAuthnCredentialDisabled(WebAuthnCredential $credential, string $reason): self
    {
        return new self(
            AuditLogEventType::WebAuthnCredentialDisabled,
            [
                'user' => self::getUserData($credential->user),
                'actor' => ActorLabel::Automation->value,
                'credentialId' => $credential->id,
                'credentialName' => $credential->name,
                'credentialType' => $credential->credentialType->value,
                'authenticatorDescription' => $credential->authenticatorDescription,
                'reason' => $reason,
            ],
            userId: $credential->user->getId(),
        );
    }

    public static function totpAuthenticationActivated(User $user, User $actor): self
    {
        return new self(
            AuditLogEventType::TotpAuthenticationActivated,
            [
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor),
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function totpAuthenticationDeactivated(User $user, User $actor, string $reason): self
    {
        return new self(
            AuditLogEventType::TotpAuthenticationDeactivated,
            [
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor),
                'reason' => $reason,
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function advancedAccountProtectionEnabled(User $user): self
    {
        return new self(AuditLogEventType::AdvancedAccountProtectionEnabled, ['user' => self::getUserData($user), 'actor' => self::getUserData($user)], actorId: $user->getId(), userId: $user->getId());
    }

    public static function advancedAccountProtectionDisabled(User $user): self
    {
        return new self(AuditLogEventType::AdvancedAccountProtectionDisabled, ['user' => self::getUserData($user), 'actor' => self::getUserData($user)], actorId: $user->getId(), userId: $user->getId());
    }

    public static function passwordReset(User $user, User $actor): self
    {
        return new self(type: AuditLogEventType::PasswordReset, attributes: ['user' => self::getUserData($user), 'actor' => self::getUserData($actor)], actorId: $user->getId(), userId: $user->getId());
    }

    public static function passwordChanged(User $user, User $actor): self
    {
        return new self(AuditLogEventType::PasswordChanged, ['user' => self::getUserData($user), 'actor' => self::getUserData($actor)], actorId: $actor->getId(), userId: $user->getId());
    }

    public static function passwordResetRequested(User $user): self
    {
        return new self(AuditLogEventType::PasswordResetRequested, ['user' => self::getUserData($user), 'actor' => 'anonymous'], userId: $user->getId());
    }

    public static function userDeleted(User $user, ?User $actor): self
    {
        return new self(
            AuditLogEventType::UserDeleted,
            [
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            actorId: $actor?->getId(),
            userId: $user->getId(),
        );
    }

    public static function userFrozen(User $user, ?User $actor, UserFreezeReason $reason, ?string $reasonText = null, ?string $internalReason = null): self
    {
        return new self(
            AuditLogEventType::UserFrozen,
            [
                'user' => self::getUserData($user),
                'reason' => $reason->value,
                'reasonText' => $reasonText,
                'internalReason' => $internalReason,
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            actorId: $actor?->getId(),
            userId: $user->getId(),
        );
    }

    public static function userUnfrozen(User $user, ?User $actor, ?string $reasonText = null, ?string $internalReason = null): self
    {
        return new self(
            AuditLogEventType::UserUnfrozen,
            [
                'user' => self::getUserData($user),
                'reasonText' => $reasonText,
                'internalReason' => $internalReason,
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            actorId: $actor?->getId(),
            userId: $user->getId(),
        );
    }

    public static function userVerified(User $user, User $actor, string $email): self
    {
        return new self(AuditLogEventType::UserVerified, ['user' => self::getUserdata($user), 'email' => $email, 'actor' => self::getUserData($actor)], userId: $user->getId(), actorId: $actor->getId());
    }

    public static function usernameChanged(User $user, User $actor, string $oldUsername): self
    {
        return new self(
            AuditLogEventType::UsernameChanged,
            [
                'username_from' => $oldUsername,
                'username_to' => $user->getUsernameCanonical(),
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor),
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function emailChanged(User $user, User $actor, string $oldEmail): self
    {
        return new self(
            AuditLogEventType::EmailChanged,
            [
                'email_from' => $oldEmail,
                'email_to' => $user->getEmail(),
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor),
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function gitHubLinkedWithUser(User $user, User $actor, string $githubUsername, int $githubId): self
    {
        return new self(
            AuditLogEventType::GitHubLinkedWithUser,
            [
                'user' => self::getUserData($user),
                'github_username' => $githubUsername,
                'github_id' => $githubId,
                'actor' => self::getUserData($actor),
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function gitHubDisconnectedFromUser(User $user, User $actor): self
    {
        return new self(
            AuditLogEventType::GitHubDisconnectedFromUser,
            [
                'user' => self::getUserData($user),
                'actor' => self::getUserData($actor),
            ],
            actorId: $actor->getId(),
            userId: $user->getId(),
        );
    }

    public static function filterListEntryAdded(FilterListEntry $entry, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::FilterListEntryAdded,
            [
                'name' => $entry->getPackageName(),
                'entry' => self::getFilterListEntryData($entry),
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            vendor: self::getVendorFromPackage($entry->getPackageName()),
            packageId: $packageId,
            actorId: $actor?->getId(),
        );
    }

    public static function filterListEntryDeleted(FilterListEntry $entry, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::FilterListEntryDeleted,
            [
                'name' => $entry->getPackageName(),
                'entry' => self::getFilterListEntryData($entry),
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            vendor: self::getVendorFromPackage($entry->getPackageName()),
            packageId: $packageId,
            actorId: $actor?->getId(),
        );
    }

    public static function filterListEntryDisabled(FilterListEntry $entry, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::FilterListEntryDisabled,
            [
                'name' => $entry->getPackageName(),
                'entry' => self::getFilterListEntryData($entry),
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            vendor: self::getVendorFromPackage($entry->getPackageName()),
            packageId: $packageId,
            actorId: $actor?->getId(),
        );
    }

    public static function filterListEntryEnabled(FilterListEntry $entry, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::FilterListEntryEnabled,
            [
                'name' => $entry->getPackageName(),
                'entry' => self::getFilterListEntryData($entry),
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            vendor: self::getVendorFromPackage($entry->getPackageName()),
            packageId: $packageId,
            actorId: $actor?->getId(),
        );
    }

    /**
     * @param FilterListEntryData $previous snapshot of the editable fields taken before the edit, see {@see self::getFilterListEntryData()}
     */
    public static function filterListEntryEdited(FilterListEntry $entry, array $previous, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::FilterListEntryEdited,
            [
                'name' => $entry->getPackageName(),
                'entry' => self::getFilterListEntryData($entry),
                'previous' => $previous,
                'actor' => self::getUserData($actor, ActorLabel::Automation),
            ],
            vendor: self::getVendorFromPackage($entry->getPackageName()),
            packageId: $packageId,
            actorId: $actor?->getId(),
        );
    }

    public static function securityAdvisoryCreated(SecurityAdvisory $advisory, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::SecurityAdvisoryCreated,
            [...self::getSecurityAdvisoryData($advisory, $actor), 'blockedReason' => $advisory->getBlockedReason()],
            vendor: self::vendorFromPackageName($advisory->getPackageName()),
            actorId: $actor?->getId(),
            packageId: $packageId,
        );
    }

    /**
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, mixed>> $changeSet the Doctrine entity change set (field => [old, new])
     */
    public static function securityAdvisoryEdited(SecurityAdvisory $advisory, ?User $actor, array $changeSet, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::SecurityAdvisoryEdited,
            [...self::getSecurityAdvisoryData($advisory, $actor), 'changes' => self::getSecurityAdvisoryChanges($changeSet)],
            vendor: self::vendorFromPackageName($advisory->getPackageName()),
            actorId: $actor?->getId(),
            packageId: $packageId,
        );
    }

    public static function securityAdvisoryWithdrawn(SecurityAdvisory $advisory, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::SecurityAdvisoryWithdrawn,
            self::getSecurityAdvisoryData($advisory, $actor),
            vendor: self::vendorFromPackageName($advisory->getPackageName()),
            actorId: $actor?->getId(),
            packageId: $packageId,
        );
    }

    public static function securityAdvisoryMerged(SecurityAdvisory $advisory, SecurityAdvisory $mergedInto, ?User $actor, ?int $packageId): self
    {
        return new self(
            AuditLogEventType::SecurityAdvisoryMerged,
            [...self::getSecurityAdvisoryData($advisory, $actor), 'mergedInto' => $mergedInto->getPackagistAdvisoryId()],
            vendor: self::vendorFromPackageName($advisory->getPackageName()),
            actorId: $actor?->getId(),
            packageId: $packageId,
        );
    }

    /**
     * @return array{id: int, username: string}|string
     */
    private static function getUserData(?User $user, ActorLabel $fallback = ActorLabel::Unknown): array|string
    {
        if ($user === null) {
            return $fallback->value;
        }

        return ['id' => $user->getId(), 'username' => $user->getUsername()];
    }

    /**
     * @return array{name: string, advisoryId: string, source: string, remoteId: string, cve: string|null, title: string, actor: array{id: int, username: string}|string}
     */
    private static function getSecurityAdvisoryData(SecurityAdvisory $advisory, ?User $actor): array
    {
        return [
            'name' => $advisory->getPackageName(),
            'advisoryId' => $advisory->getPackagistAdvisoryId(),
            'source' => $advisory->getSource(),
            'remoteId' => $advisory->getRemoteId(),
            'cve' => $advisory->getCve(),
            'title' => $advisory->getTitle(),
            'actor' => self::getUserData($actor, ActorLabel::Automation),
        ];
    }

    /**
     * Normalises a Doctrine change set into a JSON-friendly list of field diffs.
     *
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, mixed>> $changeSet
     *
     * @return array<string, array{from: scalar|null, to: scalar|null}>
     */
    private static function getSecurityAdvisoryChanges(array $changeSet): array
    {
        $changes = [];
        foreach ($changeSet as $field => $change) {
            // Skip the timestamp and any collection-valued changes; we only record scalar field diffs.
            if ($field === 'updatedAt' || !\is_array($change)) {
                continue;
            }

            [$from, $to] = $change;
            $changes[$field] = [
                'from' => self::normalizeAuditValue($from),
                'to' => self::normalizeAuditValue($to),
            ];
        }

        return $changes;
    }

    private static function normalizeAuditValue(mixed $value): string|int|float|bool|null
    {
        if ($value === null || \is_scalar($value)) {
            return $value;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DATE_ATOM);
        }

        return (string) json_encode($value);
    }

    private static function vendorFromPackageName(string $packageName): string
    {
        return explode('/', $packageName, 2)[0];
    }

    /**
     * @return FilterListEntryData
     */
    public static function getFilterListEntryData(FilterListEntry $entry): array
    {
        return [
            'package_name' => $entry->getPackageName(),
            'version' => $entry->getVersion(),
            'list' => $entry->getList()->value,
            'reason' => $entry->getReason(),
            'source' => $entry->getSource()->value,
            'link' => $entry->getLink(),
            'disabled' => $entry->isDisabled(),
            'remote_version' => $entry->getRemoteVersion(),
            'overwrite_version' => $entry->getOverwriteVersion(),
            'internal_note' => $entry->getInternalNote(),
            'public_id' => $entry->getPublicId(),
        ];
    }

    private static function getVendorFromPackage(string $packageName): string
    {
        return Preg::replace('{/.*$}', '', $packageName);
    }
}
