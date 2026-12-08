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

class SecurityAdvisoryResolver
{
    /**
     * Remove the source from existing advisories that were withdrawn at the remote source.
     *
     * The caller is expected to delete the returned advisories (and flush) before running
     * {@see self::resolve()}, so the freed (packageName, cve) unique key can be reused in the
     * same run without a constraint violation.
     *
     * @param SecurityAdvisory[] $existingAdvisories
     *
     * @return array{SecurityAdvisory[], SecurityAdvisory[]} [$remaining, $toRemove]
     */
    public function removeWithdrawn(array $existingAdvisories, RemoteSecurityAdvisoryCollection $remoteAdvisories, string $sourceName): array
    {
        $remaining = [];
        $toRemove = [];
        foreach ($existingAdvisories as $advisory) {
            $sourceRemoteId = $advisory->getSourceRemoteId($sourceName);
            if (null !== $sourceRemoteId && $remoteAdvisories->isWithdrawn($advisory->getPackageName(), $sourceRemoteId)) {
                // The withdrawn source is the only one: remove the whole advisory. The source row is
                // left attached so the caller can delete the full entity graph in one go.
                if (!$this->hasOtherSource($advisory, $sourceName)) {
                    $toRemove[] = $advisory;
                    continue;
                }

                // Other sources remain, so only drop the withdrawn source and keep the advisory.
                $advisory->removeSource($sourceName);
            }

            $remaining[] = $advisory;
        }

        return [$remaining, $toRemove];
    }

    private function hasOtherSource(SecurityAdvisory $advisory, string $sourceName): bool
    {
        foreach ($advisory->getSources() as $source) {
            if ($source->getSource() !== $sourceName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param SecurityAdvisory[] $existingAdvisories
     *
     * @return array{SecurityAdvisory[], SecurityAdvisory[]}
     */
    public function resolve(array $existingAdvisories, RemoteSecurityAdvisoryCollection $remoteAdvisories, string $sourceName): array
    {
        $newAdvisories = [];
        $removedAdvisories = [];

        /** @var array<string, array<string, SecurityAdvisory>> $existingSourceAdvisoryMap */
        $existingSourceAdvisoryMap = [];
        /** @var array<string, SecurityAdvisory[]> $unmatchedExistingAdvisories */
        $unmatchedExistingAdvisories = [];
        /** @var array<string, array<string, SecurityAdvisory>> $cveOwners */
        $cveOwners = [];
        foreach ($existingAdvisories as $advisory) {
            if (null !== $advisory->getCve()) {
                $cveOwners[$advisory->getPackageName()][$advisory->getCve()] = $advisory;
            }

            $sourceRemoteId = $advisory->getSourceRemoteId($sourceName);
            if ($sourceRemoteId) {
                $existingSourceAdvisoryMap[$advisory->getPackageName()][$sourceRemoteId] = $advisory;
            } else {
                $unmatchedExistingAdvisories[$advisory->getPackageName()][$advisory->getPackagistAdvisoryId()] = $advisory;
            }
        }

        // Attempt to match existing advisories against remote id
        $unmatchedRemoteAdvisories = [];
        foreach ($remoteAdvisories->getPackageNames() as $packageName) {
            foreach ($remoteAdvisories->getAdvisoriesForPackageName($packageName) as $remoteAdvisory) {
                $matchedAdvisory = $existingSourceAdvisoryMap[$packageName][$remoteAdvisory->id] ?? null;
                $cveOwner = null !== $remoteAdvisory->cve ? ($cveOwners[$packageName][$remoteAdvisory->cve] ?? null) : null;
                // If the remote advisory's CVE changed to one another advisory already holds, leave it
                // unmatched so it merges into that advisory below instead of violating package_name_cve_idx
                if (null !== $matchedAdvisory && (null === $cveOwner || $cveOwner === $matchedAdvisory)) {
                    $this->updateTrackingCve($matchedAdvisory, $remoteAdvisory, $cveOwners);
                    unset($existingSourceAdvisoryMap[$packageName][$remoteAdvisory->id]);
                } else {
                    $unmatchedRemoteAdvisories[$packageName][] = $remoteAdvisory;
                }
            }
        }

        foreach ($existingSourceAdvisoryMap as $packageName => $existingPackageRepositories) {
            foreach ($existingPackageRepositories as $existingAdvisory) {
                $unmatchedExistingAdvisories[$packageName][$existingAdvisory->getPackagistAdvisoryId()] = $existingAdvisory;
            }
        }

        // Try to match remaining remote advisories with remaining local advisories in case the remote id changed
        // Allow three changes e.g. filename, CVE, date on a rename
        $requiredDifferenceScore = 3;
        foreach ($unmatchedRemoteAdvisories as $packageName => $packageAdvisories) {
            foreach ($packageAdvisories as $remoteAdvisory) {
                $matchedAdvisory = null;
                $lowestScore = 9999;
                if (isset($unmatchedExistingAdvisories[$packageName])) {
                    foreach ($unmatchedExistingAdvisories[$packageName] as $unmatchedAdvisory) {
                        $score = $unmatchedAdvisory->calculateDifferenceScore($remoteAdvisory);
                        if ($score < $lowestScore && $score <= $requiredDifferenceScore) {
                            $matchedAdvisory = $unmatchedAdvisory;
                            $lowestScore = $score;
                        }
                    }
                }

                // Another advisory already covers this CVE (e.g. two remote ids with the same CVE), so
                // neither a new advisory nor a fuzzy-matched one may take it
                $cveOwner = null !== $remoteAdvisory->cve ? ($cveOwners[$packageName][$remoteAdvisory->cve] ?? null) : null;
                if (null !== $cveOwner && $cveOwner !== $matchedAdvisory) {
                    continue;
                }

                // No similar existing advisories found. Store them as new advisories
                if ($matchedAdvisory === null) {
                    $newAdvisory = new SecurityAdvisory($remoteAdvisory, $sourceName);
                    $newAdvisories[] = $newAdvisory;
                    if (null !== $remoteAdvisory->cve) {
                        $cveOwners[$packageName][$remoteAdvisory->cve] = $newAdvisory;
                    }
                } else {
                    // Update advisory and make sure the new source is added
                    $matchedAdvisory->addSource($remoteAdvisory->id, $sourceName, $remoteAdvisory->severity);
                    $this->updateTrackingCve($matchedAdvisory, $remoteAdvisory, $cveOwners);
                    unset($unmatchedExistingAdvisories[$packageName][$matchedAdvisory->getPackagistAdvisoryId()]);
                }
            }
        }

        foreach ($unmatchedExistingAdvisories as $packageUnmatchedAdvisories) {
            foreach ($packageUnmatchedAdvisories as $unmatchedAdvisory) {
                if ($unmatchedAdvisory->removeSource($sourceName) && !$unmatchedAdvisory->hasSources()) {
                    $removedAdvisories[] = $unmatchedAdvisory;
                }
            }
        }

        return [$newAdvisories, $removedAdvisories];
    }

    /**
     * @param array<string, array<string, SecurityAdvisory>> $cveOwners
     */
    private function updateTrackingCve(SecurityAdvisory $advisory, RemoteSecurityAdvisory $remoteAdvisory, array &$cveOwners): void
    {
        $previousCve = $advisory->getCve();
        $advisory->updateAdvisory($remoteAdvisory);
        $cve = $advisory->getCve();
        if ($previousCve === $cve) {
            return;
        }

        $packageName = $advisory->getPackageName();
        if (null !== $previousCve && ($cveOwners[$packageName][$previousCve] ?? null) === $advisory) {
            unset($cveOwners[$packageName][$previousCve]);
        }
        if (null !== $cve) {
            $cveOwners[$packageName][$cve] = $advisory;
        }
    }
}
