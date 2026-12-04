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

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\UriSigner;

class UriSignerExpirationTest extends KernelTestCase
{
    public function testSignedUrlsExpireAfterAnHour(): void
    {
        $signer = self::getContainer()->get('uri_signer');
        self::assertInstanceOf(UriSigner::class, $signer);

        $signed = $signer->sign('/profile/security');
        parse_str((string) parse_url($signed, \PHP_URL_QUERY), $query);

        self::assertIsNumeric($query['_expiration'] ?? null);
        self::assertEqualsWithDelta(time() + 3600, (int) $query['_expiration'], 5);
        self::assertTrue($signer->check($signed));
    }
}
