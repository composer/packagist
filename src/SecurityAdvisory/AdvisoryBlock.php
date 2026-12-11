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
 * A sync's block of an advisory, with the range of its affected versions that is broken and, for
 * {@see AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion}, the fixed version it includes
 */
final readonly class AdvisoryBlock
{
    public function __construct(
        public AdvisoryBlockReason $reason,
        public ?string $range = null,
        public ?string $fixedVersion = null,
    ) {
    }
}
