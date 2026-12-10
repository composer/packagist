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

use Composer\Pcre\Preg;
use Composer\Semver\VersionParser;

class AdvisoryParser
{
    public static function isValidCve(?string $cve): bool
    {
        return $cve && Preg::isMatch('#^CVE-[0-9]{4}-[0-9]{4,}$#', $cve);
    }

    public static function isValidVersionConstraint(string $constraint): bool
    {
        try {
            new VersionParser()->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }

        return true;
    }

    public static function isValidGhsa(?string $ghsa): bool
    {
        return $ghsa && Preg::isMatch('#^GHSA(-[23456789cfghjmpqrvwx]{4}){3}$#Di', $ghsa);
    }

    /**
     * Identifiers are compared case-insensitively, as CVE and GHSA ids are case-insensitive.
     *
     * @param array<string|null> $identifiers
     *
     * @return list<string>
     */
    public static function normalizeIdentifiers(array $identifiers): array
    {
        $normalized = [];
        foreach ($identifiers as $identifier) {
            if ($identifier !== null && $identifier !== '') {
                $normalized[strtoupper($identifier)] = true;
            }
        }

        return array_keys($normalized);
    }

    public static function titleWithoutCve(string $title): string
    {
        if (Preg::isMatchStrictGroups('#^(CVE-[0-9a-z*?-]+:)(.*)$#i', $title, $matches)) {
            return trim($matches[2]);
        }

        return $title;
    }
}
