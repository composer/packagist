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

use App\Entity\VersionSummary;
use Composer\Package\BasePackage;
use Composer\Package\Loader\RootPackageLoader;
use Composer\Package\Version\VersionParser;
use Composer\Semver\Constraint\Constraint;

/**
 * Tells which versions of a package a constraint lets Composer install, with the default
 * minimum-stability of a root package (stable unless the constraint asks for less).
 */
class VersionConstraintMatcher
{
    /**
     * @template T of VersionSummary
     *
     * @param iterable<T> $versions
     *
     * @return list<T>
     *
     * @throws \UnexpectedValueException when the constraint does not parse
     */
    public function filter(iterable $versions, string $constraint): array
    {
        $parser = new VersionParser();
        $parsed = $parser->parseConstraints($constraint);
        $flags = RootPackageLoader::extractStabilityFlags(['root/constraint' => $constraint], 'stable', []);
        $allowedStability = $flags['root/constraint'] ?? BasePackage::STABILITY_STABLE;

        $matches = [];
        foreach ($versions as $version) {
            foreach ($this->getInstallableVersions($version, $parser) as $normalized) {
                $stability = BasePackage::STABILITIES[VersionParser::parseStability($normalized)];
                if ($stability <= $allowedStability && $parsed->matches(new Constraint('==', $normalized))) {
                    $matches[] = $version;
                    break;
                }
            }
        }

        return $matches;
    }

    /**
     * The version itself plus the alias Composer loads a branch as, so `^3.0@dev` finds the branch aliased to 3.x-dev.
     *
     * @return list<string>
     */
    private function getInstallableVersions(VersionSummary $version, VersionParser $parser): array
    {
        $versions = [$version->getNormalizedVersion()];
        if (!$version->isDevelopment()) {
            return $versions;
        }

        $branchAlias = $version->getExtra()['branch-alias'][$version->getVersion()] ?? null;
        if (\is_string($branchAlias)) {
            try {
                $versions[] = $parser->normalize($branchAlias);
            } catch (\UnexpectedValueException) {
            }
        } elseif ($version->isDefaultBranch()) {
            $versions[] = $parser->normalize(VersionParser::DEFAULT_BRANCH_ALIAS);
        }

        return $versions;
    }
}
