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

namespace App\Entity;

/**
 * How dates marked up with the date() macro are shown, applied client-side by js/dates.js.
 */
enum DateDisplay: string
{
    case RelativeUtc = 'relative_utc';
    case UtcRelative = 'utc_relative';
    case Utc = 'utc';
    case Relative = 'relative';

    public function label(): string
    {
        return match ($this) {
            self::RelativeUtc => '3 days ago (2026-01-02 10:00 UTC)',
            self::UtcRelative => '2026-01-02 10:00 UTC (3 days ago)',
            self::Utc => '2026-01-02 10:00 UTC',
            self::Relative => '3 days ago (UTC date on hover)',
        };
    }
}
