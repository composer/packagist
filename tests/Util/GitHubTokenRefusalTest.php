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

namespace App\Tests\Util;

use App\Util\GitHubTokenRefusal;
use Composer\Downloader\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Single-signal cases are covered through LoggingHttpDownloaderTest::refusalProvider
class GitHubTokenRefusalTest extends TestCase
{
    /**
     * @param list<string> $headers
     */
    #[DataProvider('provideFailures')]
    public function testFromFailure(?GitHubTokenRefusal $expected, int $code, ?int $statusCode, array $headers, string $body = ''): void
    {
        $exception = new TransportException('test', $code);
        if (null !== $statusCode) {
            $exception->setStatusCode($statusCode);
        }
        $exception->setHeaders($headers);
        $exception->setResponse($body);

        self::assertSame($expected, GitHubTokenRefusal::fromFailure($exception));
    }

    /**
     * @return iterable<string, array{0: ?GitHubTokenRefusal, 1: int, 2: ?int, 3: list<string>, 4?: string}>
     */
    public static function provideFailures(): iterable
    {
        yield '401 wins over sso header' => [GitHubTokenRefusal::Rejected, 401, null, ['x-github-sso: required']];
        yield 'sso header wins over exhausted rate limit' => [GitHubTokenRefusal::SamlSso, 403, null, ['x-github-sso: required', 'x-ratelimit-remaining: 0']];
        yield 'exhausted rate limit wins over ip allow list' => [GitHubTokenRefusal::RateLimited, 403, null, ['x-ratelimit-remaining: 0'], 'organization has an IP allow list enabled'];
        yield 'status code takes precedence over exception code' => [GitHubTokenRefusal::Rejected, 403, 401, []];
        yield 'exception code is ignored when a status code is set' => [null, 401, 403, []];
        yield 'exception code is used without a status code' => [GitHubTokenRefusal::Rejected, 401, null, []];
        yield '403 without a refusal signal' => [null, 403, null, ['x-ratelimit-remaining: 10'], 'forbidden'];
    }
}
