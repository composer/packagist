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

namespace App\Log;

/**
 * The events published in the package transparency log. Two kinds:
 *  - package-native (ownership / package / version): projected 1:1 from an audit row that already
 *    has the packageId.
 *  - account events ({@see self::fansOutToMaintainedPackages()}): user-security events with no
 *    package, written to every package the user maintains, one entry each.
 */
enum TransparencyLogEventType: string implements LogEventType
{
    // package ownership
    case MaintainerAdded = 'maintainer_added';
    case MaintainerRemoved = 'maintainer_removed';
    case PackageTransferred = 'package_transferred';

    // package management
    case PackageCreated = 'package_created';
    case CanonicalUrlChanged = 'canonical_url_changed';
    case RemoteIdChanged = 'remote_id_changed';
    case RemoteIdsRecorded = 'remote_ids_recorded';
    case PackageAbandoned = 'package_abandoned';
    case PackageUnabandoned = 'package_unabandoned';
    case PackageFrozen = 'package_frozen';
    case PackageUnfrozen = 'package_unfrozen';
    case PackageDeleted = 'package_deleted';

    // version
    case VersionCreated = 'version_created';
    case VersionReferenceChangeBlocked = 'version_reference_change_blocked';
    case VersionDeleted = 'version_deleted';
    case VersionSoftDeleted = 'version_soft_deleted';
    case VersionRecovered = 'version_recovered';

    // account security (fanned out to every package the user maintains)
    case WebAuthnCredentialAdded = 'webauthn_credential_added';
    case WebAuthnCredentialDeleted = 'webauthn_credential_deleted';
    case WebAuthnCredentialDisabled = 'webauthn_credential_disabled';
    case TotpAuthenticationActivated = 'totp_activated';
    case TotpAuthenticationDeactivated = 'totp_deactivated';
    case AdvancedAccountProtectionEnabled = 'advanced_account_protection_enabled';
    case AdvancedAccountProtectionDisabled = 'advanced_account_protection_disabled';
    case PasswordReset = 'password_reset';
    case PasswordChanged = 'password_changed';
    case EmailChanged = 'email_changed';
    case GitHubLinkedWithUser = 'github_linked_with_user';
    case GitHubDisconnectedFromUser = 'github_disconnected_from_user';

    /**
     * Maps an audit record type onto its transparency-log type, or null when it is out of scope.
     *
     * No default arm on purpose: this is the only way into the log
     * ({@see \App\Entity\PackageTransparencyLogQueueRepository::enqueue()}), so a new case in
     * {@see AuditLogEventType} fails here until someone maps it or lists it below as out of scope.
     */
    public static function fromAuditLogEventType(AuditLogEventType $type): ?self
    {
        return match ($type) {
            AuditLogEventType::MaintainerAdded => self::MaintainerAdded,
            AuditLogEventType::MaintainerRemoved => self::MaintainerRemoved,
            AuditLogEventType::PackageTransferred => self::PackageTransferred,
            AuditLogEventType::PackageCreated => self::PackageCreated,
            AuditLogEventType::CanonicalUrlChanged => self::CanonicalUrlChanged,
            AuditLogEventType::RemoteIdChanged => self::RemoteIdChanged,
            AuditLogEventType::RemoteIdsRecorded => self::RemoteIdsRecorded,
            AuditLogEventType::PackageAbandoned => self::PackageAbandoned,
            AuditLogEventType::PackageUnabandoned => self::PackageUnabandoned,
            AuditLogEventType::PackageFrozen => self::PackageFrozen,
            AuditLogEventType::PackageUnfrozen => self::PackageUnfrozen,
            AuditLogEventType::PackageDeleted => self::PackageDeleted,
            AuditLogEventType::VersionCreated => self::VersionCreated,
            AuditLogEventType::VersionReferenceChangeBlocked => self::VersionReferenceChangeBlocked,
            AuditLogEventType::VersionDeleted => self::VersionDeleted,
            AuditLogEventType::VersionSoftDeleted => self::VersionSoftDeleted,
            AuditLogEventType::VersionRecovered => self::VersionRecovered,
            AuditLogEventType::WebAuthnCredentialAdded => self::WebAuthnCredentialAdded,
            AuditLogEventType::WebAuthnCredentialDeleted => self::WebAuthnCredentialDeleted,
            AuditLogEventType::WebAuthnCredentialDisabled => self::WebAuthnCredentialDisabled,
            AuditLogEventType::TotpAuthenticationActivated => self::TotpAuthenticationActivated,
            AuditLogEventType::TotpAuthenticationDeactivated => self::TotpAuthenticationDeactivated,
            AuditLogEventType::AdvancedAccountProtectionEnabled => self::AdvancedAccountProtectionEnabled,
            AuditLogEventType::AdvancedAccountProtectionDisabled => self::AdvancedAccountProtectionDisabled,
            AuditLogEventType::PasswordReset => self::PasswordReset,
            AuditLogEventType::PasswordChanged => self::PasswordChanged,
            AuditLogEventType::EmailChanged => self::EmailChanged,
            AuditLogEventType::GitHubLinkedWithUser => self::GitHubLinkedWithUser,
            AuditLogEventType::GitHubDisconnectedFromUser => self::GitHubDisconnectedFromUser,

            // Out of scope, each for its own reason.
            //
            // User lifecycle says nothing about a package, and a reset *request* comes from an
            // unauthenticated visitor, so publishing it would show that the account exists (the
            // completed reset is projected). Projecting renames is postponed, not rejected.
            AuditLogEventType::UserCreated, AuditLogEventType::UserVerified, AuditLogEventType::UserDeleted,
            AuditLogEventType::UserFrozen, AuditLogEventType::UserUnfrozen,
            AuditLogEventType::PasswordResetRequested, AuditLogEventType::UsernameChanged,
            // Credential labels do not affect account security
            AuditLogEventType::WebAuthnCredentialRenamed,
            // Moderation tooling: the filter list is not public, and its entries name packages we
            // have not published anything about.
            AuditLogEventType::FilterListEntryAdded, AuditLogEventType::FilterListEntryDeleted,
            AuditLogEventType::FilterListEntryDisabled, AuditLogEventType::FilterListEntryEnabled,
            AuditLogEventType::FilterListEntryEdited,
            // Advisories already have their own public feed and API.
            AuditLogEventType::SecurityAdvisoryCreated, AuditLogEventType::SecurityAdvisoryEdited,
            AuditLogEventType::SecurityAdvisoryWithdrawn, AuditLogEventType::SecurityAdvisoryMerged,
            // Organization internals are not package events, an org may not want its membership
            // public, and invitations carry the invited email.
            AuditLogEventType::OrganizationCreated, AuditLogEventType::OrganizationNameChanged,
            AuditLogEventType::OrganizationSlugChanged, AuditLogEventType::OrganizationTeamCreated,
            AuditLogEventType::OrganizationTeamRenamed, AuditLogEventType::OrganizationTeamDeleted,
            AuditLogEventType::OrganizationTeamMemberAdded, AuditLogEventType::OrganizationTeamMemberRemoved,
            AuditLogEventType::OrganizationMemberJoined, AuditLogEventType::OrganizationMemberRemoved,
            AuditLogEventType::OrganizationMemberLeft,
            AuditLogEventType::OrganizationInvitationSent, AuditLogEventType::OrganizationInvitationResent,
            AuditLogEventType::OrganizationInvitationRevoked, AuditLogEventType::OrganizationInvitationAccepted,
            AuditLogEventType::OrganizationInvitationDeclined, AuditLogEventType::OrganizationInvitationExpired,
            // The invited user has not agreed to anything yet. The public log gets maintainer_added
            // when the user accepts.
            AuditLogEventType::MaintainerInvited, AuditLogEventType::MaintainerInvitationDeclined,
            AuditLogEventType::MaintainerInvitationCancelled => null,
        };
    }

    /**
     * Account events have no package of their own, so the projector writes them to every package the
     * user directly maintained when the event was recorded ({@see \App\Entity\PackageTransparencyLogQueue::$targets}).
     * Organization-owned packages are out of scope for now.
     */
    public function fansOutToMaintainedPackages(): bool
    {
        return match ($this) {
            self::WebAuthnCredentialAdded, self::WebAuthnCredentialDeleted, self::WebAuthnCredentialDisabled, self::TotpAuthenticationActivated, self::TotpAuthenticationDeactivated,
            self::AdvancedAccountProtectionEnabled, self::AdvancedAccountProtectionDisabled,
            self::PasswordReset, self::PasswordChanged,
            self::EmailChanged, self::GitHubLinkedWithUser, self::GitHubDisconnectedFromUser => true,
            default => false,
        };
    }

    public const CATEGORY_ORDER = ['package', 'maintainers', 'version', 'security'];

    public function category(): string
    {
        return match ($this) {
            self::PackageCreated, self::CanonicalUrlChanged, self::RemoteIdChanged, self::RemoteIdsRecorded, self::PackageAbandoned, self::PackageUnabandoned,
            self::PackageFrozen, self::PackageUnfrozen, self::PackageDeleted => 'package',
            self::MaintainerAdded, self::MaintainerRemoved, self::PackageTransferred => 'maintainers',
            self::VersionCreated, self::VersionReferenceChangeBlocked, self::VersionDeleted,
            self::VersionSoftDeleted, self::VersionRecovered => 'version',
            self::WebAuthnCredentialAdded, self::WebAuthnCredentialDeleted, self::WebAuthnCredentialDisabled,
            self::TotpAuthenticationActivated, self::TotpAuthenticationDeactivated,
            self::AdvancedAccountProtectionEnabled, self::AdvancedAccountProtectionDisabled,
            self::PasswordReset, self::PasswordChanged, self::EmailChanged,
            self::GitHubLinkedWithUser, self::GitHubDisconnectedFromUser => 'security',
        };
    }

    /**
     * The audit record types that are projected into the package transparency log.
     *
     * @return list<AuditLogEventType>
     */
    public static function projectedAuditLogEventTypes(): array
    {
        return array_values(array_filter(
            AuditLogEventType::cases(),
            static fn (AuditLogEventType $type): bool => self::fromAuditLogEventType($type) !== null,
        ));
    }

    /**
     * @return list<self>
     */
    public static function temporarilyHiddenTypes(): array
    {
        return [self::TotpAuthenticationActivated, self::TotpAuthenticationDeactivated, self::WebAuthnCredentialAdded, self::WebAuthnCredentialDeleted, self::WebAuthnCredentialDisabled, self::AdvancedAccountProtectionEnabled, self::AdvancedAccountProtectionDisabled];
    }

    /**
     * The subset of {@see self::projectedAuditLogEventTypes()} whose audit row already has a package,
     * so it projects 1:1 with no fan-out and can safely be backfilled from audit_log.
     *
     * @return list<AuditLogEventType>
     */
    public static function packageNativeAuditLogEventTypes(): array
    {
        return array_values(array_filter(
            self::projectedAuditLogEventTypes(),
            static fn (AuditLogEventType $type): bool => self::fromAuditLogEventType($type)?->fansOutToMaintainedPackages() === false,
        ));
    }
}
