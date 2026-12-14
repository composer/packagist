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

enum RemoteRepositoryLookupOutcome
{
    /** Not a repository URL on a host whose API is known */
    case Unsupported;
    /** The host reports no such repository, it was deleted or made private */
    case Gone;
    /** The host could not be asked, or gave an unexpected answer */
    case Failed;
}
