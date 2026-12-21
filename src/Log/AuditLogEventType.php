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

enum AuditLogEventType: string implements LogEventType
{
    // package ownership
    case MaintainerAdded = 'maintainer_added';
    case MaintainerRemoved = 'maintainer_removed';
    case PackageTransferred = 'package_transferred';

    // Maintainer invitations. These are not public. The public log only shows when a maintainer is added.
    case MaintainerInvited = 'maintainer_invited';
    case MaintainerInvitationDeclined = 'maintainer_invitation_declined';
    case MaintainerInvitationCancelled = 'maintainer_invitation_cancelled';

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

    // user management
    case UserCreated = 'user_created';
    case UserVerified = 'user_verified';
    case UserDeleted = 'user_deleted';
    case UserFrozen = 'user_frozen';
    case UserUnfrozen = 'user_unfrozen';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordReset = 'password_reset';
    case PasswordChanged = 'password_changed';
    case EmailChanged = 'email_changed';
    case UsernameChanged = 'username_changed';
    case GitHubLinkedWithUser = 'github_linked_with_user';
    case GitHubDisconnectedFromUser = 'github_disconnected_from_user';
    case WebAuthnCredentialAdded = 'webauthn_credential_added';
    case WebAuthnCredentialRenamed = 'webauthn_credential_renamed';
    case WebAuthnCredentialDeleted = 'webauthn_credential_deleted';
    case WebAuthnCredentialDisabled = 'webauthn_credential_disabled';
    case TotpAuthenticationActivated = 'totp_activated';
    case TotpAuthenticationDeactivated = 'totp_deactivated';
    case AdvancedAccountProtectionEnabled = 'advanced_account_protection_enabled';
    case AdvancedAccountProtectionDisabled = 'advanced_account_protection_disabled';

    // filterlist
    case FilterListEntryAdded = 'filter_list_entry_added';
    case FilterListEntryDeleted = 'filter_list_entry_deleted';
    case FilterListEntryDisabled = 'filter_list_entry_disabled';
    case FilterListEntryEnabled = 'filter_list_entry_enabled';
    case FilterListEntryEdited = 'filter_list_entry_edited';

    // security advisory
    case SecurityAdvisoryCreated = 'security_advisory_created';
    case SecurityAdvisoryEdited = 'security_advisory_edited';
    case SecurityAdvisoryWithdrawn = 'security_advisory_withdrawn';
    case SecurityAdvisoryMerged = 'security_advisory_merged';

    // organization
    case OrganizationCreated = 'organization_created';
    case OrganizationNameChanged = 'organization_name_changed';
    case OrganizationSlugChanged = 'organization_slug_changed';
    case OrganizationTeamCreated = 'organization_team_created';
    case OrganizationTeamRenamed = 'organization_team_renamed';
    case OrganizationTeamDeleted = 'organization_team_deleted';
    case OrganizationTeamMemberAdded = 'organization_team_member_added';
    case OrganizationTeamMemberRemoved = 'organization_team_member_removed';
    case OrganizationMemberJoined = 'organization_member_joined';
    case OrganizationMemberRemoved = 'organization_member_removed';
    case OrganizationMemberLeft = 'organization_member_left';

    // organization invitations (pre-membership lifecycle; carry the invited email)
    case OrganizationInvitationSent = 'organization_invitation_sent';
    case OrganizationInvitationResent = 'organization_invitation_resent';
    case OrganizationInvitationRevoked = 'organization_invitation_revoked';
    case OrganizationInvitationAccepted = 'organization_invitation_accepted';
    case OrganizationInvitationDeclined = 'organization_invitation_declined';
    case OrganizationInvitationExpired = 'organization_invitation_expired';

    /**
     * @return list<self>
     */
    public static function organizationCases(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type->category() === 'organization'));
    }

    /**
     * @return array<string, non-empty-list<self>> types by category, in display order
     */
    public static function casesByCategory(): array
    {
        $grouped = array_fill_keys(['ownership', 'invitation', 'package', 'version', 'user', 'filterlist', 'advisory', 'organization'], []);
        foreach (self::cases() as $type) {
            $grouped[$type->category()][] = $type;
        }

        return array_filter($grouped);
    }

    public function category(): string
    {
        return match ($this) {
            self::MaintainerAdded, self::MaintainerRemoved, self::PackageTransferred => 'ownership',
            self::MaintainerInvited, self::MaintainerInvitationDeclined, self::MaintainerInvitationCancelled => 'invitation',
            self::PackageCreated, self::PackageDeleted, self::CanonicalUrlChanged, self::RemoteIdChanged, self::RemoteIdsRecorded,
            self::PackageAbandoned, self::PackageUnabandoned, self::PackageFrozen, self::PackageUnfrozen => 'package',
            self::VersionCreated, self::VersionDeleted,
            self::VersionReferenceChangeBlocked, self::VersionSoftDeleted, self::VersionRecovered => 'version',
            self::UserCreated, self::UserVerified, self::UserDeleted,
            self::UserFrozen, self::UserUnfrozen,
            self::PasswordResetRequested, self::PasswordReset, self::PasswordChanged,
            self::EmailChanged, self::UsernameChanged, self::GitHubLinkedWithUser,
            self::GitHubDisconnectedFromUser, self::TotpAuthenticationActivated,
            self::TotpAuthenticationDeactivated, self::WebAuthnCredentialAdded, self::WebAuthnCredentialRenamed, self::WebAuthnCredentialDeleted, self::WebAuthnCredentialDisabled,
            self::AdvancedAccountProtectionEnabled, self::AdvancedAccountProtectionDisabled => 'user',
            self::FilterListEntryAdded, self::FilterListEntryDeleted,
            self::FilterListEntryDisabled, self::FilterListEntryEnabled,
            self::FilterListEntryEdited => 'filterlist',
            self::SecurityAdvisoryCreated, self::SecurityAdvisoryEdited,
            self::SecurityAdvisoryWithdrawn, self::SecurityAdvisoryMerged => 'advisory',
            self::OrganizationCreated, self::OrganizationNameChanged, self::OrganizationSlugChanged,
            self::OrganizationTeamCreated, self::OrganizationTeamRenamed, self::OrganizationTeamDeleted,
            self::OrganizationTeamMemberAdded, self::OrganizationTeamMemberRemoved,
            self::OrganizationMemberJoined,
            self::OrganizationMemberRemoved, self::OrganizationMemberLeft,
            self::OrganizationInvitationSent, self::OrganizationInvitationResent,
            self::OrganizationInvitationRevoked, self::OrganizationInvitationAccepted,
            self::OrganizationInvitationDeclined, self::OrganizationInvitationExpired => 'organization',
        };
    }
}
