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

namespace App\Package;

enum RemoteIdMismatchVerdict: string
{
    /** The repository at the package URL is the one we know, nothing mismatches anymore */
    case Matches = 'matches';
    /** The account owning the known repository also owns the one now at the package URL */
    case SameOwner = 'same_owner';
    /** The known repository was deleted, accepted blindly while the grace period runs */
    case GracePeriod = 'grace_period';
    /** The known repository was deleted, and the package has too few downloads to be worth hijacking */
    case LowDownloads = 'low_downloads';
    /** The known repository still exists under another owner, the URL now points somewhere else */
    case OtherOwner = 'other_owner';
    /** The repository at the package URL belongs to another account than the known one did, and that one is gone or cannot be looked up */
    case OwnerChanged = 'owner_changed';
    /** The known repository was deleted, and the package is popular enough to need a human look */
    case Popular = 'popular';
    /** Only GitHub repositories can be looked up */
    case Unsupported = 'unsupported';
    /** GitHub could not be asked, try again later */
    case Unknown = 'unknown';

    public function adoptsNewId(): bool
    {
        return \in_array($this, [self::Matches, self::SameOwner, self::GracePeriod, self::LowDownloads], true);
    }

    public function freezes(): bool
    {
        return \in_array($this, [self::OtherOwner, self::OwnerChanged, self::Popular, self::Unsupported], true);
    }
}
