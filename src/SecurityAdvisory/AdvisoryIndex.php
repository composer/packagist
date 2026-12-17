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

use Composer\Semver\Constraint\Bound;
use Composer\Semver\VersionParser;

/**
 * Experimental upper bounds for comparing candidate packages with the full p2 audit.
 */
final class AdvisoryIndex
{
    public const string PATH = 'advisory-bounds.json';
    private const int MAX_PACKAGES = 4096;
    private const int MAX_BYTES = 131072;
    private const int REFRESH_SECONDS = 300;

    /**
     * @param iterable<array{packageName: string, affectedVersions: string}> $rows
     * @return array{json: string, sha256: string}|null
     */
    public static function build(iterable $rows, int $now): ?array
    {
        $parser = new VersionParser();
        /** @var array<string, Bound> $bounds */
        $bounds = [];
        foreach ($rows as $row) {
            $name = strtolower($row['packageName']);
            $current = $bounds[$name] ?? null;
            if ($current === null && \count($bounds) >= self::MAX_PACKAGES) {
                return null;
            }
            if ($current?->isPositiveInfinity()) {
                continue;
            }

            // Keep branch constraints and uppercase version prefixes on the full metadata path.
            if (str_contains($row['affectedVersions'], 'dev-') || str_contains($row['affectedVersions'], 'V')) {
                $bounds[$name] = Bound::positiveInfinity();
                continue;
            }

            try {
                $bound = $parser->parseConstraints(RemoteSecurityAdvisory::includePreReleases($row['affectedVersions']))->getUpperBound();
            } catch (\UnexpectedValueException) {
                $bound = Bound::positiveInfinity();
            }

            // At the same endpoint, <= covers one more version than <.
            $cmp = $current === null ? 1 : version_compare($bound->getVersion(), $current->getVersion());
            if ($cmp > 0 || ($cmp === 0 && $bound->isInclusive())) {
                $bounds[$name] = $bound;
            }
        }

        if (!$bounds) {
            return null;
        }

        ksort($bounds);
        $limits = [];
        foreach ($bounds as $name => $bound) {
            $limits[$name] = $bound->isPositiveInfinity() ? '*' : ($bound->isInclusive() ? '<=' : '<').$bound->getVersion();
        }

        // Renew the snapshot without invalidating packages.json when the bounds did not change.
        $generatedAt = $now - $now % self::REFRESH_SECONDS;
        $payload = json_encode($limits, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        $json = '{"generated-at":'.$generatedAt.',"bounds":'.$payload.'}';
        if (\strlen($json) > self::MAX_BYTES) {
            return null;
        }

        return ['json' => $json, 'sha256' => hash('sha256', $payload)];
    }
}
