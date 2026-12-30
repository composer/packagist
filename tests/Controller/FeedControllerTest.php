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

use App\Audit\VersionDeletionReason;
use App\Entity\PackageFreezeReason;
use App\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class FeedControllerTest extends IntegrationTestCase
{
    #[DataProvider('provideForFeed')]
    public function testFeedAction(string $feed, string $format, ?string $vendor = null): void
    {
        $url = static::getContainer()->get(UrlGeneratorInterface::class)->generate($feed, ['_format' => $format, 'vendor' => $vendor]);

        $this->client->request('GET', $url);

        $response = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $this->assertStringContainsString($format, $response->getContent());

        if ($vendor !== null) {
            $this->assertStringContainsString($vendor, $response->getContent());
        }
    }

    public static function provideForFeed(): array
    {
        return [
            ['feed_packages', 'rss'],
            ['feed_packages', 'atom'],
            ['feed_releases', 'rss'],
            ['feed_releases', 'atom'],
            ['feed_vendor', 'rss', 'symfony'],
            ['feed_vendor', 'atom', 'symfony'],
        ];
    }

    public function testReleasesFeedLeavesOutPulledVersions(): void
    {
        $package = self::createPackage('acme/feed', 'https://example.com/acme/feed');
        $released = self::createVersion($package, '1.0.0', releasedAt: new \DateTimeImmutable('-2 hours'));
        $pulled = self::createVersion($package, '2.0.0', releasedAt: new \DateTimeImmutable('-1 hour'));
        $pulled->setSoftDeletedAt(new \DateTimeImmutable());
        $pulled->setDeletionReason(VersionDeletionReason::DeletedByAdmin);
        $this->store($package, $released, $pulled);

        $this->client->request('GET', '/feeds/releases.rss');

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('acme/feed (1.0.0)', $content);
        self::assertStringNotContainsString('acme/feed (2.0.0)', $content);
    }

    #[TestWith(['/feeds/releases.rss'])]
    #[TestWith(['/feeds/extension-releases.rss'])]
    #[TestWith(['/feeds/vendor.acme.rss'])]
    #[TestWith(['/feeds/package.acme/malware.rss', false])]
    public function testReleaseFeedsLeaveOutSuppressedPackages(string $url, bool $listsActive = true): void
    {
        $active = self::createPackage('acme/active', 'https://example.com/acme/active');
        $malware = self::createPackage('acme/malware', 'https://example.com/acme/malware');
        $malware->freeze(PackageFreezeReason::Malware);
        $versions = [];
        foreach ([$active, $malware] as $package) {
            $version = self::createVersion($package, '1.0.0', releasedAt: new \DateTimeImmutable('-1 hour'));
            $version->setType('php-ext');
            $versions[] = $version;
        }
        $this->store($active, $malware, ...$versions);

        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame($listsActive, str_contains($content, 'acme/active (1.0.0)'));
        self::assertStringNotContainsString('acme/malware (1.0.0)', $content);
    }
}
