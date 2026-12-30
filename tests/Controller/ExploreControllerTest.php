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

namespace App\Tests\Controller;

use App\Entity\PackageFreezeReason;
use App\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Predis\Client;

class ExploreControllerTest extends IntegrationTestCase
{
    #[TestWith(['/explore/'])]
    #[TestWith(['/explore/popular'])]
    #[TestWith(['/explore/popular.json'])]
    public function testListingsLeaveOutSuppressedPackages(string $url): void
    {
        // the random section picks ids from a random offset, so the active package has the highest one
        $malware = self::createPackage('acme/malware', 'https://example.com/acme/malware');
        $malware->freeze(PackageFreezeReason::Malware);
        $this->store($malware);
        $active = self::createPackage('acme/active', 'https://example.com/acme/active');
        $this->store($active);

        $redis = self::getContainer()->get('snc_redis.default');
        self::assertInstanceOf(Client::class, $redis);
        $redis->zadd('downloads:trending', [(string) $malware->getId() => 20, (string) $active->getId() => 10]);

        try {
            $this->client->request('GET', $url);
        } finally {
            $redis->zrem('downloads:trending', (string) $malware->getId(), (string) $active->getId());
        }

        self::assertResponseIsSuccessful();
        $content = str_replace('\\/', '/', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('acme/active', $content);
        self::assertStringNotContainsString('acme/malware', $content);
    }
}
