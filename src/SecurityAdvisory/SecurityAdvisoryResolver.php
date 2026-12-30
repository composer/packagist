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
use App\Entity\SecurityAdvisorySource;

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
     * Stores what the current import reports for the sources (identifiers, severity) ahead of resolve(),
     * so links it adds are merged before resolve() writes a value (e.g. a CVE) the not yet merged twin
     * still holds.
     *
     * @param SecurityAdvisory[] $existingAdvisories
     */
    public function refreshImportedSources(array $existingAdvisories, RemoteSecurityAdvisoryCollection $remoteAdvisories, string $sourceName): void
    {
        foreach ($existingAdvisories as $advisory) {
            $source = $advisory->findSecurityAdvisorySource($sourceName);
            if (null === $source) {
                continue;
            }

            foreach ($remoteAdvisories->getAdvisoriesForPackageName($advisory->getPackageName()) as $remoteAdvisory) {
                if ($remoteAdvisory->id === $source->getRemoteId()) {
                    $advisory->refreshSource($source, $remoteAdvisory);
                    break;
                }
            }
        }
    }

    /**
     * Find existing advisories of the same package that share a global identifier (CVE, GHSA, ...),
     * directly or through another advisory. The oldest advisory of such a group survives and keeps
     * its id. An advisory with a source of the same name as one already in the survivor is left
     * alone, as an advisory holds one source per name, and so are advisories linked to the survivor
     * only through it.
     *
     * The caller is expected to delete the returned losers (and flush) before calling
     * {@see SecurityAdvisory::absorbSources()} on the survivors, as their unique keys get reused.
     *
     * @param SecurityAdvisory[] $existingAdvisories
     *
     * @return array{SecurityAdvisory[], list<array{SecurityAdvisory, SecurityAdvisory}>} [$remaining, [[$survivor, $loser], ...]]
     */
    public function findLinkedAdvisories(array $existingAdvisories): array
    {
        // Groups stay disjoint: a new advisory joins every group it shares an identifier with
        /** @var array<string, array<int, array{advisories: list<SecurityAdvisory>, identifiers: list<string>}>> $groups */
        $groups = [];
        foreach ($existingAdvisories as $advisory) {
            $packageName = $advisory->getPackageName();
            $group = ['advisories' => [$advisory], 'identifiers' => $advisory->getIdentifiers()];
            foreach ($groups[$packageName] ?? [] as $index => $other) {
                if (array_intersect($group['identifiers'], $other['identifiers']) !== []) {
                    $group = [
                        'advisories' => [...$other['advisories'], ...$group['advisories']],
                        'identifiers' => [...$other['identifiers'], ...$group['identifiers']],
                    ];
                    unset($groups[$packageName][$index]);
                }
            }
            $groups[$packageName][] = $group;
        }

        $remaining = [];
        $merges = [];
        foreach ($groups as $packageGroups) {
            foreach ($packageGroups as $group) {
                $advisories = $group['advisories'];
                usort($advisories, static fn (SecurityAdvisory $a, SecurityAdvisory $b): int => $a->getId() <=> $b->getId());
                [$survivor] = $advisories;
                $remaining[] = $survivor;
                $sources = $this->getSourceNames($survivor);
                $identifiers = $survivor->getIdentifiers();
                $pending = \array_slice($advisories, 1);
                // Only merge what links to the survivor through merged advisories, not through skipped ones
                do {
                    $merged = false;
                    foreach ($pending as $index => $advisory) {
                        if (array_intersect($identifiers, $advisory->getIdentifiers()) === [] || array_intersect($sources, $this->getSourceNames($advisory)) !== []) {
                            continue;
                        }

                        $merges[] = [$survivor, $advisory];
                        $sources = [...$sources, ...$this->getSourceNames($advisory)];
                        $identifiers = [...$identifiers, ...$advisory->getIdentifiers()];
                        unset($pending[$index]);
                        $merged = true;
                    }
                } while ($merged);
                array_push($remaining, ...$pending);
            }
        }

        return [$remaining, $merges];
    }

    /**
     * @return list<string>
     */
    private function getSourceNames(SecurityAdvisory $advisory): array
    {
        return $advisory->getSources()->map(static fn (SecurityAdvisorySource $source): string => $source->getSource())->getValues();
    }

    /**
     * Drop the source from advisories whose remote advisory now has a CVE another advisory holds, as
     * {@see self::resolve()} moves that remote advisory to the CVE holder. The caller is expected to
     * delete the returned advisories (and flush) first, as the holder takes over their unique keys.
     *
     * @param SecurityAdvisory[] $existingAdvisories
     *
     * @return array{SecurityAdvisory[], SecurityAdvisory[]} [$remaining, $toRemove]
     */
    public function releaseContestedSources(array $existingAdvisories, RemoteSecurityAdvisoryCollection $remoteAdvisories, string $sourceName): array
    {
        /** @var array<string, array<string, SecurityAdvisory>> $cveOwners */
        $cveOwners = [];
        foreach ($existingAdvisories as $advisory) {
            if (null !== $advisory->getCve()) {
                $cveOwners[$advisory->getPackageName()][$advisory->getCve()] = $advisory;
            }
        }

        $remaining = [];
        $toRemove = [];
        foreach ($existingAdvisories as $advisory) {
            $packageName = $advisory->getPackageName();
            $sourceRemoteId = $advisory->getSourceRemoteId($sourceName);
            $cveOwner = null;
            if (null !== $sourceRemoteId) {
                foreach ($remoteAdvisories->getAdvisoriesForPackageName($packageName) as $remoteAdvisory) {
                    if ($remoteAdvisory->id === $sourceRemoteId && null !== $remoteAdvisory->cve) {
                        $cveOwner = $cveOwners[$packageName][$remoteAdvisory->cve] ?? null;
                        break;
                    }
                }
            }

            if (null !== $cveOwner && $cveOwner !== $advisory) {
                $advisory->removeSource($sourceName);
                if (!$advisory->hasSources()) {
                    $advisory->mergedInto = $cveOwner;
                    $toRemove[] = $advisory;
                    continue;
                }
            }

            $remaining[] = $advisory;
        }

        return [$remaining, $toRemove];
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
        /** @var array<string, array<string, SecurityAdvisory>> $remoteIdTakenBy */
        $remoteIdTakenBy = [];
        foreach ($unmatchedRemoteAdvisories as $packageName => $packageAdvisories) {
            foreach ($packageAdvisories as $remoteAdvisory) {
                $matchedAdvisory = null;
                $lowestScore = 9999;
                // the advisory holding the CVE wins ties, as a match on anything else would collide with it
                $cveOwner = null !== $remoteAdvisory->cve ? ($cveOwners[$packageName][$remoteAdvisory->cve] ?? null) : null;
                if (null !== $cveOwner && isset($unmatchedExistingAdvisories[$packageName][$cveOwner->getPackagistAdvisoryId()])) {
                    $matchedAdvisory = $cveOwner;
                } elseif (isset($unmatchedExistingAdvisories[$packageName])) {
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
                if (null !== $cveOwner && $cveOwner !== $matchedAdvisory) {
                    $remoteIdTakenBy[$packageName][$remoteAdvisory->id] = $cveOwner;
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
                    $matchedAdvisory->addSource($remoteAdvisory->id, $sourceName, $remoteAdvisory->severity, $remoteAdvisory->aliases);
                    $this->updateTrackingCve($matchedAdvisory, $remoteAdvisory, $cveOwners);
                    $remoteIdTakenBy[$packageName][$remoteAdvisory->id] = $matchedAdvisory;
                    unset($unmatchedExistingAdvisories[$packageName][$matchedAdvisory->getPackagistAdvisoryId()]);
                }
            }
        }

        foreach ($unmatchedExistingAdvisories as $packageName => $packageUnmatchedAdvisories) {
            foreach ($packageUnmatchedAdvisories as $unmatchedAdvisory) {
                $sourceRemoteId = $unmatchedAdvisory->getSourceRemoteId($sourceName);
                if ($unmatchedAdvisory->removeSource($sourceName) && !$unmatchedAdvisory->hasSources()) {
                    // Its remote advisory lives on in the advisory that took it or holds its CVE
                    $unmatchedAdvisory->mergedInto = $remoteIdTakenBy[$packageName][$sourceRemoteId] ?? null;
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
