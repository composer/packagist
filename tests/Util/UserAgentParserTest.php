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

use App\Util\UserAgentParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UserAgentParserTest extends TestCase
{
    private const array NOTHING_PARSED = [
        'composer' => null,
        'composerMajor' => null,
        'php' => null,
        'phpMinor' => null,
        'platformPhpMinor' => null,
        'os' => null,
        'http' => null,
        'ci' => null,
        'agent' => null,
        'command' => null,
        'operation' => null,
    ];

    /**
     * @param array<string, string|bool|null> $expected
     */
    #[DataProvider('provideUserAgents')]
    public function testParse(?string $userAgent, array $expected): void
    {
        $parser = new UserAgentParser($userAgent);

        $actual = [
            'composer' => $parser->getComposerVersion(),
            'composerMajor' => $parser->getComposerMajorVersion(),
            'php' => $parser->getPhpVersion(),
            'phpMinor' => $parser->getPhpMinorVersion(),
            'platformPhpMinor' => $parser->getPhpMinorPlatformVersion(),
            'os' => $parser->getOs(),
            'http' => $parser->getHttpVersion(),
            'ci' => $parser->getCI(),
            'agent' => $parser->getAiAgent(),
            'command' => $parser->getCommand(),
            'operation' => $parser->getRunningOperation(),
        ];
        ksort($expected);
        ksort($actual);

        self::assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{?string, array<string, string|bool|null>}>
     */
    public static function provideUserAgents(): iterable
    {
        $base = ['ci' => false] + self::NOTHING_PARSED;

        yield 'null' => [null, self::NOTHING_PARSED];
        yield 'empty' => ['', self::NOTHING_PARSED];
        yield 'browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', self::NOTHING_PARSED];

        yield 'basic' => ['Composer/2.7.7 (Linux; 6.5.0; PHP 8.3.0; curl 8.5)', [
            'composer' => '2.7.7', 'composerMajor' => '2', 'php' => '8.3.0', 'phpMinor' => '8.3', 'os' => 'linux', 'http' => 'curl 8.5',
        ] + $base];

        yield 'everything' => ['Composer/2.9.1 (Darwin; 23.0.0; PHP 8.4.1; curl 8.7.1; Platform-PHP 8.2.0; CI; agent:claude-code; cmd:require,update)', [
            'composer' => '2.9.1', 'composerMajor' => '2', 'php' => '8.4.1', 'phpMinor' => '8.4', 'platformPhpMinor' => '8.2', 'os' => 'darwin',
            'http' => 'curl 8.7', 'ci' => true, 'agent' => 'claude-code', 'command' => 'require', 'operation' => 'update',
        ] + $base];

        yield 'command without operation' => ['Composer/2.8.0 (Linux; 6.1.0; PHP 8.3.12; streams; cmd:update)', [
            'composer' => '2.8.0', 'composerMajor' => '2', 'php' => '8.3.12', 'phpMinor' => '8.3', 'os' => 'linux', 'http' => 'streams', 'command' => 'update',
        ] + $base];

        yield 'wsl1' => ['Composer/2.7.0 (Linux; 4.4.0-19041-Microsoft; PHP 8.3.0)', [
            'composer' => '2.7.0', 'composerMajor' => '2', 'php' => '8.3.0', 'phpMinor' => '8.3', 'os' => 'wsl',
        ] + $base];

        yield 'wsl2' => ['Composer/2.7.0 (Linux; 5.15.153.1-microsoft-standard-WSL2; PHP 8.3.0)', [
            'composer' => '2.7.0', 'composerMajor' => '2', 'php' => '8.3.0', 'phpMinor' => '8.3', 'os' => 'wsl',
        ] + $base];

        yield 'cygwin' => ['Composer/2.7.0 (CYGWIN_NT-10.0-19045; 3.5.3; PHP 8.3.0)', [
            'composer' => '2.7.0', 'composerMajor' => '2', 'php' => '8.3.0', 'phpMinor' => '8.3', 'os' => 'cygwin',
        ] + $base];

        yield 'hhvm' => ['Composer/1.10.0 (Linux; 4.15.0; HHVM 4.0.0; Platform-PHP 7.1.0)', [
            'composer' => '1.10.0', 'composerMajor' => '1', 'php' => 'hhvm-4.0.0', 'phpMinor' => 'hhvm', 'platformPhpMinor' => 'hhvm', 'os' => 'linux',
        ] + $base];

        yield 'source version' => ['Composer/source (Linux; 6.1.0; PHP 7.2.0)', [
            'composer' => 'pre-1.8.5', 'composerMajor' => '1', 'php' => '7.2.0', 'phpMinor' => '7.2', 'os' => 'linux',
        ] + $base];

        yield 'commit hash version' => ['Composer/'.str_repeat('ab', 20).' (Linux; 6.1.0; PHP 7.2.0)', [
            'composer' => 'pre-1.8.5', 'composerMajor' => '1', 'php' => '7.2.0', 'phpMinor' => '7.2', 'os' => 'linux',
        ] + $base];

        yield 'snapshot version drops commit hash' => ['Composer/2.9.0-dev+'.str_repeat('cd', 20).' (Linux; 6.1.0; PHP 8.4.0)', [
            'composer' => '2.9.0-dev', 'composerMajor' => '2', 'php' => '8.4.0', 'phpMinor' => '8.4', 'os' => 'linux',
        ] + $base];

        yield 'unknown php minor' => ['Composer/2.9.0 (Linux; 6.1.0; PHP 9.0.0; Platform-PHP 5.1.0)', [
            'composer' => '2.9.0', 'composerMajor' => '2', 'php' => '9.0.0', 'os' => 'linux',
        ] + $base];
    }
}
