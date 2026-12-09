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
}
