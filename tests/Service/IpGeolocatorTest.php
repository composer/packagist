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

use App\Service\IpGeolocator;
use App\Service\IpLookupFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class IpGeolocatorTest extends TestCase
{
    public function testLocatesAnIpAndCachesTheResult(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$url, $options['normalized_headers']['authorization'][0] ?? null];
            // Retries and a long total duration would hold up the admin page when IPinfo is unwell
            self::assertSame(0, $options['max_retries']);
            self::assertSame(3.0, (float) $options['max_duration']);

            return new MockResponse((string) json_encode([
                'ip' => '203.0.113.7',
                'asn' => 'AS64500',
                'as_name' => 'Example Hosting',
                'as_domain' => 'example.net',
                'country_code' => 'DE',
                'country' => 'Germany',
            ]));
        });
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        $location = $geolocator->locate('203.0.113.7');
        self::assertNotNull($location);
        self::assertSame('DE', $location->countryCode);
        self::assertSame('Germany', $location->country);
        self::assertSame('AS64500', $location->asn);
        self::assertSame('Example Hosting', $location->asName);

        self::assertEquals($location, $geolocator->locate('203.0.113.7'));
        self::assertSame([['https://api.ipinfo.io/lite/203.0.113.7', 'Authorization: Bearer secret']], $requests);
    }

    public function testIpv6AddressesCanBeCached(): void
    {
        $client = new MockHttpClient(new MockResponse((string) json_encode(['ip' => '2001:db8::1', 'country_code' => 'FR', 'country' => 'France'])));
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        self::assertSame('France', $geolocator->locate('2001:db8::1')?->country);
        self::assertNull($geolocator->locate('2001:db8::1')?->asName);
    }

    public function testSkipsTheLookupWithoutAToken(): void
    {
        $client = new MockHttpClient(static fn (): never => throw new \LogicException('No request expected'));
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), '');

        self::assertNull($geolocator->locate('203.0.113.7'));
    }

    public function testSkipsTheLookupForAMissingOrInvalidIp(): void
    {
        $client = new MockHttpClient(static fn (): never => throw new \LogicException('No request expected'));
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        self::assertNull($geolocator->locate(null));
        self::assertNull($geolocator->locate('../me?token=x'));
    }

    public function testReturnsNullForAnIpWithoutCountry(): void
    {
        $client = new MockHttpClient(new MockResponse((string) json_encode(['ip' => '10.0.0.1', 'bogon' => true])));
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        self::assertNull($geolocator->locate('10.0.0.1'));
    }

    public function testFailuresAreLoggedWithoutTheIp(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = $message.' '.json_encode($context);
            }
        };
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 503]));
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), $logger, 'secret');

        self::assertNull($geolocator->locate('203.0.113.7'));
        self::assertCount(1, $logger->records);
        self::assertStringContainsString('503', $logger->records[0]);
        self::assertStringNotContainsString('203.0.113.7', $logger->records[0]);
    }

    public function testFailuresAreNotCached(): void
    {
        $client = new MockHttpClient([
            new TransportException('down'),
            new MockResponse('', ['http_code' => 429]),
            new MockResponse((string) json_encode(['country_code' => 'US', 'country' => 'United States'])),
        ]);
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        self::assertNull($geolocator->locate('203.0.113.7'));
        self::assertNull($geolocator->locate('203.0.113.7'));
        self::assertSame('United States', $geolocator->locate('203.0.113.7')?->country);
    }

    public function testLookupTellsAFailureApartFromAnIpWithoutCountry(): void
    {
        $client = new MockHttpClient([
            new MockResponse((string) json_encode(['ip' => '10.0.0.1', 'bogon' => true])),
            new MockResponse('', ['http_code' => 429]),
        ]);
        $geolocator = new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret');

        self::assertNull($geolocator->lookup('10.0.0.1'));
        $this->expectException(IpLookupFailedException::class);
        $geolocator->lookup('203.0.113.7');
    }
}
