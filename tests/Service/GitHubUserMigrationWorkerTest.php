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

namespace App\Tests\Service;

use App\Entity\Package;
use App\Service\GitHubUserMigrationWorker;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;

class GitHubUserMigrationWorkerTest extends TestCase
{
    public function testExistingHooksAreUpdatedToReportRepositoryAdvisories(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, isset($options['body']) ? json_decode($options['body'], true) : null];
            if ('GET' === $method) {
                return new MockResponse(json_encode([[
                    'id' => 1,
                    'name' => 'web',
                    'active' => true,
                    'events' => ['push'],
                    'config' => ['url' => GitHubUserMigrationWorker::HOOK_URL, 'content_type' => 'json', 'insecure_ssl' => '0'],
                    'updated_at' => '2026-01-01T00:00:00Z',
                    'url' => 'https://api.github.com/repos/acme/widget/hooks/1',
                ]], \JSON_THROW_ON_ERROR));
            }

            return new MockResponse('{}');
        });

        $package = new Package();
        $package->setRepository('https://github.com/acme/widget');
        $package->setAutoUpdated(Package::AUTO_GITHUB_HOOK);

        // NoPrivateNetworkHttpClient resolves hostnames before the mock sees them, so pin the IP to stay off DNS
        $httpClient = new NoPrivateNetworkHttpClient($client)->withOptions(['resolve' => ['api.github.com' => '140.82.112.6']]);
        $worker = new GitHubUserMigrationWorker(new NullLogger(), $this->createStub(ManagerRegistry::class), $httpClient, 'secret');
        self::assertTrue($worker->setupWebHook('gho_token', $package));

        self::assertSame('PATCH', $requests[1][0]);
        self::assertSame('https://api.github.com/repos/acme/widget/hooks/1', $requests[1][1]);
        self::assertSame(['push', 'repository_advisory'], $requests[1][2]['events']);
    }

    public function testDuplicateHooksAreDeletedBeforeUpdatingTheKeptOne(): void
    {
        $requests = [];
        $hooks = [self::hook(1, ['push']), self::hook(2, ['push'])];
        $worker = $this->createWorker($hooks, $requests);

        self::assertTrue($worker->setupWebHook('gho_token', $this->createPackage()));

        self::assertSame([
            ['GET', 'https://api.github.com/repos/acme/widget/hooks'],
            ['DELETE', 'https://api.github.com/repos/acme/widget/hooks/2'],
            ['PATCH', 'https://api.github.com/repos/acme/widget/hooks/1'],
        ], array_map(static fn (array $request) => [$request[0], $request[1]], $requests));
        self::assertSame(['push', 'repository_advisory'], $requests[2][2]['events'] ?? null);
    }

    public function testValidHookIsLeftUnchanged(): void
    {
        $requests = [];
        $worker = $this->createWorker([self::hook(1, ['push', 'repository_advisory'])], $requests);

        self::assertFalse($worker->setupWebHook('gho_token', $this->createPackage()));

        self::assertCount(1, $requests);
        self::assertSame('GET', $requests[0][0]);
    }

    public function testBlockedRepositoryIsReportedAsFailedInsteadOfThrowing(): void
    {
        $worker = $this->createFailingWorker(451, ['message' => 'Repository access blocked', 'block' => ['reason' => 'dmca']]);

        self::assertSame(
            ['message' => 'GitHub has blocked access to the repository, for example after a DMCA takedown', 'html' => false],
            $worker->setupWebHook('gho_token', $this->createPackage()),
        );
    }

    public function testUnexpectedErrorIsRethrown(): void
    {
        $worker = $this->createFailingWorker(500, ['message' => 'Server Error']);

        $this->expectException(ServerExceptionInterface::class);
        $worker->setupWebHook('gho_token', $this->createPackage());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createFailingWorker(int $status, array $body): GitHubUserMigrationWorker
    {
        $client = new MockHttpClient(new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), ['http_code' => $status]));
        $httpClient = new NoPrivateNetworkHttpClient($client)->withOptions(['resolve' => ['api.github.com' => '140.82.112.6']]);

        return new GitHubUserMigrationWorker(new NullLogger(), $this->createStub(ManagerRegistry::class), $httpClient, 'secret');
    }

    /**
     * @param list<array<string, mixed>>                             $hooks
     * @param list<array{string, string, array<string, mixed>|null}> $requests
     */
    private function createWorker(array $hooks, array &$requests): GitHubUserMigrationWorker
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $hooks) {
            $requests[] = [$method, $url, isset($options['body']) ? json_decode($options['body'], true) : null];
            if ('GET' === $method) {
                return new MockResponse(json_encode($hooks, \JSON_THROW_ON_ERROR));
            }

            return new MockResponse('{}');
        });

        $httpClient = new NoPrivateNetworkHttpClient($client)->withOptions(['resolve' => ['api.github.com' => '140.82.112.6']]);

        return new GitHubUserMigrationWorker(new NullLogger(), $this->createStub(ManagerRegistry::class), $httpClient, 'secret');
    }

    private function createPackage(): Package
    {
        $package = new Package();
        $package->setRepository('https://github.com/acme/widget');
        $package->setAutoUpdated(Package::AUTO_GITHUB_HOOK);

        return $package;
    }

    /**
     * @param list<string> $events
     *
     * @return array<string, mixed>
     */
    private static function hook(int $id, array $events): array
    {
        return [
            'id' => $id,
            'name' => 'web',
            'active' => true,
            'events' => $events,
            'config' => ['url' => GitHubUserMigrationWorker::HOOK_URL, 'content_type' => 'json', 'insecure_ssl' => '0'],
            'updated_at' => '2026-01-01T00:00:00Z',
            'url' => 'https://api.github.com/repos/acme/widget/hooks/'.$id,
        ];
    }
}
