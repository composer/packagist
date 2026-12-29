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

use App\Audit\VersionDeletionReason;
use App\Entity\Package;
use App\Entity\Version;
use App\Service\FallbackGitHubAuthProvider;
use App\Service\Locker;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Applies a branch deletion reported by the VCS host without crawling: the branch's dev version is
 * removed on the spot instead of being soft-deleted for a day by the next crawl.
 */
class BranchDeletionHandler
{
    use DoctrineTrait;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly Locker $locker,
        private readonly HttpClientInterface $httpClient,
        private readonly FallbackGitHubAuthProvider $fallbackGitHubAuthProvider,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function apply(Package $package, string $branch): BranchDeletionOutcome
    {
        // a hook payload can be replayed, so the repository itself must confirm the branch is gone
        if (!$this->isBranchGoneOnGitHub($package, $branch)) {
            return BranchDeletionOutcome::Deferred;
        }

        // an in-flight crawl may have listed the branch already and would recreate the version. The
        // short wait is for a user hook delivering the push and delete events of one deletion together
        if (!$this->locker->lockPackageUpdate($package->getId(), 2)) {
            return BranchDeletionOutcome::Deferred;
        }

        try {
            return $this->getEM()->wrapInTransaction(fn (): BranchDeletionOutcome => $this->remove($package, $branch));
        } finally {
            $this->locker->unlockPackageUpdate($package->getId());
        }
    }

    private function remove(Package $package, string $branch): BranchDeletionOutcome
    {
        $em = $this->getEM();
        $versionRepo = $em->getRepository(Version::class);

        $version = $versionRepo->findForBranch($package, $branch);
        if (null === $version) {
            return BranchDeletionOutcome::NothingToRemove;
        }

        // dependents, suggesters and the readme derive from the default branch, or from the first live
        // version when none is flagged (the flag can lag behind a default branch switch): crawl then
        if ($version->isDefaultBranch() || null === $versionRepo->findOneBy(['package' => $package, 'isDefaultBranch' => true, 'softDeletedAt' => null])) {
            return BranchDeletionOutcome::Deferred;
        }

        // intentionally-pulled versions are left alone, as the Updater does
        $reason = $version->getDeletionReason();
        if (null !== $reason && VersionDeletionReason::AutoDeletedMissing !== $reason) {
            return BranchDeletionOutcome::NothingToRemove;
        }

        $versionRepo->remove($version);
        $em->flush();

        return BranchDeletionOutcome::Removed;
    }

    private function isBranchGoneOnGitHub(Package $package, string $branch): bool
    {
        $repository = RemoteRepositoryIdentity::parseUrl($package->getRepository());
        if (null === $repository || 'github.com' !== $repository[0]) {
            return false;
        }

        $token = $this->fallbackGitHubAuthProvider->getAuthToken();
        $url = 'https://api.github.com/repos/'.$repository[1].'/branches/'.implode('/', array_map(rawurlencode(...), explode('/', $branch)));
        try {
            // GitHub waits for the hook's answer, and a deferred deletion is picked up by the crawl anyway
            $options = ['max_retries' => 0] + (null !== $token ? ['auth_bearer' => $token] : []);

            return 404 === $this->httpClient->request('GET', $url, $options)->getStatusCode();
        } catch (HttpClientExceptionInterface $e) {
            $this->logger->warning('Could not check a deleted branch on GitHub', ['package' => $package->getName(), 'branch' => $branch, 'exception' => $e]);

            return false;
        }
    }
}
