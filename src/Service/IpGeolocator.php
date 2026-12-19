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

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * Country and network of an IP, from the free IPinfo Lite API. A no-op without IPINFO_TOKEN.
 */
class IpGeolocator
{
    private const string API_URL = 'https://api.ipinfo.io/lite/';
    private const int CACHE_TTL = 7 * 86400;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'IPINFO_TOKEN')]
        private readonly string $token,
    ) {
    }

    #[AsTwigFunction(name: 'ip_lookup_available')]
    public function isAvailable(): bool
    {
        return $this->token !== '';
    }

    /**
     * Null for a failed lookup as well, for pages that just leave the location out.
     */
    public function locate(?string $ip): ?IpLocation
    {
        try {
            return $this->lookup($ip);
        } catch (IpLookupFailedException) {
            return null;
        }
    }

    /**
     * @throws IpLookupFailedException so a failure, which is not cached, can be told apart from an IP without country
     */
    public function lookup(?string $ip): ?IpLocation
    {
        if (!$this->isAvailable() || $ip === null || filter_var($ip, \FILTER_VALIDATE_IP) === false) {
            return null;
        }

        try {
            return $this->cache->get('ipinfo_'.str_replace(':', '_', $ip), function (ItemInterface $item) use ($ip): ?IpLocation {
                $item->expiresAfter(self::CACHE_TTL);

                $data = $this->httpClient->request('GET', self::API_URL.$ip, [
                    'auth_bearer' => $this->token,
                    'max_retries' => 0,
                    'max_duration' => 3,
                ])->toArray();

                if (!isset($data['country_code']) || !\is_string($data['country_code'])) {
                    return null;
                }

                return new IpLocation(
                    countryCode: $data['country_code'],
                    country: \is_string($data['country'] ?? null) ? $data['country'] : $data['country_code'],
                    asn: \is_string($data['asn'] ?? null) ? $data['asn'] : null,
                    asName: \is_string($data['as_name'] ?? null) ? $data['as_name'] : null,
                );
            });
        } catch (\Throwable $e) {
            // The message holds the URL, and so the IP, which only auditors may see
            $this->logger->warning('IPinfo lookup failed', ['exception_class' => $e::class, 'status' => $e instanceof HttpExceptionInterface ? $e->getResponse()->getStatusCode() : null]);

            throw new IpLookupFailedException('IPinfo lookup failed');
        }
    }
}
