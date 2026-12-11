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

use App\Entity\SecurityAdvisory;
use App\SecurityAdvisory\AdvisoryBlock;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RemoteSecurityAdvisoryTest extends TestCase
{
    public function testCreateFromFriendsOfPhp(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('3f/pygmentize/2017-05-15.yaml', [
            'title' => 'Remote Code Execution',
            'link' => 'https://github.com/dedalozzo/pygmentize/issues/1',
            'cve' => null,
            'branches' => [
                '1.x' => [
                    'time' => 1494806400,
                    'versions' => ['<1.2'],
                ],
            ],
            'reference' => 'composer://3f/pygmentize',
        ]);

        $this->assertSame('3f/pygmentize/2017-05-15.yaml', $advisory->id);
        $this->assertSame('Remote Code Execution', $advisory->title);
        $this->assertSame('https://github.com/dedalozzo/pygmentize/issues/1', $advisory->link);
        $this->assertNull($advisory->cve);
        $this->assertSame('<1.2', $advisory->affectedVersions);
        $this->assertSame('3f/pygmentize', $advisory->packageName);
        $this->assertSame('2017-05-15 00:00:00', $advisory->date->format('Y-m-d H:i:s'));
        $this->assertSame(SecurityAdvisory::PACKAGIST_ORG, $advisory->composerRepository);
        $this->assertNull($advisory->severity);
        $this->assertSame([], $advisory->aliases);
    }

    public function testCreateFromFriendsOfPhpWithGhsa(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('acme/package/CVE-2024-12345.yaml', [
            'title' => 'Remote Code Execution',
            'link' => 'https://github.com/advisories/GHSA-h58v-c6rf-g9f7',
            'cve' => 'CVE-2024-12345',
            'ghsa' => 'GHSA-h58v-c6rf-g9f7',
            'branches' => [
                '1.x' => [
                    'time' => 1494806400,
                    'versions' => ['<1.2'],
                ],
            ],
            'reference' => 'composer://acme/package',
        ]);

        $this->assertSame(['CVE-2024-12345', 'GHSA-h58v-c6rf-g9f7'], $advisory->aliases);
        $this->assertSame(['CVE-2024-12345', 'GHSA-H58V-C6RF-G9F7'], $advisory->getIdentifiers());
    }

    public function testCreateFromFriendsOfPhpIgnoresInvalidGhsa(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('acme/package/2017-05-15.yaml', [
            'title' => 'Remote Code Execution',
            'link' => 'https://example.org',
            'ghsa' => 'GHSA-invalid',
            'branches' => [
                '1.x' => [
                    'time' => 1494806400,
                    'versions' => ['<1.2'],
                ],
            ],
            'reference' => 'composer://acme/package',
        ]);

        $this->assertSame([], $advisory->aliases);
    }

    public function testCreateFromFriendsOfPhpOnlyYearAvailable(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('erusev/parsedown/CVE-2019-10905.yaml', [
            'title' => 'Class-Name Injection',
            'link' => 'https://github.com/erusev/parsedown/issues/699',
            'cve' => 'CVE-2019-10905',
            'branches' => [
                '1.0.x' => [
                    'time' => null,
                    'versions' => ['<1.7.2'],
                ],
            ],
            'reference' => 'composer://erusev/parsedown',
        ]);

        $this->assertSame('2019-01-01 00:00:00', $advisory->date->format('Y-m-d H:i:s'));
    }

    public function testCreateFromFriendsOfPhpOnlyYearButBranchDatesAvailable(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('magento/magento1ee/CVE-2019-8114.yaml', [
            'title' => 'PRODSECBUG-2462: Remote code execution via file upload in admin import feature',
            'link' => 'https://magento.com/security/patches/magento-2.3.3-and-2.2.10-security-update',
            'cve' => 'CVE-2019-8114',
            'branches' => [
                '1' => [
                    'time' => 1570492800,
                    'versions' => ['>=1', '<1.14.4.3'],
                ],
            ],
            'reference' => 'composer://magento/magento1ee',
            'composer-repository' => false,
        ]);

        $this->assertSame('2019-10-08 00:00:00', $advisory->date->format('Y-m-d H:i:s'));
    }

    public function testCreateFromFriendsOfPhpCVEXXXX(): void
    {
        $advisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('symfony/framework-bundle/CVE-2022-xxxx.yaml', [
            'title' => 'CVE-2022-xxxx: CSRF token missing in forms',
            'link' => 'https://symfony.com/cve-2022-xxxx',
            'cve' => 'CVE-2022-xxxx',
            'branches' => [
                '5.3.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=5.3.14', '<=5.3.14'],
                ],
                '5.4.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=5.4.3', '<=5.4.3'],
                ],
                '6.0.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=6.0.3', '<=6.0.3'],
                ],
            ],
            'reference' => 'composer://symfony/framework-bundle',
        ]);

        $this->assertSame('symfony/framework-bundle/CVE-2022-xxxx.yaml', $advisory->id);
        $this->assertNull($advisory->cve);
    }

    public function testWithAddedAffectedVersion(): void
    {
        $advisory = new RemoteSecurityAdvisory('id', 'foobar', 'foo/bar', '>=1', 'https://foobar.com', null, new \DateTimeImmutable(), null, [], 'test', null);
        $advisory = $advisory->withAddedAffectedVersion('<2');

        $this->assertSame('>=1|<2', $advisory->affectedVersions);
    }

    /**
     * @param list<string> $fixedVersions
     */
    #[DataProvider('provideBlockReasons')]
    public function testGetBlockReason(string $affectedVersions, array $fixedVersions, ?AdvisoryBlockReason $expected): void
    {
        $advisory = new RemoteSecurityAdvisory('id', 'foobar', 'foo/bar', $affectedVersions, 'https://foobar.com', null, new \DateTimeImmutable(), null, [], 'test', null, [], $fixedVersions);

        $this->assertSame($expected, $advisory->getBlockReason());
    }

    /**
     * @param list<string> $fixedVersions
     */
    #[DataProvider('provideBlocks')]
    public function testGetBlockNamesWhatIsBroken(string $affectedVersions, array $fixedVersions, AdvisoryBlock $expected): void
    {
        $advisory = new RemoteSecurityAdvisory('id', 'foobar', 'foo/bar', $affectedVersions, 'https://foobar.com', null, new \DateTimeImmutable(), null, [], 'test', null, [], $fixedVersions);

        $this->assertEquals($expected, $advisory->getBlock());
    }

    /**
     * @return iterable<string, array{string, list<string>, AdvisoryBlock}>
     */
    public static function provideBlocks(): iterable
    {
        yield 'unparseable range' => ['>=1.0,<1.5|<1.5.5e', [], new AdvisoryBlock(AdvisoryBlockReason::InvalidAffectedVersions, '<1.5.5e')];
        yield 'empty affected versions' => ['', [], new AdvisoryBlock(AdvisoryBlockReason::InvalidAffectedVersions, '')];
        yield 'range matching nothing' => ['<1.0 || >=2.0,<1.5', [], new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsMatchNothing, '>=2.0,<1.5')];
        yield 'range including a fixed version' => ['>=1.0,<1.5|>=2.0,<=2.3', ['1.5', 'v2.3'], new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion, '>=2.0,<=2.3', 'v2.3')];
        yield 'pre-release fixed version, reported as written' => ['>=1.0,<2.0.0', ['2.0.0-RC2'], new AdvisoryBlock(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion, '>=1.0,<2.0.0', '2.0.0-RC2')];
    }

    /**
     * @return iterable<string, array{string, list<string>, AdvisoryBlockReason|null}>
     */
    public static function provideBlockReasons(): iterable
    {
        yield 'no fixed version' => ['<=1.5', [], null];
        yield 'fixed version excluded' => ['>=1.0,<1.5', ['1.5'], null];
        yield 'inclusive upper bound' => ['<=1.5.0', ['1.5.0'], AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'open ended range' => ['>=1.0', ['1.5.0'], AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'one of several branches' => ['>=1.0,<1.5|>=2.0,<=2.3', ['1.5', '2.3'], AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'fixed in a later branch' => ['>=1.0,<1.5|>=2.0,<2.3', ['1.5', '2.3'], null];
        yield 'v prefix' => ['<=1.5', ['v1.5'], AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'unparseable fixed version is skipped' => ['<=1.5', ['1.5.7c'], null];
        yield 'unparseable affected versions' => ['<1.5.5e', [], AdvisoryBlockReason::InvalidAffectedVersions];
        yield 'empty affected versions' => ['', [], AdvisoryBlockReason::InvalidAffectedVersions];
        yield 'inverted range' => ['>=2.0,<1.0', [], AdvisoryBlockReason::AffectedVersionsMatchNothing];
        yield 'empty range' => ['>1.0,<1.0', ['1.0'], AdvisoryBlockReason::AffectedVersionsMatchNothing];
        yield 'one empty branch among others' => ['>=2.0,<1.0|<3.0', [], AdvisoryBlockReason::AffectedVersionsMatchNothing];
        yield 'pre-releases below their own release' => ['>=3.10.0-beta,<3.10.0|>=3.9.0,<3.9.3', ['3.10.0', '3.9.3'], null];
        yield 'pre-releases below their stable release' => ['>=3.10.0-beta,<3.10.0-stable|>=3.9.0,<3.9.3', [], null];
        yield 'pre-releases below their own dev release' => ['>=3.10.0-beta,<3.10.0-dev', [], AdvisoryBlockReason::AffectedVersionsMatchNothing];
        yield 'pre-release fixed version below a release' => ['>=1.0,<2.0.0', ['2.0.0-RC2'], AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'pre-release fixed version below a pre-release' => ['>=1.0,<2.0.0-RC2', ['2.0.0-RC2'], null];
        yield 'double pipe' => ['<1.0 || >=2.0,<1.5', [], AdvisoryBlockReason::AffectedVersionsMatchNothing];
        yield 'everything' => ['*', [], null];
        yield 'branch' => ['dev-main', [], null];
    }
}
