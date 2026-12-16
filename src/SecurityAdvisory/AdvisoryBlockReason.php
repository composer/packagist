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

namespace App\SecurityAdvisory;

/**
 * Why a sync blocked an advisory. The value is stored as the advisory's blocked reason, which lifts
 * the block once its source reports valid data again, unlike a reason an admin wrote.
 */
enum AdvisoryBlockReason: string
{
    case InvalidAffectedVersions = 'The affected versions are not a valid version constraint.';
    case AffectedVersionsMatchNothing = 'The affected versions include a range that does not match any version.';
    case AffectedVersionsIncludeFixedVersion = 'The affected versions include a version the source reports as fixed.';
}
