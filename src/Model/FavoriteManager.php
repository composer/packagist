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

namespace App\Model;

use App\Entity\Package;
use App\Entity\PackageRepository;
use App\Entity\User;
use App\Entity\UserRepository;
use Predis\Client;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class FavoriteManager
{
    public function __construct(
        private Client $redis,
        private PackageRepository $packageRepo,
        private UserRepository $userRepo,
    ) {
    }

    public function markFavorite(User $user, Package $package): void
    {
        if (!$this->isMarked($user, $package)) {
            $this->redis->zadd('pkg:'.$package->getId().':fav', [$user->getId() => time()]);
            $this->redis->zadd('usr:'.$user->getId().':fav', [$package->getId() => time()]);
        }
    }

    public function removeFavorite(User $user, Package $package): void
    {
        $this->redis->zrem('pkg:'.$package->getId().':fav', (string) $user->getId());
        $this->redis->zrem('usr:'.$user->getId().':fav', (string) $package->getId());
    }

    /**
     * @return Package[]
     */
    public function getFavorites(User $user, int $limit = 0, int $offset = 0): array
    {
        $favoriteIds = $this->redis->zrevrange('usr:'.$user->getId().':fav', $offset, $offset + $limit - 1);

        return $this->packageRepo->findBy(['id' => $favoriteIds]);
    }

    /**
     * @return int<0, max>
     */
    public function getFavoriteCount(User $user): int
    {
        return $this->redis->zcard('usr:'.$user->getId().':fav');
    }

    /**
     * @return User[]
     */
    public function getFavers(Package $package, int $offset = 0, int $limit = 100): array
    {
        $faverIds = $this->redis->zrevrange('pkg:'.$package->getId().':fav', $offset, $offset + $limit - 1);

        return $this->userRepo->findBy(['id' => $faverIds]);
    }

    public function getFaverCount(Package $package): int
    {
        return $this->redis->zcard('pkg:'.$package->getId().':fav') + $package->getGitHubStars();
    }

    /**
     * Like getFaverCount() for a whole listing, in one Redis round trip and without a DB query.
     *
     * @param iterable<Package> $packages
     *
     * @return array<int, int> a map of package ID to faver count
     */
    public function getFaverCountsForPackages(iterable $packages): array
    {
        $stars = [];
        foreach ($packages as $package) {
            $stars[$package->getId()] = (int) $package->getGitHubStars();
        }

        $res = $this->fetchFavoriteCounts(array_keys($stars));
        foreach ($stars as $id => $count) {
            $res[$id] += $count;
        }

        return $res;
    }

    /**
     * @param array<int> $packageIds
     *
     * @return array<int, int>
     */
    public function getFaverCounts(array $packageIds): array
    {
        $res = $this->fetchFavoriteCounts(array_filter($packageIds, static fn ($id): bool => ctype_digit((string) $id)));
        if (\count($res) === 0) {
            return [];
        }

        $rows = $this->packageRepo->getGitHubStars(array_keys($res));
        foreach ($rows as $row) {
            $res[$row['id']] += $row['gitHubStars'];
        }

        return $res;
    }

    /**
     * @param array<int|string> $packageIds
     *
     * @return array<int, int>
     */
    private function fetchFavoriteCounts(array $packageIds): array
    {
        $packageIds = array_values(array_unique(array_map(intval(...), $packageIds)));
        if (\count($packageIds) === 0) {
            return [];
        }

        $counts = $this->redis->pipeline(static function ($pipe) use ($packageIds): void {
            foreach ($packageIds as $id) {
                $pipe->zcard('pkg:'.$id.':fav');
            }
        });
        \assert(\is_array($counts));

        return array_combine($packageIds, array_map(intval(...), $counts));
    }

    public function isMarked(User $user, Package $package): bool
    {
        return null !== $this->redis->zrank('usr:'.$user->getId().':fav', (string) $package->getId());
    }
}
