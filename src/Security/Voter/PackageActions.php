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

enum PackageActions: string
{
    case Create = 'package_create';
    case Edit = 'package_edit';
    case AddMaintainer = 'package_add_maintainer';
    case RemoveMaintainer = 'package_remove_maintainer';
    case TransferPackage = 'package_transfer';
    case Abandon = 'package_abandon';
    case Delete = 'package_delete';
    case DeleteVersion = 'package_delete_version';
    #[NotSensitive]
    case ViewHiddenVersion = 'package_view_hidden_version';
    case RecoverVersion = 'package_recover_version';
    case AdminDeleteVersion = 'package_admin_delete_version';
    case AdminSubmit = 'package_admin_submit';
    case HideVersion = 'package_hide_version';
    #[NotSensitive]
    case Update = 'package_update';
}
