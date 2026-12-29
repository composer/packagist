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

use App\Entity\Package;
use App\Entity\VersionListItem;
use App\Package\VersionConstraintMatcher;
use Composer\Package\Version\VersionParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VersionConstraintMatcherTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideConstraints')]
    public function testFilter(string $constraint, array $expected): void
    {
        $package = new Package();
        $versions = [
            $this->version($package, '1.0.0'),
            $this->version($package, '1.2.3'),
            $this->version($package, 'v2.0.0'),
            $this->version($package, '2.1.0'),
            $this->version($package, '3.0.0-beta1'),
            $this->version($package, '3.0.0-RC1'),
            $this->version($package, 'dev-main', defaultBranch: true, extra: ['branch-alias' => ['dev-main' => '3.x-dev']]),
            $this->version($package, '2.x-dev'),
            $this->version($package, 'dev-feature'),
            $this->version($package, 'dev-trunk', defaultBranch: true),
        ];

        $matches = new VersionConstraintMatcher()->filter($versions, $constraint);

        self::assertSame($expected, array_map(static fn (VersionListItem $v): string => $v->getVersion(), $matches));
    }

    public static function provideConstraints(): iterable
    {
        yield 'caret' => ['^1.0', ['1.0.0', '1.2.3']];
        yield 'or with v-prefixed tag' => ['^1.2 || ^2.0', ['1.2.3', 'v2.0.0', '2.1.0']];
        yield 'bare version is exact, as in composer.json' => ['1', ['1.0.0']];
        yield 'wildcard' => ['2.*', ['v2.0.0', '2.1.0']];
        yield 'range' => ['>=1.2 <2.1', ['1.2.3', 'v2.0.0']];
        yield 'pre-releases need a flag' => ['^3.0', []];
        yield 'beta flag allows RC and beta' => ['^3.0@beta', ['3.0.0-beta1', '3.0.0-RC1']];
        yield 'RC flag excludes beta' => ['^3.0@RC', ['3.0.0-RC1']];
        yield 'explicit pre-release version lowers the stability' => ['>=3.0.0-beta1', ['3.0.0-beta1', '3.0.0-RC1']];
        yield 'dev flag reaches branches through their alias' => ['^3.0@dev', ['3.0.0-beta1', '3.0.0-RC1', 'dev-main']];
        yield 'numbered branch' => ['2.*@dev', ['v2.0.0', '2.1.0', '2.x-dev']];
        yield 'branch by name' => ['dev-feature', ['dev-feature']];
        yield 'unaliased default branch' => ['9999999-dev', ['dev-trunk']];
        yield 'anything stable' => ['*', ['1.0.0', '1.2.3', 'v2.0.0', '2.1.0']];
    }

    public function testInvalidConstraintThrows(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        new VersionConstraintMatcher()->filter([], 'not a constraint');
    }

    /**
     * @param array<mixed> $extra
     */
    private function version(Package $package, string $version, bool $defaultBranch = false, array $extra = []): VersionListItem
    {
        $normalized = new VersionParser()->normalize($version);

        return new VersionListItem(0, $package, $version, $normalized, VersionParser::parseStability($normalized) === 'dev', $defaultBranch, null, $extra, null, null, null, null, null);
    }
}
