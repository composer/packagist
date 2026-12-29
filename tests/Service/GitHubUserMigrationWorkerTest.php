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
use App\Entity\PackageFreezeReason;
use App\Service\GitHubUserMigrationWorker;
use App\Service\Scheduler;
use Doctrine\ORM\EntityManager;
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
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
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

        $package = $this->createPackage();

        // NoPrivateNetworkHttpClient resolves hostnames before the mock sees them, so pin the IP to stay off DNS
        $httpClient = new NoPrivateNetworkHttpClient($client)->withOptions(['resolve' => ['api.github.com' => '140.82.112.6']]);
        $worker = new GitHubUserMigrationWorker(new NullLogger(), $this->createStub(ManagerRegistry::class), $httpClient, 'secret', $this->createStub(Scheduler::class));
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
        ], array_map(static fn (array $request): array => [$request[0], $request[1]], $requests));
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

        return new GitHubUserMigrationWorker(new NullLogger(), $this->createStub(ManagerRegistry::class), $httpClient, 'secret', $this->createStub(Scheduler::class));
    }

    public function testRenamedRepositoryIsUpdatedBeforeHooksAreChangedAndVersionUrlsAreRewritten(): void
    {
        $requests = [];
        $hook = self::hook(1, ['push']);
        $hook['url'] = 'https://api.github.com/repos/acme/renamed/hooks/1';
        $package = $this->createPackage();

        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->once())->method('scheduleUpdate')->with($package, 'github hook migration', true, false, null, true);

        $worker = $this->createWorker([$hook], $requests, $scheduler);
        self::assertTrue($worker->setupWebHook('gho_token', $package));

        self::assertSame('https://github.com/acme/renamed', $package->getRepository());
        self::assertSame(['GET', 'FLUSH', 'PATCH'], array_column($requests, 0));
    }

    public function testRepositoryRenameIsReadFromTheCreatedHookWhenNoneExisted(): void
    {
        $requests = [];
        $package = $this->createPackage();

        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->once())->method('scheduleUpdate');

        $worker = $this->createWorker([], $requests, $scheduler, createdHookUrl: 'https://api.github.com/repos/acme/renamed/hooks/1');
        self::assertTrue($worker->setupWebHook('gho_token', $package));

        self::assertSame('https://github.com/acme/renamed', $package->getRepository());
        self::assertSame(['GET', 'POST', 'FLUSH'], array_column($requests, 0));
    }

    public function testRenamedFrozenRepositoryIsNotScheduledForUpdate(): void
    {
        $requests = [];
        $hook = self::hook(1, ['push', 'repository_advisory']);
        $hook['url'] = 'https://api.github.com/repos/acme/renamed/hooks/1';
        $package = $this->createPackage();
        $package->freeze(PackageFreezeReason::Spam);

        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->never())->method('scheduleUpdate');

        $worker = $this->createWorker([$hook], $requests, $scheduler);
        self::assertFalse($worker->setupWebHook('gho_token', $package));

        self::assertSame('https://github.com/acme/renamed', $package->getRepository());
    }

    public function testUnrenamedRepositoryIsLeftAlone(): void
    {
        $requests = [];
        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->never())->method('scheduleUpdate');

        $worker = $this->createWorker([self::hook(1, ['push'])], $requests, $scheduler);
        self::assertTrue($worker->setupWebHook('gho_token', $this->createPackage()));

        self::assertNotContains('FLUSH', array_column($requests, 0));
    }

    /**
     * @param list<array<string, mixed>>                             $hooks
     * @param list<array{string, string, array<string, mixed>|null}> $requests
     */
    private function createWorker(array $hooks, array &$requests, ?Scheduler $scheduler = null, string $createdHookUrl = 'https://api.github.com/repos/acme/widget/hooks/9'): GitHubUserMigrationWorker
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $hooks, $createdHookUrl): MockResponse {
            $requests[] = [$method, $url, isset($options['body']) ? json_decode($options['body'], true) : null];
            if ('GET' === $method) {
                return new MockResponse(json_encode($hooks, \JSON_THROW_ON_ERROR));
            }
            if ('POST' === $method) {
                return new MockResponse(json_encode(['id' => 9, 'url' => $createdHookUrl], \JSON_THROW_ON_ERROR), ['http_code' => 201]);
            }

            return new MockResponse('{}');
        });

        $httpClient = new NoPrivateNetworkHttpClient($client)->withOptions(['resolve' => ['api.github.com' => '140.82.112.6']]);

        $em = $this->createStub(EntityManager::class);
        $em->method('flush')->willReturnCallback(static function () use (&$requests): void {
            $requests[] = ['FLUSH', '', null];
        });
        $doctrine = $this->createStub(ManagerRegistry::class);
        $doctrine->method('getManager')->willReturn($em);

        return new GitHubUserMigrationWorker(new NullLogger(), $doctrine, $httpClient, 'secret', $scheduler ?? $this->createStub(Scheduler::class));
    }

    private function createPackage(): Package
    {
        $package = new Package();
        // set by reflection, setRepository() would probe GitHub
        new \ReflectionProperty(Package::class, 'repository')->setValue($package, 'https://github.com/acme/widget');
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
