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

namespace App\Tests\Package;

use App\Package\PackagistValidatingLoader;
use Composer\Package\Loader\ArrayLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PackagistValidatingLoaderTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('provideConfigs')]
    public function testLoad(array $extra, bool $expectRefused): void
    {
        $loader = new PackagistValidatingLoader(new ArrayLoader());

        if ($expectRefused) {
            $this->expectException(\UnexpectedValueException::class);
        }

        $package = $loader->load(['name' => 'foo/bar', 'version' => '1.0.0'] + $extra);
        $this->assertSame('foo/bar', $package->getName());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function provideConfigs(): iterable
    {
        yield 'remote dist and source' => [[
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/foo/bar/zipball/abc', 'reference' => 'abc'],
            'source' => ['type' => 'git', 'url' => 'https://github.com/foo/bar.git', 'reference' => 'abc'],
        ], false];
        yield 'no dist or source' => [[], false];
        yield 'path dist' => [['dist' => ['type' => 'path', 'url' => 'vendor/composer']], true];
        yield 'uppercase path dist' => [['dist' => ['type' => 'PATH', 'url' => 'https://example.org']], true];
        yield 'file dist url' => [['dist' => ['type' => 'zip', 'url' => 'FILE:///etc/foo.zip']], true];
        yield 'absolute dist url' => [['dist' => ['type' => 'zip', 'url' => '/etc/foo.zip']], true];
        yield 'perforce source' => [['source' => ['type' => 'perforce', 'url' => 'ssl:perforce.example.org:1666', 'reference' => 'abc']], true];
        yield 'uppercase fossil source' => [['source' => ['type' => 'Fossil', 'url' => 'https://fossil.example.org/repo', 'reference' => 'abc']], true];
        yield 'relative source url' => [['source' => ['type' => 'git', 'url' => '../foo', 'reference' => 'abc']], true];
    }
}
