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

namespace App\Security\Voter;

use App\Security\AdvancedAccountProtection\NotSensitive;

/**
 * What users do with their own account. The subject is the account acted on, null for the current user.
 */
enum AccountActions: string
{
    case EditProfile = 'account_edit_profile';
    case ChangePassword = 'account_change_password';
    case RotateApiToken = 'account_rotate_api_token';
    // API requests are not affected by Advanced Account Protection, so seeing the main token is sensitive
    case ViewApiToken = 'account_view_api_token';
    case DeleteAccount = 'account_delete';
    case EnableTotp = 'account_enable_totp';
    case DisableTotp = 'account_disable_totp';
    case RegenerateBackupCode = 'account_regenerate_backup_code';
    case DisableAdvancedAccountProtection = 'account_disable_advanced_account_protection';
    case ConnectGitHub = 'account_connect_github';
    case DisconnectGitHub = 'account_disconnect_github';
    case ContactSupport = 'account_contact_support';
    case AcceptOrganizationInvitation = 'account_accept_organization_invitation';
    case AcceptMaintainerInvitation = 'account_accept_maintainer_invitation';

    // Under Advanced Account Protection, WebAuthnManager::needsHardwareVerification() requires the confirmation
    // for any change, unless no key can provide it, so an account without one can still add one to recover
    #[NotSensitive]
    case ManagePasskeys = 'account_manage_passkeys';
    // Confirming is how the recent confirmation is obtained in the first place
    #[NotSensitive]
    case ConfirmIdentity = 'account_confirm_identity';
    // Turning it on requires a recent confirmation of its own, and a rule may refuse every sensitive action until it is on
    #[NotSensitive]
    case EnableAdvancedAccountProtection = 'account_enable_advanced_account_protection';
    #[NotSensitive]
    case SyncGitHub = 'account_sync_github';
    #[NotSensitive]
    case ManageFavorites = 'account_manage_favorites';
    #[NotSensitive]
    case DeclineOrganizationInvitation = 'account_decline_organization_invitation';
    #[NotSensitive]
    case DeclineMaintainerInvitation = 'account_decline_maintainer_invitation';
    // Getting the form takes ContactSupport, see SupportController::handleRequestForm(). Accounts a
    // rule requires to turn the mode on must still do so first
    #[NotSensitive(unlessMustEnable: true)]
    case SubmitSupportRequest = 'account_submit_support_request';
}
