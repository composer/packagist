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

namespace App\Tests\Entity;

use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\Tag;
use App\Entity\User;
use App\Entity\Version;
use App\Tests\Fixtures\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PackageTest extends TestCase
{
    use Fixtures;

    #[DataProvider('provideNonHttpsRepositoryUrls')]
    public function testSetRepositoryDoesNotRunAVcsDriverForNonHttpsUrls(string $url): void
    {
        $package = new Package();
        $package->setRepository($url);

        self::assertNull($package->vcsDriver);
        self::assertNull($package->vcsDriverError);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideNonHttpsRepositoryUrls(): iterable
    {
        yield 'file' => ['file://'.\dirname(__DIR__, 2).'/.git'];
        yield 'http' => ['http://packagist.invalid/acme/foo.git'];
        yield 'git protocol' => ['git://packagist.invalid/acme/foo.git'];
        yield 'scp-style ssh' => ['git@packagist.invalid:acme/foo.git'];
        yield 'svn' => ['svn://packagist.invalid/acme/foo'];
    }

    public function testMovingTheRepositoryKeepsItsIds(): void
    {
        $package = self::createPackage('acme/pkg', 'https://github.com/acme/pkg', 'github.com/1');
        $package->setRemoteId('github.com/1', '10');

        $package->moveRepositoryTo('https://github.com/new-owner/pkg');

        self::assertSame('https://github.com/new-owner/pkg', $package->getRepository());
        self::assertSame('github.com/1', $package->getRemoteId());
        self::assertSame('10', $package->remoteOwnerId);
    }

    public function testClearingTheRemoteIdClearsItsOwner(): void
    {
        $package = self::createPackage('acme/pkg', 'https://github.com/acme/pkg', 'github.com/1');
        $package->setRemoteId('github.com/1', Package::REMOTE_OWNER_GONE);

        $package->setRemoteId(null, '10');

        self::assertNull($package->remoteOwnerId);
        self::assertFalse($package->isRemoteRepositoryGone());
    }

    public function testWasUpdatedInTheLast24Hours(): void
    {
        $package = new Package();
        $this->assertFalse($package->wasUpdatedInTheLast24Hours());

        $package->setUpdatedAt(new \DateTimeImmutable('2019-01-01'));
        $this->assertFalse($package->wasUpdatedInTheLast24Hours());

        $package->setUpdatedAt(new \DateTimeImmutable('now'));
        $this->assertTrue($package->wasUpdatedInTheLast24Hours());
    }

    #[DataProvider('providePackageScenarios')]
    public function testInstallCommand(string $type, string $tag, string $expected): void
    {
        $version = new Version();
        $version->addTag(new Tag($tag));

        $package = new Package();
        $package->setName('vendor/name');
        $package->setType($type);

        self::assertSame($expected, $package->getInstallCommand($version));
    }

    public static function providePackageScenarios(): array
    {
        return [
            'project' => ['project', 'dev', 'composer create-project vendor/name'],
            'library non-dev' => ['library', 'database', 'composer require vendor/name'],
            'library dev' => ['library', 'testing', 'composer require --dev vendor/name'],
        ];
    }

    #[DataProvider('provideRepositoryUrls')]
    public function testNormalizeRepositoryUrl(string $input, string $expected): void
    {
        self::assertSame($expected, Package::normalizeRepositoryUrl($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideRepositoryUrls(): array
    {
        return [
            'github scp' => ['git@github.com:acme/foo.git', 'https://github.com/acme/foo'],
            'github .git' => ['https://github.com/acme/foo.git', 'https://github.com/acme/foo'],
            'github trailing slash' => ['https://github.com/acme/foo/', 'https://github.com/acme/foo'],
            'github sub-url' => ['https://github.com/acme/foo/tree/main', 'https://github.com/acme/foo'],
            'gitlab scp' => ['git@gitlab.com:acme/foo.git', 'https://gitlab.com/acme/foo'],
            'protocol case' => ['HTTPS://git.example.org/acme/foo', 'https://git.example.org/acme/foo'],
            'self-hosted scp' => ['git@git.example.org:acme/foo.git', 'git@git.example.org:acme/foo.git'],
        ];
    }

    public function testInstallCommandWithoutVersion(): void
    {
        $package = new Package();
        $package->setName('vendor/name');

        self::assertSame('composer require vendor/name', $package->getInstallCommand());
    }

    public function testFreezeReasonCasesForRole(): void
    {
        self::assertSame(
            [PackageFreezeReason::Spam, PackageFreezeReason::Malware, PackageFreezeReason::Gone, PackageFreezeReason::Temporary],
            PackageFreezeReason::casesForRole(true),
        );
        self::assertSame([], PackageFreezeReason::casesForRole(false));
    }

    public function testSubmittingOnBehalfOfAUserMakesThemTheOnlyMaintainer(): void
    {
        $moderator = new User();
        $assignee = new User();

        $package = new Package();
        $package->addMaintainer($moderator);
        $package->setSubmittedOnBehalfOf($assignee);

        self::assertSame([$assignee], $package->getMaintainers()->toArray());
        self::assertSame($assignee, $package->getSubmittedOnBehalfOf());
    }

    public function testSubmittingOnBehalfOfAUserIsRejectedOnAPersistedPackage(): void
    {
        $package = new Package();
        new \ReflectionProperty($package, 'id')->setValue($package, 42);

        $this->expectException(\LogicException::class);

        $package->setSubmittedOnBehalfOf(new User());
    }

    public function testSortVersionsOrdersNumericallyEqualVersionsTheSameWhateverTheInputOrder(): void
    {
        $released = new \DateTimeImmutable('2020-07-02 09:34:28');
        $padded = self::versionForSort('v0.0.070', '0.0.070.0', $released);
        $unpadded = self::versionForSort('v0.0.70', '0.0.70.0', $released);

        $forward = [$padded, $unpadded];
        $backward = [$unpadded, $padded];
        usort($forward, Package::sortVersions(...));
        usort($backward, Package::sortVersions(...));

        self::assertSame(['v0.0.070', 'v0.0.70'], array_map(static fn (Version $v): string => $v->getVersion(), $forward));
        self::assertSame(['v0.0.070', 'v0.0.70'], array_map(static fn (Version $v): string => $v->getVersion(), $backward));
    }

    public function testSortVersionsPutsTheNewerOfTwoNumericallyEqualVersionsFirst(): void
    {
        $versions = [
            self::versionForSort('v0.0.070', '0.0.070.0', new \DateTimeImmutable('2020-07-01')),
            self::versionForSort('v0.0.70', '0.0.70.0', new \DateTimeImmutable('2020-07-02')),
        ];
        usort($versions, Package::sortVersions(...));

        self::assertSame(['v0.0.70', 'v0.0.070'], array_map(static fn (Version $v): string => $v->getVersion(), $versions));
    }

    private static function versionForSort(string $version, string $normalized, \DateTimeImmutable $releasedAt): Version
    {
        $v = new Version();
        $v->setVersion($version);
        $v->setNormalizedVersion($normalized);
        $v->setReleasedAt($releasedAt);

        return $v;
    }

    public function testInstallableVersionsLeaveOutSoftDeletedOnes(): void
    {
        $package = new Package();
        $released = self::versionForSort('1.0.0', '1.0.0.0', new \DateTimeImmutable('-2 hours'));
        $pulled = self::versionForSort('2.0.0', '2.0.0.0', new \DateTimeImmutable('-1 hour'));
        $pulled->setSoftDeletedAt(new \DateTimeImmutable());
        $package->addVersion($released);
        $package->addVersion($pulled);

        self::assertSame([$released], $package->getInstallableVersions());
        self::assertTrue($released->isInstallable());
        self::assertFalse($pulled->isInstallable());
    }
}
