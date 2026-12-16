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

class RemoteRepositoryRateLimitedException extends \RuntimeException
{
    public function __construct(
        public readonly string $host,
        /** null when the host did not say */
        public readonly ?\DateTimeImmutable $retryAt,
    ) {
        parent::__construct('Rate limited by '.$host.($retryAt ? ' until '.$retryAt->format(\DATE_ATOM) : ''));
    }
}
