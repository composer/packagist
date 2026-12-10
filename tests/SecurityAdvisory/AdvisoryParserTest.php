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

namespace App\Tests\SecurityAdvisory;

use App\SecurityAdvisory\AdvisoryParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class AdvisoryParserTest extends TestCase
{
    #[DataProvider('cveProvider')]
    public function testIsValidCve(bool $expected, string $cve): void
    {
        $this->assertSame($expected, AdvisoryParser::isValidCve($cve));
    }

    public static function cveProvider(): array
    {
        return [
            [true, 'CVE-2022-99999'],
            [false, 'CVE-2022-xxxx'],
        ];
    }

    #[TestWith([true, 'GHSA-h58v-c6rf-g9f7'])]
    #[TestWith([true, 'GHSA-H58V-C6RF-G9F7'])]
    #[TestWith([false, 'GHSA-h58v-c6rf-g9f7-x'])]
    #[TestWith([false, "GHSA-h58v-c6rf-g9f7\n"])]
    #[TestWith([false, 'GHSA-aaaa-c6rf-g9f7'])]
    #[TestWith([false, 'CVE-2022-99999'])]
    #[TestWith([false, null])]
    public function testIsValidGhsa(bool $expected, ?string $ghsa): void
    {
        $this->assertSame($expected, AdvisoryParser::isValidGhsa($ghsa));
    }

    #[TestWith([true, '>=3.3.8,<3.3.15'])]
    #[TestWith([true, '<5.4.52|>=6,<6.4.40'])]
    #[TestWith([true, 'v4.6.*'])]
    #[TestWith([false, '<8.2.5and<9.1.0'])]
    #[TestWith([false, '0.3.0andbelow'])]
    #[TestWith([false, '<=2026.1(latest)'])]
    #[TestWith([true, '11.x'])]
    #[TestWith([false, ''])]
    public function testIsValidVersionConstraint(bool $expected, string $constraint): void
    {
        $this->assertSame($expected, AdvisoryParser::isValidVersionConstraint($constraint));
    }

    public function testNormalizeIdentifiers(): void
    {
        $this->assertSame(
            ['GHSA-H58V-C6RF-G9F7', 'CVE-2022-99999'],
            AdvisoryParser::normalizeIdentifiers(['GHSA-h58v-c6rf-g9f7', null, 'CVE-2022-99999', 'GHSA-H58V-C6RF-G9F7', '']),
        );
    }

    #[DataProvider('titleProvider')]
    public function test(string $expected, string $title): void
    {
        $this->assertSame($expected, AdvisoryParser::titleWithoutCve($title));
    }

    public static function titleProvider(): array
    {
        return [
            ['CSRF token missing in forms', 'CVE-2022-99999999999: CSRF token missing in forms'],
            ['CSRF token missing in forms', 'CVE-2022-xxxx: CSRF token missing in forms'],
            ['CSRF token missing in forms', 'CVE-2022-XXXX: CSRF token missing in forms'],
            ['CSRF token missing in forms', 'CVE-2022-xxxx-2: CSRF token missing in forms'],
        ];
    }
}
