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

use App\Entity\SecurityAdvisory;
use Composer\Pcre\Preg;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;

/**
 * @phpstan-type FriendsOfPhpSecurityAdvisory array{
 *     title: string,
 *     link: string,
 *     reference: string,
 *     branches: array<array{
 *        versions: string[],
 *        time?: int|string
 *     }>,
 *     cve?: string|null,
 *     ghsa?: string|null,
 *     composer-repository?: false|string
 * }
 */
class RemoteSecurityAdvisory
{
    /**
     * @param list<string> $references
     * @param list<string> $aliases       Global identifiers (CVE, GHSA, ...) the source reports for this advisory
     * @param list<string> $fixedVersions The versions the source reports the vulnerability as fixed in
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $packageName,
        public readonly string $affectedVersions,
        public readonly string $link,
        public readonly ?string $cve,
        public readonly \DateTimeImmutable $date,
        public readonly ?string $composerRepository,
        public readonly array $references,
        public readonly string $source,
        public readonly ?Severity $severity,
        public readonly array $aliases = [],
        public readonly array $fixedVersions = [],
    ) {
    }

    /**
     * Why the affected versions must not be published, if they are broken
     */
    public function getBlockReason(): ?AdvisoryBlockReason
    {
        return $this->getBlock()?->reason;
    }

    public function getBlock(): ?AdvisoryBlock
    {
        $parser = new VersionParser();
        $ranges = Preg::split('{\s*\|\|?\s*}', trim($this->affectedVersions));
        try {
            $affected = $parser->parseConstraints(self::includePreReleases($this->affectedVersions));
        } catch (\UnexpectedValueException) {
            foreach ($ranges as $range) {
                try {
                    $parser->parseConstraints(self::includePreReleases($range));
                } catch (\UnexpectedValueException) {
                    return new AdvisoryBlock(AdvisoryBlockReason::InvalidAffectedVersions, $range);
                }
            }

            return new AdvisoryBlock(AdvisoryBlockReason::InvalidAffectedVersions);
        }

        $rangeConstraints = [];
        foreach ($ranges as $range) {
            $rangeConstraints[$range] = $parser->parseConstraints(self::includePreReleases($range));
            $intervals = Intervals::get($rangeConstraints[$range]);
            if ([] === $intervals['numeric'] && [] === $intervals['branches']['names'] && !$intervals['branches']['exclude']) {
                return new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsMatchNothing, $range);
            }
        }

        foreach ($this->fixedVersions as $version) {
            try {
                $fixed = new Constraint('==', $parser->normalize($version));
            } catch (\UnexpectedValueException) {
                continue;
            }
            if ($affected->matches($fixed)) {
                foreach ($rangeConstraints as $range => $constraint) {
                    if ($constraint->matches($fixed)) {
                        return new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion, (string) $range, $version);
                    }
                }

                return new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion, null, $version);
            }
        }

        return null;
    }

    /**
     * Composer reads "<2.0.0" in advisories as "<2.0.0-stable", which includes 2.0.0's pre-releases
     */
    private static function includePreReleases(string $affectedVersions): string
    {
        return Preg::replace('{(?<![<>=!])<\s*(v?\d+(?:\.\d+)*)(?![\w.@+*-])}', '<$1-stable', $affectedVersions);
    }

    /**
     * @return list<string>
     */
    public function getIdentifiers(): array
    {
        return AdvisoryParser::normalizeIdentifiers([...$this->aliases, $this->cve]);
    }

    public function withAddedAlias(string $alias): self
    {
        if (\in_array($alias, $this->aliases, true)) {
            return $this;
        }

        return $this->with(aliases: [...$this->aliases, $alias]);
    }

    public function withAddedAffectedVersion(string $version): self
    {
        return $this->withAffectedVersions(implode('|', [$this->affectedVersions, $version]));
    }

    public function withAffectedVersions(string $affectedVersions): self
    {
        return $this->with(affectedVersions: $affectedVersions);
    }

    /**
     * @param list<string> $fixedVersions
     */
    public function withFixedVersions(array $fixedVersions): self
    {
        return $this->with(fixedVersions: $fixedVersions);
    }

    /**
     * @param list<string>|null $aliases
     * @param list<string>|null $fixedVersions
     */
    private function with(?string $affectedVersions = null, ?array $aliases = null, ?array $fixedVersions = null): self
    {
        return new self(
            $this->id,
            $this->title,
            $this->packageName,
            $affectedVersions ?? $this->affectedVersions,
            $this->link,
            $this->cve,
            $this->date,
            $this->composerRepository,
            $this->references,
            $this->source,
            $this->severity,
            $aliases ?? $this->aliases,
            $fixedVersions ?? $this->fixedVersions,
        );
    }

    /**
     * @phpstan-param FriendsOfPhpSecurityAdvisory $info
     */
    public static function createFromFriendsOfPhp(string $fileNameWithPath, array $info): self
    {
        $date = null;
        $fallbackYearDate = null;
        if (Preg::isMatch('#(\d{4}-\d{2}-\d{2})#', basename($fileNameWithPath), $matches)) {
            $date = new \DateTimeImmutable($matches[1].' 00:00:00');
        } elseif (Preg::isMatch('#CVE-(2\d{3})-\d#', basename($fileNameWithPath), $matches)) {
            $fallbackYearDate = new \DateTimeImmutable($matches[1].'-01-01 00:00:00');
        }

        $affectedVersions = [];
        $lowestBranchDate = null;
        foreach ($info['branches'] as $branchInfo) {
            $affectedVersions[] = implode(',', $branchInfo['versions']);
            if (!$date && isset($branchInfo['time'])) {
                $timestamp = null;
                if (\is_int($branchInfo['time'])) {
                    $timestamp = $branchInfo['time'];
                } elseif (\is_string($branchInfo['time'])) {
                    $timestamp = strtotime($branchInfo['time']);
                }

                if ($timestamp) {
                    $branchDate = new \DateTimeImmutable('@'.$timestamp);
                    if (!$lowestBranchDate || $branchDate < $lowestBranchDate) {
                        $lowestBranchDate = $branchDate;
                    }
                }
            }
        }

        if (!$date) {
            if ($lowestBranchDate) {
                $date = $lowestBranchDate;
            } elseif ($fallbackYearDate) {
                $date = $fallbackYearDate;
            } else {
                $date = new \DateTimeImmutable()->setTime(0, 0, 0);
            }
        }

        // If the value is not set then the default value is https://packagist.org
        $composerRepository = SecurityAdvisory::PACKAGIST_ORG;
        if (isset($info['composer-repository'])) {
            if ($info['composer-repository'] === false) {
                $composerRepository = null;
            } else {
                $composerRepository = $info['composer-repository'];
            }
        }

        $cve = null;
        if (isset($info['cve']) && AdvisoryParser::isValidCve((string) $info['cve'])) {
            $cve = $info['cve'];
        }

        $ghsa = null;
        if (isset($info['ghsa']) && AdvisoryParser::isValidGhsa((string) $info['ghsa'])) {
            $ghsa = $info['ghsa'];
        }

        return new self(
            $fileNameWithPath,
            $info['title'],
            str_replace('composer://', '', $info['reference']),
            implode('|', $affectedVersions),
            $info['link'],
            $cve,
            $date,
            $composerRepository,
            [],
            FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME,
            null, // The FriendsOfPHP database doesn't contain severity values
            array_values(array_filter([$cve, $ghsa])),
        );
    }
}
