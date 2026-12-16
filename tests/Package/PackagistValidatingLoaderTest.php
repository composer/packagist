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
        yield 'scp-style git source' => [['source' => ['type' => 'git', 'url' => 'git@bitbucket.org:foo/bar.git', 'reference' => 'abc']], false];
        yield 'empty source type' => [['source' => ['type' => '', 'url' => '', 'reference' => '']], false];
        yield 'tar-zstd dist' => [['dist' => ['type' => 'tar-zstd', 'url' => 'https://example.org/foo.tar.zst']], false];
        yield 'path dist' => [['dist' => ['type' => 'path', 'url' => 'vendor/composer']], true];
        yield 'git dist' => [['dist' => ['type' => 'git', 'url' => 'git@github.com:foo/bar.git']], true];
        yield 'file dist url' => [['dist' => ['type' => 'zip', 'url' => 'FILE:///etc/foo.zip']], true];
        yield 'absolute dist url' => [['dist' => ['type' => 'zip', 'url' => '/etc/foo.zip']], true];
        yield 'empty dist url' => [['dist' => ['type' => 'tar', 'url' => '']], true];
        yield 'svn source' => [['source' => ['type' => 'svn', 'url' => 'https://plugins.svn.example.org/foo', 'reference' => 'abc']], true];
        yield 'uppercase fossil source' => [['source' => ['type' => 'Fossil', 'url' => 'https://fossil.example.org/repo', 'reference' => 'abc']], true];
        yield 'relative source url' => [['source' => ['type' => 'git', 'url' => '../foo', 'reference' => 'abc']], true];
        yield 'file source url' => [['source' => ['type' => 'git', 'url' => 'file:///srv/foo.git', 'reference' => 'abc']], true];
    }

    public function testRejectedVersionsAreTracked(): void
    {
        $loader = new PackagistValidatingLoader(new ArrayLoader());
        try {
            $loader->load(['name' => 'foo/bar', 'version' => 'v1.0', 'source' => ['type' => 'hg', 'url' => 'https://example.org/hg', 'reference' => 'abc']]);
        } catch (\UnexpectedValueException) {
        }

        $this->assertTrue($loader->isRejected('1.0.0.0'));
        $this->assertFalse($loader->isRejected('1.1.0.0'));
    }
}
