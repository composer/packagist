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

use App\Util\IpAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpAddressTest extends TestCase
{
    public function testNullPassesThrough(): void
    {
        self::assertNull(IpAddress::stringToBinary(null));
        self::assertNull(IpAddress::binaryToString(null));
    }

    #[DataProvider('provideValidIps')]
    public function testRoundTrip(string $ip): void
    {
        $binary = IpAddress::stringToBinary($ip);

        self::assertNotNull($binary);
        self::assertSame($ip, IpAddress::binaryToString($binary));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideValidIps(): iterable
    {
        yield 'ipv4 loopback' => ['127.0.0.1'];
        yield 'ipv4 public' => ['8.8.8.8'];
        yield 'ipv4 zero' => ['0.0.0.0'];
        yield 'ipv6 loopback' => ['::1'];
        yield 'ipv6 full' => ['2001:db8::1'];
    }

    public function testStringToBinaryThrowsOnInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid IP address: not-an-ip');

        IpAddress::stringToBinary('not-an-ip');
    }

    public function testBinaryToStringThrowsOnInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid binary IP address stored in database');

        IpAddress::binaryToString('not-binary-ip');
    }
}
