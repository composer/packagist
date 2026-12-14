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

final readonly class FoundRemoteRepository
{
    public function __construct(
        public RemoteRepositoryIdentity $identity,
        /** The URL the host now serves the repository at, null when it is the one asked for */
        public ?string $movedTo = null,
    ) {
    }
}
