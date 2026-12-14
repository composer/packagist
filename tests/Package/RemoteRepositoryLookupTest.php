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

use App\Package\FoundRemoteRepository;
use App\Package\RemoteRepositoryIdentity;
use App\Package\RemoteRepositoryLookup;
use App\Package\RemoteRepositoryLookupOutcome;
use App\Package\RemoteRepositoryRateLimitedException;
use App\Service\FallbackGitHubAuthProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class RemoteRepositoryLookupTest extends TestCase
{
    /** @var list<string> */
    private array $requestedUrls = [];

    #[TestWith(['https://github.com/acme/pkg', 'https://api.github.com/repos/acme/pkg', ['id' => 1, 'owner' => ['id' => 10]], 'github.com/1', '10'])]
    #[TestWith(['https://github.com/acme/pkg.git', 'https://api.github.com/repos/acme/pkg', ['id' => 1, 'owner' => ['id' => 10]], 'github.com/1', '10'])]
    #[TestWith(['https://gitlab.com/acme/sub/pkg', 'https://gitlab.com/api/v4/projects/acme%2Fsub%2Fpkg', ['id' => 1, 'namespace' => ['id' => 10]], 'gitlab.com/1', '10'])]
    #[TestWith(['https://bitbucket.org/acme/pkg.git', 'https://api.bitbucket.org/2.0/repositories/acme/pkg?fields=uuid,workspace.uuid,links.html.href', ['uuid' => '{aaaa}', 'workspace' => ['uuid' => '{bbbb}']], 'bitbucket.org/aaaa', 'bbbb'])]
    #[TestWith(['https://codeberg.org/acme/pkg', 'https://codeberg.org/api/v1/repos/acme/pkg', ['id' => 1, 'owner' => ['id' => 10]], 'codeberg.org/1', '10'])]
    public function testLooksUpEachHost(string $url, string $apiUrl, array $response, string $remoteId, string $ownerId): void
    {
        $result = $this->createLookup([new MockResponse(json_encode($response))])->lookup($url);

        self::assertEquals(new FoundRemoteRepository(new RemoteRepositoryIdentity($remoteId, $ownerId)), $result);
        self::assertSame([$apiUrl], $this->requestedUrls);
    }

    #[TestWith(['https://github.com/acme/pkg', ['html_url' => 'https://github.com/acme/renamed'], 'https://github.com/acme/renamed'])]
    #[TestWith(['https://github.com/acme/pkg.git', ['html_url' => 'https://github.com/new-owner/pkg'], 'https://github.com/new-owner/pkg.git'])]
    #[TestWith(['https://github.com/acme/pkg', ['html_url' => 'https://github.com/Acme/Pkg'], null])]
    #[TestWith(['https://github.com/acme/pkg.git', ['html_url' => 'https://github.com/acme/pkg'], null])]
    #[TestWith(['https://github.com/acme/pkg', ['html_url' => 'https://gitlab.com/acme/other'], null])]
    #[TestWith(['https://github.com/acme/pkg', ['html_url' => 'https://github.com/acme/other/tree/main'], null])]
    #[TestWith(['https://github.com/acme/pkg', [], null])]
    #[TestWith(['https://gitlab.com/acme/pkg', ['web_url' => 'https://gitlab.com/acme/sub/renamed'], 'https://gitlab.com/acme/sub/renamed'])]
    #[TestWith(['https://bitbucket.org/acme/pkg.git', ['links' => ['html' => ['href' => 'https://bitbucket.org/acme/renamed']]], 'https://bitbucket.org/acme/renamed.git'])]
    public function testReportsMovedRepositoriesOnTheSameHost(string $url, array $urlData, ?string $movedTo): void
    {
        $host = parse_url($url, \PHP_URL_HOST);
        $ids = match ($host) {
            'bitbucket.org' => ['uuid' => '{aaaa}', 'workspace' => ['uuid' => '{bbbb}']],
            'gitlab.com' => ['id' => 1, 'namespace' => ['id' => 10]],
            default => ['id' => 1, 'owner' => ['id' => 10]],
        };

        $result = $this->createLookup([new MockResponse(json_encode($ids + $urlData))])->lookup($url);

        self::assertInstanceOf(FoundRemoteRepository::class, $result);
        self::assertSame($movedTo, $result->movedTo);
    }

    #[TestWith(['https://example.org/acme/pkg.git'])]
    #[TestWith(['https://github.com/acme/pkg/extra'])]
    #[TestWith(['https://github.com/acme'])]
    public function testUnsupportedUrlsAreNotLookedUp(string $url): void
    {
        self::assertSame(RemoteRepositoryLookupOutcome::Unsupported, $this->createLookup([])->lookup($url));
        self::assertSame([], $this->requestedUrls);
    }

    #[TestWith([404, RemoteRepositoryLookupOutcome::Gone])]
    #[TestWith([410, RemoteRepositoryLookupOutcome::Gone])]
    #[TestWith([500, RemoteRepositoryLookupOutcome::Failed])]
    #[TestWith([403, RemoteRepositoryLookupOutcome::Failed])]
    public function testErrorStatuses(int $status, RemoteRepositoryLookupOutcome $expected): void
    {
        self::assertSame($expected, $this->createLookup([new MockResponse('', ['http_code' => $status])])->lookup('https://github.com/acme/pkg'));
    }

    public function testResponsesWithoutRepositoryIdFail(): void
    {
        self::assertSame(RemoteRepositoryLookupOutcome::Failed, $this->createLookup([new MockResponse('{"owner": {"id": 10}}')])->lookup('https://github.com/acme/pkg'));
        self::assertSame(RemoteRepositoryLookupOutcome::Failed, $this->createLookup([new MockResponse('not json')])->lookup('https://github.com/acme/pkg'));
    }

    #[TestWith([429, ['retry-after' => '30'], '2026-12-13 12:00:30'])]
    #[TestWith([403, ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1797163800'], '2026-12-13 12:10:00'])]
    #[TestWith([429, [], null])]
    public function testRateLimitsAreReportedWithTheirReset(int $status, array $headers, ?string $retryAt): void
    {
        try {
            $this->createLookup([new MockResponse('', ['http_code' => $status, 'response_headers' => $headers])])->lookup('https://github.com/acme/pkg');
            self::fail('Expected a rate limit');
        } catch (RemoteRepositoryRateLimitedException $e) {
            self::assertSame('github.com', $e->host);
            self::assertSame($retryAt, $e->retryAt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function createLookup(array $responses): RemoteRepositoryLookup
    {
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$responses): MockResponse {
            $this->requestedUrls[] = $url;

            return array_shift($responses) ?? throw new \LogicException('Unexpected request to '.$url);
        });

        return new RemoteRepositoryLookup($httpClient, $this->createStub(FallbackGitHubAuthProvider::class), new MockClock('2026-12-13 12:00:00 UTC'));
    }
}
