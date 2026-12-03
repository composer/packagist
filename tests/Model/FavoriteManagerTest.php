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

namespace App\Tests\Model;

use App\Entity\Package;
use App\Model\FavoriteManager;
use App\Tests\IntegrationTestCase;
use Predis\Client;

class FavoriteManagerTest extends IntegrationTestCase
{
    private FavoriteManager $favoriteManager;
    private Client $redis;
    /** @var list<string> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->favoriteManager = self::getService(FavoriteManager::class);

        $redis = self::getContainer()->get('snc_redis.default');
        self::assertInstanceOf(Client::class, $redis);
        $this->redis = $redis;
    }

    protected function tearDown(): void
    {
        if ($this->keys) {
            $this->redis->del($this->keys);
        }

        parent::tearDown();
    }

    public function testGetFaverCountsAddsFavoritesAndGitHubStars(): void
    {
        [$starred, $favorited, $neither] = $this->createPackages();

        self::assertSame([
            $starred->getId() => 7,
            $favorited->getId() => 2,
            $neither->getId() => 0,
        ], $this->favoriteManager->getFaverCounts([$starred->getId(), $favorited->getId(), $neither->getId()]));
    }

    public function testGetFaverCountsSkipsInvalidIds(): void
    {
        [$starred] = $this->createPackages();

        self::assertSame([$starred->getId() => 7], $this->favoriteManager->getFaverCounts([$starred->getId(), 'nope', '1 OR 1=1']));
        self::assertSame([], $this->favoriteManager->getFaverCounts(['nope']));
        self::assertSame([], $this->favoriteManager->getFaverCounts([]));
    }

    public function testGetFaverCountsForPackagesMatchesGetFaverCount(): void
    {
        $packages = $this->createPackages();

        $expected = [];
        foreach ($packages as $package) {
            $expected[$package->getId()] = $this->favoriteManager->getFaverCount($package);
        }

        self::assertSame([7, 2, 0], array_values($expected));
        self::assertSame($expected, $this->favoriteManager->getFaverCountsForPackages($packages));
        self::assertSame([], $this->favoriteManager->getFaverCountsForPackages([]));
    }

    /**
     * @return array{Package, Package, Package}
     */
    private function createPackages(): array
    {
        $starred = self::createPackage('favs/starred', 'https://example.com/favs/starred');
        $starred->setGitHubStars(6);
        $favorited = self::createPackage('favs/favorited', 'https://example.com/favs/favorited');
        $neither = self::createPackage('favs/neither', 'https://example.com/favs/neither');
        $this->store($starred, $favorited, $neither);

        $this->favorite($starred, 1);
        $this->favorite($favorited, 1, 2);
        $this->favorite($neither);

        return [$starred, $favorited, $neither];
    }

    private function favorite(Package $package, int ...$userIds): void
    {
        $key = 'pkg:'.$package->getId().':fav';
        $this->keys[] = $key;
        $this->redis->del($key);
        foreach ($userIds as $userId) {
            $this->redis->zadd($key, [$userId => time()]);
        }
    }
}
