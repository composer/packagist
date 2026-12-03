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

use App\Util\HttpDownloaderOptionsFactory;
use Composer\Util\Platform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HttpDownloaderOptionsFactoryTest extends TestCase
{
    private string|false $previousMaxParallelHttp;

    protected function setUp(): void
    {
        $this->previousMaxParallelHttp = Platform::getEnv('COMPOSER_MAX_PARALLEL_HTTP');
    }

    protected function tearDown(): void
    {
        if (false === $this->previousMaxParallelHttp) {
            Platform::clearEnv('COMPOSER_MAX_PARALLEL_HTTP');
        } else {
            Platform::putEnv('COMPOSER_MAX_PARALLEL_HTTP', $this->previousMaxParallelHttp);
        }
    }

    public function testGetOptions(): void
    {
        $options = HttpDownloaderOptionsFactory::getOptions();

        self::assertContains('User-Agent: Packagist.org', $options['http']['header']);
        self::assertSame(128_000_000, $options['max_file_size']);
        self::assertSame('99', Platform::getEnv('COMPOSER_MAX_PARALLEL_HTTP'));
    }

    #[DataProvider('provideIps')]
    public function testPreventIpAccess(string $ip, bool $blocked): void
    {
        $options = HttpDownloaderOptionsFactory::getOptions();

        self::assertSame($blocked, $options['prevent_ip_access_callable']($ip));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideIps(): iterable
    {
        yield 'ipv4 private' => ['10.0.0.1', true];
        yield 'ipv4 loopback' => ['127.0.0.1', true];
        yield 'ipv4 link-local metadata endpoint' => ['169.254.169.254', true];
        yield 'ipv6 loopback' => ['::1', true];
        yield 'ipv6 unique local' => ['fc00::1', true];
        yield 'ipv6 link-local' => ['fe80::1', true];
        yield 'ipv4 public' => ['8.8.8.8', false];
        yield 'ipv6 public' => ['2001:4860:4860::8888', false];
    }
}
