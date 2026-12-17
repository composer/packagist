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

/**
 * Moderation and administration. Call sites depend on these instead of on the roles behind them.
 */
enum AdminActions: string
{
    case FreezeUser = 'admin_freeze_user';
    case ChangeUserEmail = 'admin_change_user_email';
    case ManageBetaAccess = 'admin_manage_beta_access';
    case FreezePackage = 'admin_freeze_package';
    case MarkPackageNotSpam = 'admin_mark_package_not_spam';
    case ManageFilterLists = 'admin_manage_filter_lists';
    case ManageSecurityAdvisories = 'admin_manage_security_advisories';
    case CreateOrganization = 'admin_create_organization';
    case HandleSupportRequests = 'admin_handle_support_requests';
}
