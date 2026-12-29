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

namespace App\Tests\Package;

use App\Entity\Package;
use App\Model\DownloadManager;
use App\Package\RemoteIdMismatchResolver;
use App\Package\RemoteIdMismatchVerdict;
use App\Service\FallbackGitHubAuthProvider;
use App\Tests\Fixtures\Fixtures;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Predis\Connection\ConnectionException;
use Predis\Connection\NodeConnectionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RemoteIdMismatchResolverTest extends TestCase
{
    use Fixtures;

    private const string BEFORE_GRACE_END = '2026-12-10 12:00:00 UTC';
    private const string AFTER_GRACE_END = '2027-01-07 00:00:00 UTC';

    /** @var list<string> */
    private array $requestedUrls = [];

    public function testSameRemoteIdMatchesWithoutAskingGitHub(): void
    {
        $verdict = $this->createResolver([])->resolve($this->createGitHubPackage(), 'github.com/1', '10')->verdict;

        self::assertSame(RemoteIdMismatchVerdict::Matches, $verdict);
        self::assertSame([], $this->requestedUrls);
    }

    public function testKnownRepositoryOwnedBySameAccountIsAdopted(): void
    {
        $mismatch = $this->createResolver([new MockResponse(json_encode(['id' => 1, 'full_name' => 'acme/old', 'owner' => ['id' => 10]]))])
            ->resolve($this->createGitHubPackage(), 'github.com/2', '10');

        self::assertSame(RemoteIdMismatchVerdict::SameOwner, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->adoptsNewId());
        self::assertSame(['https://api.github.com/repositories/1'], $this->requestedUrls);
    }

    #[TestWith([self::BEFORE_GRACE_END])]
    #[TestWith([self::AFTER_GRACE_END])]
    public function testKnownRepositoryUnderAnotherOwnerFreezesEvenDuringTheGracePeriod(string $now): void
    {
        $mismatch = $this->createResolver([new MockResponse(json_encode(['id' => 1, 'full_name' => 'acme-renamed/old', 'owner' => ['id' => 10]]))], $now)
            ->resolve($this->createGitHubPackage(), 'github.com/2', '20');

        self::assertSame(RemoteIdMismatchVerdict::OtherOwner, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->freezes());
        self::assertSame('Repository github.com/1 now lives at acme-renamed/old, the package URL points to github.com/2 from another owner', $mismatch->describe('github.com/1', 'github.com/2'));
    }

    public function testUnknownNewOwnerIsNotTakenForTheSameOwner(): void
    {
        $mismatch = $this->createResolver([new MockResponse(json_encode(['id' => 1, 'full_name' => 'acme/old']))])
            ->resolve($this->createGitHubPackage(), 'github.com/2', null);

        self::assertSame(RemoteIdMismatchVerdict::OtherOwner, $mismatch->verdict);
    }

    #[TestWith([999, false])]
    #[TestWith([1000, true])]
    #[TestWith([null, true])]
    public function testDeletedRepositoryIsAdoptedDuringTheGracePeriodWhateverTheDownloads(?int $downloads, bool $notifyAdmins): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], self::BEFORE_GRACE_END, downloads: $downloads)
            ->resolve($this->createGitHubPackage(), 'github.com/2', '20');

        self::assertSame(RemoteIdMismatchVerdict::GracePeriod, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->adoptsNewId());
        self::assertSame($notifyAdmins, $mismatch->notifyAdmins);
    }

    #[TestWith([999, RemoteIdMismatchVerdict::LowDownloads])]
    #[TestWith([1000, RemoteIdMismatchVerdict::Popular])]
    public function testDeletedRepositoryAfterTheGracePeriodDependsOnDownloads(int $downloads, RemoteIdMismatchVerdict $expected): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], self::AFTER_GRACE_END, downloads: $downloads)
            ->resolve($this->createGitHubPackage(), 'github.com/2', '20');

        self::assertSame($expected, $mismatch->verdict);
    }

    #[TestWith([self::BEFORE_GRACE_END])]
    #[TestWith([self::AFTER_GRACE_END])]
    public function testDeletedRepositoryIsAdoptedWhenTheKnownOwnerRecreatedIt(string $now): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], $now, downloads: 1000)
            ->resolve($this->createGitHubPackage('10'), 'github.com/2', '10');

        self::assertSame(RemoteIdMismatchVerdict::SameOwner, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->adoptsNewId());
    }

    #[TestWith([self::BEFORE_GRACE_END])]
    #[TestWith([self::AFTER_GRACE_END])]
    public function testDeletedRepositoryRecreatedByAnotherAccountFreezesWhateverTheDownloads(string $now): void
    {
        // a deleted account's name re-registered by someone else gets a new account id
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], $now, downloads: 0)
            ->resolve($this->createGitHubPackage('10'), 'github.com/2', '20');

        self::assertSame(RemoteIdMismatchVerdict::OwnerChanged, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->freezes());
        self::assertSame('Repository github.com/1 was replaced by github.com/2 from another account', $mismatch->describe('github.com/1', 'github.com/2'));
    }

    public function testDeletedRepositoryWithAnUnknownNewOwnerFallsBackToDownloads(): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], self::AFTER_GRACE_END, downloads: 1000)
            ->resolve($this->createGitHubPackage('10'), 'github.com/2', null);

        self::assertSame(RemoteIdMismatchVerdict::Popular, $mismatch->verdict);
    }

    public function testRepositoryMarkedGoneIsNeverReplacedBlindly(): void
    {
        $mismatch = $this->createResolver([], self::BEFORE_GRACE_END, downloads: 0)
            ->resolve($this->createGitHubPackage(Package::REMOTE_OWNER_GONE), 'github.com/2', '10');

        self::assertSame(RemoteIdMismatchVerdict::OwnerChanged, $mismatch->verdict);
        self::assertSame([], $this->requestedUrls);
        self::assertSame('The repository was deleted, the package URL now points to github.com/2', $mismatch->describe('', 'github.com/2'));
    }

    public function testUnreadableDownloadsAfterTheGracePeriodDecideNothing(): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 404])], self::AFTER_GRACE_END, downloads: null)
            ->resolve($this->createGitHubPackage(), 'github.com/2', '20');

        self::assertSame(RemoteIdMismatchVerdict::Unknown, $mismatch->verdict);
        self::assertSame('Could not check whether github.com/1 may be replaced by github.com/2', $mismatch->describe('github.com/1', 'github.com/2'));
    }

    public function testFailedLookupDecidesNothing(): void
    {
        $mismatch = $this->createResolver([new MockResponse('', ['http_code' => 502])])
            ->resolve($this->createGitHubPackage(), 'github.com/2', '20');

        self::assertSame(RemoteIdMismatchVerdict::Unknown, $mismatch->verdict);
        self::assertFalse($mismatch->verdict->adoptsNewId());
        self::assertFalse($mismatch->verdict->freezes());
    }

    public function testGitLabMismatchStillFreezes(): void
    {
        $package = self::createPackage('acme/pkg', 'https://gitlab.com/acme/pkg', 'gitlab.com/1');

        $mismatch = $this->createResolver([])->resolve($package, 'gitlab.com/2', null);

        self::assertSame(RemoteIdMismatchVerdict::Unsupported, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->freezes());
        self::assertSame([], $this->requestedUrls);
    }

    #[TestWith(['https://gitlab.com/acme/pkg', 'gitlab.com/1', 'gitlab.com/2'])]
    #[TestWith(['https://bitbucket.org/acme/pkg', 'bitbucket.org/aaaa', 'bitbucket.org/bbbb'])]
    #[TestWith(['https://codeberg.org/acme/pkg', 'codeberg.org/1', 'codeberg.org/2'])]
    public function testOtherHostsAdoptOnlyFromTheKnownOwner(string $url, string $knownRemoteId, string $newRemoteId): void
    {
        $package = self::createPackage('acme/pkg', $url, $knownRemoteId);
        $package->setRemoteId($knownRemoteId, '10');
        $resolver = $this->createResolver([]);

        self::assertSame(RemoteIdMismatchVerdict::SameOwner, $resolver->resolve($package, $newRemoteId, '10')->verdict);
        self::assertSame(RemoteIdMismatchVerdict::OwnerChanged, $resolver->resolve($package, $newRemoteId, '20')->verdict);
        self::assertSame(RemoteIdMismatchVerdict::Unsupported, $resolver->resolve($package, $newRemoteId, null)->verdict);
        self::assertSame([], $this->requestedUrls);
    }

    public function testOwnerIdsFromSelfHostedServersAreNotTrusted(): void
    {
        $package = self::createPackage('acme/pkg', 'https://git.example.org/acme/pkg', 'git.example.org/1');
        $package->setRemoteId('git.example.org/1', '10');

        $mismatch = $this->createResolver([])->resolve($package, 'git.example.org/2', '10');

        self::assertSame(RemoteIdMismatchVerdict::Unsupported, $mismatch->verdict);
        self::assertTrue($mismatch->verdict->freezes());
    }

    public function testOwnerIdsFromAnotherHostAreNotCompared(): void
    {
        $package = self::createPackage('acme/pkg', 'https://gitlab.com/acme/pkg', 'gitlab.com/1');
        $package->setRemoteId('gitlab.com/1', '10');

        $mismatch = $this->createResolver([])->resolve($package, 'codeberg.org/2', '10');

        self::assertSame(RemoteIdMismatchVerdict::Unsupported, $mismatch->verdict);
    }

    public function testFetchCurrentRepository(): void
    {
        $resolver = $this->createResolver([
            new MockResponse(json_encode(['id' => 2, 'owner' => ['id' => 20]])),
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['http_code' => 500]),
        ]);
        $package = $this->createGitHubPackage();

        self::assertSame(['remoteId' => 'github.com/2', 'ownerId' => '20'], $resolver->fetchCurrentRepository($package));
        self::assertNull($resolver->fetchCurrentRepository($package));
        self::assertFalse($resolver->fetchCurrentRepository($package));
        self::assertSame(array_fill(0, 3, 'https://api.github.com/repos/acme/pkg'), $this->requestedUrls);
    }

    private function createGitHubPackage(?string $ownerId = null): Package
    {
        $package = self::createPackage('acme/pkg', 'https://github.com/acme/pkg', 'github.com/1');
        $package->setRemoteId('github.com/1', $ownerId);

        return $package;
    }

    /**
     * @param list<MockResponse> $responses
     * @param int|null           $downloads null for Redis being down
     */
    private function createResolver(array $responses, string $now = self::BEFORE_GRACE_END, ?int $downloads = 0): RemoteIdMismatchResolver
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->requestedUrls[] = $url;

            return array_shift($responses) ?? throw new \LogicException('Unexpected request to '.$url);
        });

        $downloadManager = $this->createStub(DownloadManager::class);
        if (null === $downloads) {
            $downloadManager->method('getTotalDownloads')->willThrowException(new ConnectionException($this->createStub(NodeConnectionInterface::class), 'down'));
        } else {
            $downloadManager->method('getTotalDownloads')->willReturn($downloads);
        }

        return new RemoteIdMismatchResolver($httpClient, $this->createStub(FallbackGitHubAuthProvider::class), $downloadManager, new MockClock($now), new NullLogger());
    }
}
