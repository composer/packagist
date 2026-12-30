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

use App\Audit\VersionDeletionReason;
use App\Entity\AuditRecord;
use App\Entity\Dependent;
use App\Entity\Job;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\PackageReadme;
use App\Entity\RequireLink;
use App\Entity\Version;
use App\Log\AuditLogEventType;
use App\Model\DownloadManager;
use App\Model\PackageManager;
use App\Model\ProviderManager;
use App\Model\VersionIdCache;
use App\Package\PackagistValidatingLoader;
use App\Package\RemoteIdMismatch;
use App\Package\RemoteIdMismatchResolver;
use App\Package\RemoteIdMismatchVerdict;
use App\Package\Updater;
use App\Package\Vcs\ForgejoDriver;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\Service\FallbackGitHubAuthProvider;
use App\Service\Scheduler;
use App\Service\VersionCache;
use App\Tests\IntegrationTestCase;
use Composer\Config;
use Composer\Downloader\TransportException;
use Composer\IO\BufferIO;
use Composer\IO\IOInterface;
use Composer\IO\NullIO;
use Composer\Package\CompletePackage;
use Composer\Package\Link;
use Composer\Package\Loader\ArrayLoader;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\Vcs\GitDriver;
use Composer\Repository\Vcs\GitHubDriver;
use Composer\Repository\Vcs\GitLabDriver;
use Composer\Repository\Vcs\VcsDriverInterface;
use Composer\Repository\VcsRepository;
use Composer\Semver\Constraint\MatchAllConstraint;
use Composer\Util\HttpDownloader;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class UpdaterTest extends IntegrationTestCase
{
    private IOInterface&Stub $ioMock;
    private Config $config;
    private HttpDownloader&Stub $httpDownloader;
    private Package $package;
    private Updater $updater;
    private RepositoryInterface&Stub $repositoryMock;
    private VcsDriverInterface&MockObject $driverMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = new Config();
        $this->httpDownloader = $this->createStub(HttpDownloader::class);
        $this->httpDownloader->method('get')->willThrowException(new TransportException('No network access in tests', 499));

        $this->package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $this->store($this->package);

        $this->ioMock = $this->createStub(NullIO::class);
        $this->repositoryMock = $this->createStub(VcsRepository::class);

        $registry = static::getContainer()->get(ManagerRegistry::class);

        $providerManagerMock = $this->createStub(ProviderManager::class);

        $package = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $this->repositoryMock->method('getPackages')->willReturn([
            $package,
        ]);

        $versionIdCache = $this->createStub(VersionIdCache::class);

        $mailerMock = $this->createStub(MailerInterface::class);
        $routerMock = $this->createStub(UrlGeneratorInterface::class);
        $eventDispatcherMock = $this->createStub(EventDispatcher::class);
        $packageManagerMock = $this->createStub(PackageManager::class);

        $this->updater = new Updater($registry, $providerManagerMock, $versionIdCache, $mailerMock, 'foo@example.org', $routerMock, $eventDispatcherMock, $packageManagerMock, new NullLogger(), $this->createStub(Scheduler::class), $this->createStub(GitHubRepositorySecurityAdvisoriesSource::class), $this->createStub(RemoteIdMismatchResolver::class));
    }

    private function bindReadmeDriver(): void
    {
        $this->driverMock = $this->createMock(GitDriver::class);
        $this->repositoryMock->method('getDriver')->willReturn($this->driverMock);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($this->updater);
    }

    public function testEstablishedDriverClearsUnreachableSince(): void
    {
        $this->repositoryMock->method('getDriver')->willReturn($this->createStub(GitDriver::class));
        $this->package->unreachableSince = new \DateTimeImmutable('-20 days');
        // frozen so update() returns right after the driver check
        $this->package->freeze(PackageFreezeReason::Gone);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertNull($this->package->unreachableSince);
    }

    public function testMissingDriverKeepsUnreachableSince(): void
    {
        $this->repositoryMock->method('getDriver')->willReturn(null);
        $since = new \DateTimeImmutable('-20 days');
        $this->package->unreachableSince = $since;

        try {
            $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
            self::fail('Expected the update to fail without a driver');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('Driver could not be established', $e->getMessage());
        }

        self::assertSame($since, $this->package->unreachableSince);
    }

    public function testUpdatesTheReadme(): void
    {
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'README.md']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('README.md', 'master')
                         ->willReturn('This is the readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        $this->assertStringContainsString('This is the readme', $readme->contents);
    }

    public function testForgejoReadmeIsFoundWhateverItsCase(): void
    {
        $driver = $this->createMock(ForgejoDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->expects($this->once())->method('findReadmeFile')->with('main')->willReturn('readme.MD');
        $driver->expects($this->once())->method('getFileContent')->with('readme.MD', 'main')->willReturn('This is the readme');
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertStringContainsString('This is the readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);
    }

    public function testForgejoReadmeDeclaredInComposerJsonIsKept(): void
    {
        $driver = $this->createMock(ForgejoDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn(['readme' => 'docs/README.md']);
        $driver->expects($this->never())->method('findReadmeFile');
        $driver->expects($this->once())->method('getFileContent')->with('docs/README.md', 'main')->willReturn('Docs readme');
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertStringContainsString('Docs readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);
    }

    public function testOnlyRereadsTheReadmeWhenTheDefaultBranchMoves(): void
    {
        $branches = ['master' => 'aaaa', 'dev' => 'bbbb'];
        $this->bindDefaultBranchRepository('test/pkg', 'master', $branches);
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')->willReturn([]);
        $this->driverMock->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://example.com/test/pkg', 'reference' => '']);
        $this->driverMock->expects($this->exactly(2))->method('getFileContent')->with('README.md', 'master')
                         ->willReturnOnConsecutiveCalls('First readme', 'Second readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $branches['dev'] = 'cccc';
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
        self::assertStringContainsString('First readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);

        $branches['master'] = 'dddd';
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
        self::assertStringContainsString('Second readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);
    }

    public function testForcedUpdatesRereadTheReadme(): void
    {
        $branches = ['master' => 'aaaa'];
        $this->bindDefaultBranchRepository('test/pkg', 'master', $branches);
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')->willReturn([]);
        $this->driverMock->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://example.com/test/pkg', 'reference' => '']);
        $this->driverMock->expects($this->exactly(2))->method('getFileContent')
                         ->willReturnOnConsecutiveCalls('First readme', 'Fresh readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, Updater::FORCE_DUMP);

        self::assertStringContainsString('Fresh readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);
    }

    public function testUnchangedGitHubReadmeStillUpdatesRepoData(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh');
        $this->store($package);
        $version = $this->seedVersion($package, 'dev-main', 'aaaa');
        $version->setIsDefaultBranch(true);
        $this->getEM()->persist(new PackageReadme($package, 'Old readme'));
        $this->getEM()->flush();

        $branches = ['main' => 'aaaa'];
        $this->bindDefaultBranchRepository('test/gh', 'main', $branches);
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://example.com/test/pkg', 'reference' => '']);
        $driver->method('getRepoData')->willReturn(['stargazers_count' => 42]);
        $this->repositoryMock->method('getDriver')->willReturn($driver);
        $httpDownloader = $this->createMock(HttpDownloader::class);
        $httpDownloader->expects($this->never())->method('get');

        $this->updater->update($this->ioMock, $this->config, $httpDownloader, $package, $this->repositoryMock);

        self::assertSame(42, $package->getGitHubStars());
        self::assertSame('Old readme', $this->getEM()->find(PackageReadme::class, $package->getId())->contents);
    }

    public function testGitHubUpdateStoresTheRepositoryId(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => 99], 'stargazers_count' => 42]);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('github.com/1234', $package->getRemoteId());
        self::assertSame('99', $package->remoteOwnerId);
        self::assertFalse($package->isFrozen());
        self::assertSame(42, $package->getGitHubStars());
        self::assertSame([], $this->getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::RemoteIdChanged]));
    }

    public function testGitHubUpdateTracksTheOwnerOfTheKnownRepository(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $this->store($package);
        self::assertNull($package->remoteOwnerId);

        // backfilled for packages stored before owners were tracked, then following transfers
        foreach ([99, 100] as $ownerId) {
            $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => $ownerId], 'stargazers_count' => 42]);
            $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

            self::assertSame('github.com/1234', $package->getRemoteId());
            self::assertSame((string) $ownerId, $package->remoteOwnerId);
        }

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'stargazers_count' => 42]);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('100', $package->remoteOwnerId, 'An owner missing from the API response keeps the known one');
        self::assertFalse($package->isFrozen());
    }

    public function testGitHubUpdateWithoutRepositoryIdLogsTheSkippedAdvisoryCheck(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['stargazers_count' => 42]);
        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->never())->method('scheduleRepositorySecurityAdvisories');
        $this->rebuildUpdater($this->createStub(PackageManager::class), scheduler: $scheduler);

        $io = new BufferIO();
        $this->updater->update($io, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertNull($package->getRemoteId());
        self::assertStringContainsString('Skipped the check for repository security advisories, the GitHub repository id is not known yet', $io->getOutput());
    }

    #[TestWith([100, 'https://github.com/new-owner/renamed'])]
    #[TestWith([99, 'https://github.com/test/renamed'])]
    public function testGitHubUpdateFollowsARenamedOrTransferredRepository(int $ownerId, string $newUrl): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $package->setRemoteId('github.com/1234', '99');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => $ownerId], 'html_url' => $newUrl, 'stargazers_count' => 42]);
        $io = new BufferIO();
        $this->updater->update($io, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame($newUrl, $package->getRepository());
        self::assertSame(['github.com/1234', (string) $ownerId], [$package->getRemoteId(), $package->remoteOwnerId]);
        self::assertFalse($package->isFrozen());
        self::assertStringContainsString('Repository moved to '.$newUrl.', updating the package URL', $io->getOutput());
        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::CanonicalUrlChanged, 'packageId' => $package->getId()]);
        self::assertNotNull($audit);
        self::assertSame(['https://github.com/test/gh', $newUrl], [$audit->attributes['repository_from'], $audit->attributes['repository_to']]);
        self::assertSame(['99', (string) $ownerId], [$audit->attributes['remote_owner_id_from'], $audit->attributes['remote_owner_id_to']], 'A transfer changes the owner in the same flush as the URL');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testGitHubUpdateOfAMovedRepositoryKeepsTheMetadataOfUnchangedBranches(bool $moved): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $package->setRemoteId('github.com/1234', '99');
        $this->store($package);
        $feature = $this->seedVersion($package, 'dev-feature', 'featureref');
        $feature->setDescription('Full description');
        $feature->setReleasedAt(new \DateTimeImmutable('2020-01-01 00:00:00'));
        $this->store($feature);

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => 99], 'html_url' => $moved ? 'https://github.com/test/renamed' : 'https://github.com/test/gh', 'stargazers_count' => 42]);
        $versionCache = new VersionCache($package, $this->getEM()->getRepository(Version::class)->getVersionMetadataForUpdate($package), []);
        // like VcsRepository, load the cache's stub when it has the branch, and the composer.json otherwise
        $repository = $this->createStub(VcsRepository::class);
        $repository->method('getDriver')->willReturn($this->repositoryMock->getDriver());
        $repository->method('getPackages')->willReturnCallback(static function () use ($versionCache): array {
            $cached = $versionCache->getVersionPackage('dev-feature', 'featureref');
            if ($cached) {
                return [new ArrayLoader()->load($cached)];
            }

            $full = new CompletePackage('test/gh', 'dev-feature', 'dev-feature');
            $full->setSourceType('git');
            $full->setSourceUrl('https://github.com/test/renamed');
            $full->setSourceReference('featureref');
            $full->setDescription('Full description');
            $full->setReleaseDate(new \DateTimeImmutable('2020-01-01 00:00:00'));

            return [$full];
        });

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repository, versionCache: $versionCache);

        $this->getEM()->clear();
        $feature = $this->getEM()->getRepository(Version::class)->findOneBy(['package' => $package->getId(), 'version' => 'dev-feature']);
        self::assertNotNull($feature);
        self::assertSame('Full description', $feature->getDescription());
        self::assertEquals(new \DateTimeImmutable('2020-01-01 00:00:00'), $feature->getReleasedAt());
        self::assertSame($moved ? 'https://github.com/test/renamed' : 'https://example.com/test/pkg', $feature->getSource()['url'] ?? null);
    }

    #[TestWith(['https://github.com/test/GH'])]
    #[TestWith(['https://gitlab.com/test/elsewhere'])]
    #[TestWith(['https://github.com/test/gh/tree/main'])]
    public function testGitHubUpdateKeepsTheUrlUnlessTheRepositoryMovedOnGitHub(string $htmlUrl): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => 99], 'html_url' => $htmlUrl, 'stargazers_count' => 42]);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('https://github.com/test/gh', $package->getRepository());
    }

    public function testGitHubUpdateDoesNotFollowTheUrlToAnotherRepository(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 5678, 'owner' => ['id' => 99], 'html_url' => 'https://github.com/test/other', 'stargazers_count' => 42]);
        $resolver = $this->createStub(RemoteIdMismatchResolver::class);
        $resolver->method('resolve')->willReturn(new RemoteIdMismatch(RemoteIdMismatchVerdict::OtherOwner, 'test/moved'));
        $this->rebuildUpdater($this->createStub(PackageManager::class), remoteIdMismatchResolver: $resolver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('https://github.com/test/gh', $package->getRepository());
        self::assertTrue($package->isFrozen());
    }

    public function testGitHubUpdateFreezesWhenTheMismatchCannotBeTrusted(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 5678, 'owner' => ['id' => 99], 'stargazers_count' => 42]);
        $resolver = $this->createMock(RemoteIdMismatchResolver::class);
        $resolver->expects($this->once())->method('resolve')->with($package, 'github.com/5678', '99')->willReturn(new RemoteIdMismatch(RemoteIdMismatchVerdict::OtherOwner, 'test/moved'));
        $this->rebuildUpdater($this->createStub(PackageManager::class), remoteIdMismatchResolver: $resolver);

        $io = new BufferIO();
        $this->updater->update($io, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('github.com/1234', $package->getRemoteId());
        self::assertSame(PackageFreezeReason::RemoteIdMismatch, $package->getFreezeReason());
        self::assertNull($package->getGitHubStars());
        self::assertStringContainsString('Repository github.com/1234 now lives at test/moved', $io->getOutput());

        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen, 'packageId' => $package->getId()]);
        self::assertNotNull($audit);
        self::assertSame('Repository github.com/1234 now lives at test/moved, the package URL points to github.com/5678 from another owner', $audit->attributes['internalReason']);
        self::assertSame([], $this->getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::RemoteIdChanged]));
    }

    public function testGitHubUpdateAdoptsATrustedNewRepositoryId(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $package->setRemoteId('github.com/1234', '98');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 5678, 'owner' => ['id' => 99], 'stargazers_count' => 42]);
        $resolver = $this->createStub(RemoteIdMismatchResolver::class);
        $resolver->method('resolve')->willReturn(new RemoteIdMismatch(RemoteIdMismatchVerdict::GracePeriod, notifyAdmins: true));
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->never())->method('send');
        $this->rebuildUpdater($this->createStub(PackageManager::class), remoteIdMismatchResolver: $resolver, mailer: $mailer);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('github.com/5678', $package->getRemoteId());
        self::assertSame('99', $package->remoteOwnerId);
        self::assertFalse($package->isFrozen());
        self::assertSame(42, $package->getGitHubStars());

        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::RemoteIdChanged, 'packageId' => $package->getId()]);
        self::assertNotNull($audit);
        self::assertSame('github.com/1234', $audit->attributes['remote_id_from']);
        self::assertSame('github.com/5678', $audit->attributes['remote_id_to']);
        self::assertSame('grace_period', $audit->attributes['reason']);
        self::assertSame(['98', '99'], [$audit->attributes['remote_owner_id_from'], $audit->attributes['remote_owner_id_to']]);
        self::assertSame('automation', $audit->attributes['actor']);
    }

    public function testGitHubUpdateRecoversTheOwnerOfARepositoryMarkedGoneThatCameBack(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $package->setRemoteId('github.com/1234', Package::REMOTE_OWNER_GONE);
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 1234, 'owner' => ['id' => 99], 'stargazers_count' => 42]);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('github.com/1234', $package->getRemoteId());
        self::assertSame('99', $package->remoteOwnerId);
        self::assertFalse($package->isFrozen());
    }

    public function testGitHubUpdateFreezesARepositoryMarkedGoneBeforeItsIdWasKnown(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh');
        $this->store($package);
        $this->getEM()->getConnection()->executeStatement('UPDATE package SET remoteOwnerId = :gone WHERE id = :id', ['gone' => Package::REMOTE_OWNER_GONE, 'id' => $package->getId()]);
        $this->getEM()->refresh($package);

        $this->bindGitHubDriver('test/gh', ['id' => 5678, 'owner' => ['id' => 99], 'stargazers_count' => 42]);
        $resolver = new RemoteIdMismatchResolver(new MockHttpClient(), $this->createStub(FallbackGitHubAuthProvider::class), $this->createStub(DownloadManager::class), new MockClock(), new NullLogger());
        $this->rebuildUpdater($this->createStub(PackageManager::class), remoteIdMismatchResolver: $resolver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertNull($package->getRemoteId());
        self::assertSame(PackageFreezeReason::RemoteIdMismatch, $package->getFreezeReason());
        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen, 'packageId' => $package->getId()]);
        self::assertNotNull($audit);
        self::assertSame('The repository was deleted, the package URL now points to github.com/5678', $audit->attributes['internalReason']);
    }

    public function testGitHubUpdateIsSkippedWithoutFreezingWhenTheMismatchCannotBeChecked(): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1234');
        $this->store($package);

        $this->bindGitHubDriver('test/gh', ['id' => 5678, 'stargazers_count' => 42]);
        $resolver = $this->createStub(RemoteIdMismatchResolver::class);
        $resolver->method('resolve')->willReturn(new RemoteIdMismatch(RemoteIdMismatchVerdict::Unknown));
        $this->rebuildUpdater($this->createStub(PackageManager::class), remoteIdMismatchResolver: $resolver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame('github.com/1234', $package->getRemoteId());
        self::assertFalse($package->isFrozen());
        self::assertNull($package->getGitHubStars());
        self::assertSame([], $this->getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::RemoteIdChanged]));
    }

    /**
     * @param array<string, mixed> $repoData
     */
    private function bindGitHubDriver(string $name, array $repoData): void
    {
        $branches = ['main' => 'aaaa'];
        $this->bindDefaultBranchRepository($name, 'main', $branches);
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://github.com/'.$name, 'reference' => '']);
        $driver->method('getRepoData')->willReturn($repoData);
        $this->repositoryMock->method('getDriver')->willReturn($driver);
    }

    /**
     * @param list<array<string, mixed>>|null $advisories null for a failed request
     */
    #[TestWith([null, [['ghsa_id' => 'GHSA-new', 'state' => 'published', 'updated_at' => '2026-12-01T00:00:00Z']], true, null, 'Repository security advisories changed, scheduled a fetch'])]
    #[TestWith(['v6:GHSA-old@2026-11-01T00:00:00Z', [['ghsa_id' => 'GHSA-old', 'state' => 'withdrawn', 'updated_at' => '2026-12-01T00:00:00Z']], true, 'v6:GHSA-old@2026-11-01T00:00:00Z', 'Repository security advisories changed, scheduled a fetch'])]
    #[TestWith(['v6:GHSA-old@2026-11-01T00:00:00Z', [['ghsa_id' => 'GHSA-draft', 'state' => 'draft', 'updated_at' => '2026-12-01T00:00:00Z'], ['ghsa_id' => 'GHSA-old', 'state' => 'published', 'updated_at' => '2026-11-01T00:00:00Z']], false, 'v6:GHSA-old@2026-11-01T00:00:00Z', 'Repository security advisories unchanged since the last fetch'])]
    // a key stored by an older parser version fetches again, so stored advisories get the current parsing
    #[TestWith(['v3:GHSA-old@2026-11-01T00:00:00Z', [['ghsa_id' => 'GHSA-old', 'state' => 'published', 'updated_at' => '2026-11-01T00:00:00Z']], true, 'v3:GHSA-old@2026-11-01T00:00:00Z', 'Repository security advisories changed, scheduled a fetch'])]
    #[TestWith([null, [], false, '', 'Repository has no published security advisories'])]
    #[TestWith(['v6:GHSA-old@2026-11-01T00:00:00Z', [], true, 'v6:GHSA-old@2026-11-01T00:00:00Z', 'Repository security advisories changed, scheduled a fetch'])]
    #[TestWith(['v6:GHSA-old@2026-11-01T00:00:00Z', null, false, 'v6:GHSA-old@2026-11-01T00:00:00Z', 'Could not check the repository security advisories for changes'])]
    public function testUpdatesCheckWhetherTheRepositoryAdvisoriesChanged(?string $storedKey, ?array $advisories, bool $expectFetch, ?string $expectedKey, string $expectedLog): void
    {
        $package = self::createPackage('test/gh', 'https://github.com/test/gh', 'github.com/1');
        $package->setRepositoryAdvisoriesChangeKey($storedKey);
        $this->store($package);

        $branches = ['main' => 'aaaa'];
        $this->bindDefaultBranchRepository('test/gh', 'main', $branches);
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://example.com/test/pkg', 'reference' => '']);
        $driver->method('getRepoData')->willReturn([]);
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $client = new MockHttpClient(static function (string $method, string $url) use ($advisories): MockResponse {
            if ($url !== GitHubRepositorySecurityAdvisoriesSource::getListUrl(1, changeCheck: true) || null === $advisories) {
                return new MockResponse('', ['http_code' => 404]);
            }

            return new MockResponse(json_encode($advisories, \JSON_THROW_ON_ERROR), ['response_headers' => ['Content-Type' => 'application/json']]);
        });
        $repositoryAdvisoriesSource = new GitHubRepositorySecurityAdvisoriesSource($client, new NullLogger(), $this->createStub(ProviderManager::class), $this->createStub(FallbackGitHubAuthProvider::class));

        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($expectFetch ? $this->once() : $this->never())->method('scheduleRepositorySecurityAdvisories')->with($package);
        $this->rebuildUpdater($this->createStub(PackageManager::class), scheduler: $scheduler, repositoryAdvisoriesSource: $repositoryAdvisoriesSource);

        // the maintainer's token only fetches the readme, the check goes through the fallback token
        $httpDownloader = $this->createStub(HttpDownloader::class);
        $httpDownloader->method('get')->willThrowException(new TransportException('Not found', 404));

        $io = new BufferIO();
        $this->updater->update($io, $this->config, $httpDownloader, $package, $this->repositoryMock);
        self::assertStringContainsString($expectedLog, $io->getOutput());

        // the worker stores the key once the fetch succeeded
        $this->getEM()->clear();
        self::assertSame($expectedKey, $this->getEM()->find(Package::class, $package->getId())->getRepositoryAdvisoriesChangeKey());
    }

    public function testSplitChecksItsOwnRepositoryAndTheDefaultBranchMonorepoIndependently(): void
    {
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1');
        $this->store($package);
        $main = $this->buildCompletePackage('acme/forms', 'dev-main', 'dev-main', 'aaaa');
        $main->setIsDefaultBranch(true);
        $main->setSupport(['source' => 'https://github.com/Acme/Framework.git/']);
        $other = $this->buildCompletePackage('acme/forms', 'dev-other', 'dev-other', 'bbbb');
        $other->setSupport(['source' => 'https://github.com/acme/unrelated']);
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getRepoData')->willReturn(['id' => 1]);
        $driver->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://example.com/acme/forms', 'reference' => 'aaaa']);
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getDriver')->willReturn($driver);
        $this->repositoryMock->method('getPackages')->willReturn([$main, $other]);

        $listing = [['ghsa_id' => 'GHSA-new', 'state' => 'published', 'updated_at' => '2026-12-01T00:00:00Z']];
        $client = new MockHttpClient(static fn (string $method, string $url) => new MockResponse(json_encode(match ($url) {
            'https://api.github.com/repos/acme/framework' => ['id' => 42],
            GitHubRepositorySecurityAdvisoriesSource::getListUrl(1, true) => [],
            GitHubRepositorySecurityAdvisoriesSource::getListUrl(42, true) => $listing,
        }, \JSON_THROW_ON_ERROR)));
        $source = new GitHubRepositorySecurityAdvisoriesSource($client, new NullLogger(), $this->createStub(ProviderManager::class), $this->createStub(FallbackGitHubAuthProvider::class));
        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->once())->method('scheduleRepositorySecurityAdvisories')->with($package, 42)->willReturnCallback(static function (Package $package, int $repositoryId) {
            // A queued job can start as soon as the scheduler decides to reuse it.
            self::assertSame([[], ['acme/forms']], self::getEM()->getRepository(Package::class)->getAdvisoryVendorsAndSplits($repositoryId));

            return new Job('pending', 'security:repository-advisory', ['id' => $package->getId(), 'repositoryId' => $repositoryId]);
        });
        $this->rebuildUpdater($this->createStub(PackageManager::class), scheduler: $scheduler, repositoryAdvisoriesSource: $source);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);
        self::assertSame(42, $package->advisoryMonorepoId);
        self::assertSame('', $package->getRepositoryAdvisoriesChangeKey());
        self::assertNull($package->monorepoAdvisoriesChangeKey);

        $package->monorepoAdvisoriesChangeKey = GitHubRepositorySecurityAdvisoriesSource::getChangeKey($listing);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);
        self::assertSame(5, $client->getRequestsCount(), 'An unchanged name stays pinned to its GitHub id');

        $main->setSourceReference('cccc');
        $main->setSupport([]);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);
        self::assertNull($package->advisoryMonorepoId);
        self::assertNull($package->monorepoAdvisoriesChangeKey);
        self::assertSame(6, $client->getRequestsCount());
    }

    public function testGitLabStatsTheHostStopsReportingAreCleared(): void
    {
        $package = self::createPackage('test/gl', 'https://gitlab.com/test/gl');
        $package->setGitHubStars(5);
        $package->setGitHubForks(3);
        $package->setGitHubOpenIssues(7);
        $this->store($package);
        $version = $this->seedVersion($package, 'dev-main', 'aaaa');
        $version->setIsDefaultBranch(true);
        $this->getEM()->flush();

        $branches = ['main' => 'aaaa'];
        $this->bindDefaultBranchRepository('test/gl', 'main', $branches);
        $driver = $this->createStub(GitLabDriver::class);
        $driver->method('getRootIdentifier')->willReturn('main');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->method('getSource')->willReturn(['type' => 'git', 'url' => 'https://gitlab.com/test/gl', 'reference' => '']);
        // issues disabled on the project: GitLab omits open_issues_count
        $driver->method('getRepoData')->willReturn(['star_count' => 6, 'forks_count' => 3]);
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        self::assertSame(6, $package->getGitHubStars());
        self::assertSame(3, $package->getGitHubForks());
        self::assertNull($package->getGitHubOpenIssues());
    }

    public function testRereadsTheReadmeWhenTheRepositoryUrlChanged(): void
    {
        $branches = ['master' => 'aaaa'];
        $url = 'https://example.com/test/pkg';
        $this->bindDefaultBranchRepository('test/pkg', 'master', $branches);
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')->willReturn([]);
        $this->driverMock->method('getSource')->willReturnCallback(static function () use (&$url) {
            return ['type' => 'git', 'url' => $url, 'reference' => ''];
        });
        $this->driverMock->expects($this->exactly(2))->method('getFileContent')
                         ->willReturnOnConsecutiveCalls('First readme', 'Moved readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
        $url = 'https://example.org/moved/pkg';
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertStringContainsString('Moved readme', $this->getEM()->find(PackageReadme::class, $this->package->getId())->contents);
    }

    /**
     * Makes the repository return the default branch at the commit $branches has for it when update() runs
     *
     * @param array<string, string> $branches
     */
    private function bindDefaultBranchRepository(string $name, string $branch, array &$branches): void
    {
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturnCallback(function () use ($name, $branch, &$branches): array {
            $package = $this->buildCompletePackage($name, 'dev-'.$branch, 'dev-'.$branch, $branches[$branch]);
            $package->setIsDefaultBranch(true);

            return [$package];
        });
    }

    public function testFiltersDangerousUrlSchemesFromMetadata(): void
    {
        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://example.com/test/pkg');
        $upstream->setSourceReference('abcdef1234567890');
        $upstream->setHomepage('javascript:alert(document.domain)');
        $upstream->setSupport([
            'issues' => 'javascript:alert(1)',
            'source' => 'https://github.com/test/pkg',
            'email' => 'security@example.com',
            'chat' => 'irc://irc.libera.chat/composer',
            'irc' => 'javascript:alert(4)',
        ]);
        $upstream->setFunding([
            ['type' => 'custom', 'url' => 'javascript:alert(2)'],
            ['type' => 'github', 'url' => 'https://github.com/sponsors/test'],
        ]);
        $upstream->setAuthors([
            ['name' => 'Bob', 'homepage' => 'javascript:alert(3)'],
        ]);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $version = $this->getEM()->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($version);
        self::assertNull($version->getHomepage());

        $support = $version->getSupport();
        self::assertArrayNotHasKey('issues', $support);
        self::assertSame('https://github.com/test/pkg', $support['source']);
        self::assertSame('security@example.com', $support['email']);
        self::assertSame('irc://irc.libera.chat/composer', $support['chat']);
        self::assertArrayNotHasKey('irc', $support);

        $funding = $version->getFunding();
        self::assertArrayNotHasKey('url', $funding[0]);
        self::assertSame('https://github.com/sponsors/test', $funding[1]['url']);

        $authors = $version->getAuthors();
        self::assertArrayNotHasKey('homepage', $authors[0]);
        self::assertSame('Bob', $authors[0]['name']);
    }

    public function testKeywordsEqualUnderTheCollationShareOneTag(): void
    {
        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://example.com/test/pkg');
        $upstream->setSourceReference('abcdef1234567890');
        // distinct after mb_strtolower(), but the same tag name as far as the collation is concerned
        $upstream->setKeywords(['aşet', 'aset', 'asset']);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        // previously threw a UniqueConstraintViolationException on tag_name_idx at flush
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $version = $this->getEM()->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($version);
        $tagNames = array_map(static fn ($t) => $t->getName(), $version->getTags()->toArray());
        sort($tagNames);
        self::assertSame(['asset', 'aşet'], $tagNames);
    }

    public function testHandlesMalformedListShapedSupportAndFunding(): void
    {
        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://example.com/test/pkg');
        $upstream->setSourceReference('abcdef1234567890');
        // schema-invalid: support as a list of objects instead of a string map
        $upstream->setSupport([['email' => 'support@teufels.com']]);
        // schema-invalid: array-valued funding url
        $upstream->setFunding([['type' => 'custom', 'url' => ['https://a', 'https://b']]]);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        // previously threw: sanitize(): Argument #1 ($str) must be of type ?string, array given
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $version = $this->getEM()->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($version);
        self::assertSame([], $version->getSupport());
        self::assertSame([['type' => 'custom']], $version->getFunding());
    }

    public function testStripsControlCharactersFromMetadata(): void
    {
        $esc = "\x1B[31m"; // ANSI CSI color sequence
        $ctrl = "\x07\x01"; // BEL + SOH control chars

        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        // default branch so the package-level description/type/replacement paths are exercised too
        $upstream->setIsDefaultBranch(true);
        $upstream->setDescription('Clean desc'.$esc.$ctrl);
        $upstream->setType('library'.$esc);
        $upstream->setKeywords(['key'.$esc.'word', 'two'.$ctrl]);
        $upstream->setLicense(['MIT'.$esc]);
        $upstream->setHomepage('https://example.com/home'.$esc);
        $upstream->setAuthors([
            ['name' => 'Bob'.$esc, 'email' => 'bob'.$ctrl.'@example.com', 'role' => 'Dev'.$esc],
        ]);
        $upstream->setSupport([
            'issues' => 'https://example.com/issues'.$esc,
            'email' => 'sec'.$ctrl.'@example.com',
        ]);
        $upstream->setFunding([
            ['type' => 'custom'.$esc, 'url' => 'https://example.com/fund'.$esc],
        ]);
        $upstream->setTargetDir('sub/dir'.$esc);
        $upstream->setBinaries(['bin/foo'.$esc]);
        $upstream->setIncludePaths(['lib/'.$ctrl]);
        // nested config: only string leaf values are sanitized, keys/non-strings are left intact
        $upstream->setExtra(['branch-alias' => ['dev-main' => '1.x-dev'.$esc], 'nested' => 'val'.$ctrl, 'num' => 5]);
        $upstream->setAutoload(['psr-4' => ['App\\' => 'src/'.$esc]]);
        $upstream->setPhpExt(['priority' => 80, 'configure-options' => [['name' => 'with-foo'.$esc, 'description' => 'Enable'.$ctrl]]]);
        $upstream->setSuggests(['some/pkg'.$ctrl => 'because'.$esc]);
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://example.com/test/pkg'.$esc);
        $upstream->setSourceReference('aabbccddeeff00112233445566778899aabbccdd');
        $upstream->setDistType('zip'.$ctrl);
        $upstream->setDistUrl('https://example.com/dist.zip'.$esc);
        $upstream->setDistReference('00112233445566778899aabbccddeeff00112233');
        $require = new Link('test/pkg', 'some/dep'.$ctrl, new MatchAllConstraint(), Link::TYPE_REQUIRE, '^1.0'.$esc);
        $upstream->setRequires(['some/dep' => $require]);
        $upstream->setAbandoned('replacement/pkg'.$esc);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $version = $this->getEM()->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($version);

        self::assertSame('Clean desc', $version->getDescription());
        self::assertSame('library', $version->getType());
        self::assertSame(['MIT'], $version->getLicense());
        self::assertSame('https://example.com/home', $version->getHomepage());

        $tagNames = array_map(static fn ($t) => $t->getName(), $version->getTags()->toArray());
        sort($tagNames);
        self::assertSame(['keyword', 'two'], $tagNames);

        $authors = $version->getAuthors();
        self::assertSame('Bob', $authors[0]['name']);
        self::assertSame('bob@example.com', $authors[0]['email']);
        self::assertSame('Dev', $authors[0]['role']);

        $support = $version->getSupport();
        self::assertSame('https://example.com/issues', $support['issues']);
        self::assertSame('sec@example.com', $support['email']);

        $funding = $version->getFunding();
        self::assertSame('custom', $funding[0]['type']);
        self::assertSame('https://example.com/fund', $funding[0]['url']);

        self::assertSame('sub/dir', $version->getTargetDir());
        self::assertSame(['bin/foo'], $version->getBinaries());
        self::assertSame(['lib/'], $version->getIncludePaths());

        // assertEquals (not assertSame): extra key order is not preserved through storage and is not meaningful
        self::assertEquals(['branch-alias' => ['dev-main' => '1.x-dev'], 'nested' => 'val', 'num' => 5], $version->getExtra());
        self::assertSame(['psr-4' => ['App\\' => 'src/']], $version->getAutoload());
        self::assertSame(['priority' => 80, 'configure-options' => [['name' => 'with-foo', 'description' => 'Enable']]], $version->getPhpExt());

        $source = $version->getSource();
        self::assertSame('https://example.com/test/pkg', $source['url']);
        self::assertSame('git', $source['type']);
        // reference is intentionally left untouched (out of sanitization scope)
        self::assertSame('aabbccddeeff00112233445566778899aabbccdd', $source['reference']);

        $dist = $version->getDist();
        self::assertSame('https://example.com/dist.zip', $dist['url']);
        self::assertSame('zip', $dist['type']);
        self::assertSame('00112233445566778899aabbccddeeff00112233', $dist['reference']);

        $requires = $version->getRequire();
        self::assertCount(1, $requires);
        $reqLink = $requires->first();
        self::assertSame('some/dep', $reqLink->getPackageName());
        self::assertSame('^1.0', $reqLink->getPackageVersion());

        $suggests = $version->getSuggest();
        self::assertCount(1, $suggests);
        $sugLink = $suggests->first();
        self::assertSame('some/pkg', $sugLink->getPackageName());
        self::assertSame('because', $sugLink->getPackageVersion());

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isAbandoned());
        self::assertSame('replacement/pkg', $this->package->getReplacementPackage());
    }

    public function testConvertsMarkdownForReadme(): void
    {
        $readme = <<<EOR
            # some package name

            Why you should use this package:
             - it is easy to use
             - no overhead
             - minimal requirements

            EOR;
        $readmeHtml = <<<EOR

            <p>Why you should use this package:</p>
            <ul>
            <li>it is easy to use</li>
            <li>no overhead</li>
            <li>minimal requirements</li>
            </ul>

            EOR;

        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'README.md']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('README.md', 'master')
                         ->willReturn($readme);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        self::assertSame($readmeHtml, $readme->contents);
    }

    public function testDropsClassAttributesFromMarkdownReadme(): void
    {
        $readme = <<<'EOR'
            Intro

            <a class="foo" href="https://example.org/">link</a>

            <p class="foo bar">Some <span class="pl-k fixed-top">text</span></p>

            <ul class="contains-task-list"><li class="task-list-item">done</li></ul>

            EOR;
        $readmeHtml = <<<'EOR'
            <p>Intro</p>
            <p><a href="https://example.org/" rel="nofollow noindex noopener external ugc">link</a></p>
            <p>Some <span class="pl-k">text</span></p>
            <ul class="contains-task-list"><li class="task-list-item">done</li></ul>

            EOR;

        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'README.md']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('README.md', 'master')
                         ->willReturn($readme);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        self::assertSame($readmeHtml, $readme->contents);
    }

    /**
     * When <h1> or <h2> titles are not the first element of the README contents,
     * they should not be removed.
     */
    public function testNoUsefulTitlesAreRemovedForReadme(): void
    {
        $readme = <<<EOR
            Lorem ipsum dolor sit amet.

            # some title

            EOR;
        $readmeHtml = <<<EOR
            <p>Lorem ipsum dolor sit amet.</p>
            <h1>some title</h1>

            EOR;

        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'README.md']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('README.md', 'master')
                         ->willReturn($readme);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        self::assertSame($readmeHtml, $readme->contents);
    }

    public function testSurroundsTextReadme(): void
    {
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'README.txt']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('README.txt', 'master')
                         ->willReturn('This is the readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        self::assertSame('<pre>This is the readme</pre>', $readme->contents);
    }

    public function testUnderstandsDifferentFileNames(): void
    {
        $this->bindReadmeDriver();
        $this->driverMock->method('getRootIdentifier')->willReturn('master');
        $this->driverMock->method('getComposerInformation')
                         ->willReturn(['readme' => 'liesmich']);
        $this->driverMock->expects($this->once())->method('getFileContent')->with('liesmich', 'master')
                         ->willReturn('This is the readme');

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $readme = $this->getEM()->find(PackageReadme::class, $this->package->getId());
        self::assertSame('<pre>This is the readme</pre>', $readme->contents);
    }

    public function testReadmeParsing(): void
    {
        $readme = <<<'SOURCE'
            <div id="readme" class="md" data-path="README.md"><article class="markdown-body entry-content container-lg" itemprop="text"><h1>PROJECT NAME</h1><p dir="auto"><a target="_blank" rel="noopener noreferrer" href="docs/img/header.jpg"><img src="docs/img/header.jpg" alt="Fork CMS" style="max-width: 100%;"></a></p>
            <p dir="auto"><a href="https://github.com/forkcms/forkcms/actions?query&#61;workflow+run-tests+branch%3Amaster"><img src="https://camo.githubusercontent.com/3e6124495dd6d2a2943f2bb8f9ddc1a021975e815a76c969d0e4ac2ee0c83044/68747470733a2f2f696d672e736869656c64732e696f2f6769746875622f776f726b666c6f772f7374617475732f666f726b636d732f666f726b636d732f72756e2d7465737473" alt="Build Status" data-canonical-src="https://img.shields.io/github/workflow/status/forkcms/forkcms/run-tests" style="max-width: 100%;"></a>
            <a href="https://packagist.org/packages/forkcms/forkcms" rel="nofollow"><img src="https://camo.githubusercontent.com/079cfede4022aeaf86ef7121aee97d41c7fb2a4978313be826fb97ff97f9ea49/68747470733a2f2f706f7365722e707567782e6f72672f666f726b636d732f666f726b636d732f762f737461626c65" alt="Latest Stable Version" data-canonical-src="https://poser.pugx.org/forkcms/forkcms/v/stable" style="max-width: 100%;"></a>
            <a href="https://packagist.org/packages/forkcms/forkcms" rel="nofollow"><img src="https://camo.githubusercontent.com/1688b5b9a70fd0d4b1617cabbaf2796581ee594959d7c8a133cfdc5adbeeb593/68747470733a2f2f706f7365722e707567782e6f72672f666f726b636d732f666f726b636d732f6c6963656e7365" alt="License" data-canonical-src="https://poser.pugx.org/forkcms/forkcms/license" style="max-width: 100%;"></a>
            <a href="http://codecov.io/github/forkcms/forkcms?branch=master" rel="nofollow"><img src="https://camo.githubusercontent.com/c23678264bfbf2c33e3e3ec01cd98cd14f555dd089cd9179f9711bd9e0e922fc/68747470733a2f2f636f6465636f762e696f2f67682f666f726b636d732f666f726b636d732f6272616e63682f6d61737465722f67726170682f62616467652e7376673f746f6b656e3d61686a373068564f3239" alt="Code Coverage" data-canonical-src="https://codecov.io/gh/forkcms/forkcms/branch/master/graph/badge.svg?token=ahj70hVO29" style="max-width: 100%;"></a>
            <a href="http://docs.fork-cms.com/" rel="nofollow"><img src="https://camo.githubusercontent.com/c3eb421d08c0bd1532c0202cb4f553ff980a137542649c5efb8070675aa7d8ae/68747470733a2f2f696d672e736869656c64732e696f2f62616467652f646f63732d6c61746573742d627269676874677265656e2e737667" alt="Documentation Status" data-canonical-src="https://img.shields.io/badge/docs-latest-brightgreen.svg" style="max-width: 100%;"></a>
            <a href="https://huntr.dev" rel="nofollow"><img src="https://camo.githubusercontent.com/e4d94c2f9b165cf77f52242133dc5cec8ff52b03ca22794e2098d2a44665c6ff/68747470733a2f2f63646e2e68756e74722e6465762f68756e74725f73656375726974795f62616467652e737667" alt="huntr.dev | the place to protect open source" data-canonical-src="https://cdn.huntr.dev/huntr_security_badge.svg" style="max-width: 100%;"></a></p>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Installation</h2><a id="user-content-installation" class="anchor" aria-label="Permalink: Installation" href="#installation"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <ol dir="auto">
            <li><g-emoji class="g-emoji" alias="warning">⚠️</g-emoji> Test Emoji Make sure you have <a href="https://getcomposer.org/" rel="nofollow">composer</a> installed.</li>
            <li>Run <code>composer create-project forkcms/forkcms .</code> in your document root.</li>
            <li>Browse to your website</li>
            <li>Follow the steps on-screen</li>
            <li>Have fun!</li><a href="https://example.org?query=foo+bar+baz"></a>
            </ol>
            <div class="markdown-heading" dir="auto"><h3 class="heading-element" dir="auto">Dependencies</h3><a id="user-content-dependencies" class="anchor" aria-label="Permalink: Dependencies" href="#dependencies"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto"><strong>Remark</strong>: If you are using GIT instead of composer create-project or the zip-file from <a href="http://www.fork-cms.com" rel="nofollow">http://www.fork-cms.com</a>, you
            should install our dependencies. The dependencies are handled by <a href="http://getcomposer.org/" rel="nofollow">composer</a></p>
            <p dir="auto">To install the dependencies, you can run the command below in the document-root:</p>
            <div class="snippet-clipboard-content notranslate position-relative overflow-auto" data-snippet-clipboard-copy-content="composer install -o"><pre class="notranslate"><code>composer install -o
            </code></pre></div>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Security</h2><a id="user-content-security" class="anchor" aria-label="Permalink: Security" href="#security"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto">If you discover any security-related issues, please email <a href="mailto:core@fork-cms.com">core@fork-cms.com</a> instead of using the issue tracker.
            HTML is allowed in translations because you sometimes need it. Any reports regarding this will not be accepted as a security issue. Owners of a website can narrow down who can add/edit translation strings using the group permissions.</p>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Bugs</h2><a id="user-content-bugs" class="anchor" aria-label="Permalink: Bugs" href="#bugs"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto">If you encounter any bugs, please create an issue on <a href="https://github.com/forkcms/forkcms/issues">Github</a>.
            If you're stuck or would like to discuss Fork CMS: <a href="https://fork-cms.herokuapp.com" rel="nofollow"><img src="https://camo.githubusercontent.com/f21b09fbe2280a6ee4a1badd19dd95404a233c132c021239d80d07a5e44bc8ec/68747470733a2f2f696d6775722e636f6d2f7a5875765264772e706e67" alt="Join our Slack channel" data-canonical-src="https://imgur.com/zXuvRdw.png" style="max-width: 100%;"> Join our Slack Channel!</a></p>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Running the tests</h2><a id="user-content-running-the-tests" class="anchor" aria-label="Permalink: Running the tests" href="#running-the-tests"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto">We use phpunit as a test framework. It's installed when using composer install.
            To be able to run them, make sure you have a database with the same credentials as
            your normal database and with the name suffixed with _test.</p>
            <p dir="auto">Because we support multiple php versions it gave some issues. Therefore we use the bridge from symfony.</p>
            <p dir="auto">Running the tests:</p>
            <div class="snippet-clipboard-content notranslate position-relative overflow-auto" data-snippet-clipboard-copy-content="composer test"><pre class="notranslate"><code>composer test
            </code></pre></div>
            <p dir="auto">Running only the unit, functional, or the installer tests</p>
            <div class="snippet-clipboard-content notranslate position-relative overflow-auto" data-snippet-clipboard-copy-content=" composer test -- --testsuite=functional
             composer test -- --testsuite=unit
             composer test -- --testsuite=installer"><pre class="notranslate"><code> composer test -- --testsuite=functional
             composer test -- --testsuite=unit
             composer test -- --testsuite=installer
            </code></pre></div>
            <p dir="auto">If you want to run all the tests except the ones from the installer use</p>
            <div class="snippet-clipboard-content notranslate position-relative overflow-auto" data-snippet-clipboard-copy-content="composer test -- --exclude-group=installer"><pre class="notranslate"><code>composer test -- --exclude-group=installer
            </code></pre></div>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Styling the backend</h2><a id="user-content-styling-the-backend" class="anchor" aria-label="Permalink: Styling the backend" href="#styling-the-backend"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto">The backend uses <a href="http://www.getbootstrap.com" rel="nofollow">Bootstrap</a> in combination with Sass. To make changes, you should make
            the changes into the scss-files, and regenerate the real css with <code>gulp build</code>.</p>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Yarn</h2><a id="user-content-yarn" class="anchor" aria-label="Permalink: Yarn" href="#yarn"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto">We use <a href="https://yarnpkg.com/" rel="nofollow">yarn</a> to install our dependencies. For now we have a <code>gulp</code>-script that moves everything to
            the correct directories. So if you change the dependencies, make sure you run <code>gulp build</code>.</p>
            <div class="markdown-heading" dir="auto"><h2 class="heading-element" dir="auto">Community</h2><a id="user-content-community" class="anchor" aria-label="Permalink: Community" href="#community"><svg class="octicon octicon-link" viewBox="0 0 16 16" version="1.1" width="16" height="16" aria-hidden="true"><path d="m7.775 3.275 1.25-1.25a3.5 3.5 0 1 1 4.95 4.95l-2.5 2.5a3.5 3.5 0 0 1-4.95 0 .751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018 1.998 1.998 0 0 0 2.83 0l2.5-2.5a2.002 2.002 0 0 0-2.83-2.83l-1.25 1.25a.751.751 0 0 1-1.042-.018.751.751 0 0 1-.018-1.042Zm-4.69 9.64a1.998 1.998 0 0 0 2.83 0l1.25-1.25a.751.751 0 0 1 1.042.018.751.751 0 0 1 .018 1.042l-1.25 1.25a3.5 3.5 0 1 1-4.95-4.95l2.5-2.5a3.5 3.5 0 0 1 4.95 0 .751.751 0 0 1-.018 1.042.751.751 0 0 1-1.042.018 1.998 1.998 0 0 0-2.83 0l-2.5 2.5a1.998 1.998 0 0 0 0 2.83Z"></path></svg></a></div>
            <p dir="auto"><a href="https://fork-cms.herokuapp.com" rel="nofollow"><img src="https://camo.githubusercontent.com/f21b09fbe2280a6ee4a1badd19dd95404a233c132c021239d80d07a5e44bc8ec/68747470733a2f2f696d6775722e636f6d2f7a5875765264772e706e67" alt="Join our Slack channel" data-canonical-src="https://imgur.com/zXuvRdw.png" style="max-width: 100%;"> Join our Slack Channel!</a></p>
            <p dir="auto"><em>The Fork CMS team</em></p>
            <img src="https://private-user-images.githubusercontent.com/abcdef">
            <a href="https://private-user-images.githubusercontent.com/42083846/370308489-1bf9b427-0daf-4b69-9b45-a9a8fc09467f.png?jwt=eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJnaXRodWIuY29tIiwiYXVkIjoicmF3LmdpdGh1YnVzZXJjb250ZW50LmNvbSIsImtleSI6ImtleTUiLCJleHAiOjE3Mjc4NDc4MDgsIm5iZiI6MTcyNzg0NzUwOCwicGF0aCI6Ii80MjA4Mzg0Ni8zNzAzMDg0ODktMWJmOWI0MjctMGRhZi00YjY5LTliNDUtYTlhOGZjMDk0NjdmLnBuZz9YLUFtei1BbGdvcml0aG09QVdTNC1ITUFDLVNIQTI1NiZYLUFtei1DcmVkZW50aWFsPUFLSUFWQ09EWUxTQTUzUFFLNFpBJTJGMjAyNDEwMDIlMkZ1cy1lYXN0LTElMkZzMyUyRmF3czRfcmVxdWVzdCZYLUFtei1EYXRlPTIwMjQxMDAyVDA1MzgyOFomWC1BbXotRXhwaXJlcz0zMDAmWC1BbXotU2lnbmF0dXJlPTg5NWEyNTJhY2MzYzQxN2NmZWM1Yjc4NTZhNGYzYmViNmNjMDEzMmUzYmE1MTk4OTZlNDZlM2IyZWMzYmUzODImWC1BbXotU2lnbmVkSGVhZGVycz1ob3N0In0.8WVQcF1h41-gYzy3FdeX6E0F7MrcEfJM8EcTR6cWbLk"><img src="https://private-user-images.githubusercontent.com/42083846/370308489-1bf9b427-0daf-4b69-9b45-a9a8fc09467f.png?jwt=eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJnaXRodWIuY29tIiwiYXVkIjoicmF3LmdpdGh1YnVzZXJjb250ZW50LmNvbSIsImtleSI6ImtleTUiLCJleHAiOjE3Mjc4NDc4MDgsIm5iZiI6MTcyNzg0NzUwOCwicGF0aCI6Ii80MjA4Mzg0Ni8zNzAzMDg0ODktMWJmOWI0MjctMGRhZi00YjY5LTliNDUtYTlhOGZjMDk0NjdmLnBuZz9YLUFtei1BbGdvcml0aG09QVdTNC1ITUFDLVNIQTI1NiZYLUFtei1DcmVkZW50aWFsPUFLSUFWQ09EWUxTQTUzUFFLNFpBJTJGMjAyNDEwMDIlMkZ1cy1lYXN0LTElMkZzMyUyRmF3czRfcmVxdWVzdCZYLUFtei1EYXRlPTIwMjQxMDAyVDA1MzgyOFomWC1BbXotRXhwaXJlcz0zMDAmWC1BbXotU2lnbmF0dXJlPTg5NWEyNTJhY2MzYzQxN2NmZWM1Yjc4NTZhNGYzYmViNmNjMDEzMmUzYmE1MTk4OTZlNDZlM2IyZWMzYmUzODImWC1BbXotU2lnbmVkSGVhZGVycz1ob3N0In0.8WVQcF1h41-gYzy3FdeX6E0F7MrcEfJM8EcTR6cWbLk"></a>

            </article></div>
            SOURCE;

        $reflMethod = new \ReflectionMethod($this->updater, 'prepareReadme');
        $readme = $reflMethod->invoke($this->updater, $readme, 'github.com', 'foo', 'bar');

        self::assertSame(<<<'EXPECTED'
            <p><a target="_blank" href="https://github.com/foo/bar/blob/HEAD/docs/img/header.jpg" rel="nofollow noindex noopener external ugc"><img src="https://raw.github.com/foo/bar/HEAD/docs/img/header.jpg" alt="Fork CMS" /></a></p>
            <p><a href="https://github.com/forkcms/forkcms/actions?query&#61;workflow&#43;run-tests&#43;branch%3Amaster" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/3e6124495dd6d2a2943f2bb8f9ddc1a021975e815a76c969d0e4ac2ee0c83044/68747470733a2f2f696d672e736869656c64732e696f2f6769746875622f776f726b666c6f772f7374617475732f666f726b636d732f666f726b636d732f72756e2d7465737473" alt="Build Status" /></a>
            <a href="https://packagist.org/packages/forkcms/forkcms" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/079cfede4022aeaf86ef7121aee97d41c7fb2a4978313be826fb97ff97f9ea49/68747470733a2f2f706f7365722e707567782e6f72672f666f726b636d732f666f726b636d732f762f737461626c65" alt="Latest Stable Version" /></a>
            <a href="https://packagist.org/packages/forkcms/forkcms" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/1688b5b9a70fd0d4b1617cabbaf2796581ee594959d7c8a133cfdc5adbeeb593/68747470733a2f2f706f7365722e707567782e6f72672f666f726b636d732f666f726b636d732f6c6963656e7365" alt="License" /></a>
            <a href="http://codecov.io/github/forkcms/forkcms?branch&#61;master" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/c23678264bfbf2c33e3e3ec01cd98cd14f555dd089cd9179f9711bd9e0e922fc/68747470733a2f2f636f6465636f762e696f2f67682f666f726b636d732f666f726b636d732f6272616e63682f6d61737465722f67726170682f62616467652e7376673f746f6b656e3d61686a373068564f3239" alt="Code Coverage" /></a>
            <a href="http://docs.fork-cms.com/" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/c3eb421d08c0bd1532c0202cb4f553ff980a137542649c5efb8070675aa7d8ae/68747470733a2f2f696d672e736869656c64732e696f2f62616467652f646f63732d6c61746573742d627269676874677265656e2e737667" alt="Documentation Status" /></a>
            <a href="https://huntr.dev" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/e4d94c2f9b165cf77f52242133dc5cec8ff52b03ca22794e2098d2a44665c6ff/68747470733a2f2f63646e2e68756e74722e6465762f68756e74725f73656375726974795f62616467652e737667" alt="huntr.dev | the place to protect open source" /></a></p>
            <h2>Installation</h2><a id="user-content-installation" class="anchor" href="#user-content-installation" rel="nofollow noindex noopener external ugc"></a>
            <ol>
            <li>⚠️ Test Emoji Make sure you have <a href="https://getcomposer.org/" rel="nofollow noindex noopener external ugc">composer</a> installed.</li>
            <li>Run <code>composer create-project forkcms/forkcms .</code> in your document root.</li>
            <li>Browse to your website</li>
            <li>Follow the steps on-screen</li>
            <li>Have fun!</li><a href="https://example.org?query&#61;foo&#43;bar&#43;baz" rel="nofollow noindex noopener external ugc"></a>
            </ol>
            <h3>Dependencies</h3><a id="user-content-dependencies" class="anchor" href="#user-content-dependencies" rel="nofollow noindex noopener external ugc"></a>
            <p><strong>Remark</strong>: If you are using GIT instead of composer create-project or the zip-file from <a href="http://www.fork-cms.com" rel="nofollow noindex noopener external ugc">http://www.fork-cms.com</a>, you
            should install our dependencies. The dependencies are handled by <a href="http://getcomposer.org/" rel="nofollow noindex noopener external ugc">composer</a></p>
            <p>To install the dependencies, you can run the command below in the document-root:</p>
            <pre><code>composer install -o
            </code></pre>
            <h2>Security</h2><a id="user-content-security" class="anchor" href="#user-content-security" rel="nofollow noindex noopener external ugc"></a>
            <p>If you discover any security-related issues, please email <a href="mailto:core&#64;fork-cms.com" rel="nofollow noindex noopener external ugc">core&#64;fork-cms.com</a> instead of using the issue tracker.
            HTML is allowed in translations because you sometimes need it. Any reports regarding this will not be accepted as a security issue. Owners of a website can narrow down who can add/edit translation strings using the group permissions.</p>
            <h2>Bugs</h2><a id="user-content-bugs" class="anchor" href="#user-content-bugs" rel="nofollow noindex noopener external ugc"></a>
            <p>If you encounter any bugs, please create an issue on <a href="https://github.com/forkcms/forkcms/issues" rel="nofollow noindex noopener external ugc">Github</a>.
            If you&#039;re stuck or would like to discuss Fork CMS: <a href="https://fork-cms.herokuapp.com" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/f21b09fbe2280a6ee4a1badd19dd95404a233c132c021239d80d07a5e44bc8ec/68747470733a2f2f696d6775722e636f6d2f7a5875765264772e706e67" alt="Join our Slack channel" /> Join our Slack Channel!</a></p>
            <h2>Running the tests</h2><a id="user-content-running-the-tests" class="anchor" href="#user-content-running-the-tests" rel="nofollow noindex noopener external ugc"></a>
            <p>We use phpunit as a test framework. It&#039;s installed when using composer install.
            To be able to run them, make sure you have a database with the same credentials as
            your normal database and with the name suffixed with _test.</p>
            <p>Because we support multiple php versions it gave some issues. Therefore we use the bridge from symfony.</p>
            <p>Running the tests:</p>
            <pre><code>composer test
            </code></pre>
            <p>Running only the unit, functional, or the installer tests</p>
            <pre><code> composer test -- --testsuite&#61;functional
             composer test -- --testsuite&#61;unit
             composer test -- --testsuite&#61;installer
            </code></pre>
            <p>If you want to run all the tests except the ones from the installer use</p>
            <pre><code>composer test -- --exclude-group&#61;installer
            </code></pre>
            <h2>Styling the backend</h2><a id="user-content-styling-the-backend" class="anchor" href="#user-content-styling-the-backend" rel="nofollow noindex noopener external ugc"></a>
            <p>The backend uses <a href="http://www.getbootstrap.com" rel="nofollow noindex noopener external ugc">Bootstrap</a> in combination with Sass. To make changes, you should make
            the changes into the scss-files, and regenerate the real css with <code>gulp build</code>.</p>
            <h2>Yarn</h2><a id="user-content-yarn" class="anchor" href="#user-content-yarn" rel="nofollow noindex noopener external ugc"></a>
            <p>We use <a href="https://yarnpkg.com/" rel="nofollow noindex noopener external ugc">yarn</a> to install our dependencies. For now we have a <code>gulp</code>-script that moves everything to
            the correct directories. So if you change the dependencies, make sure you run <code>gulp build</code>.</p>
            <h2>Community</h2><a id="user-content-community" class="anchor" href="#user-content-community" rel="nofollow noindex noopener external ugc"></a>
            <p><a href="https://fork-cms.herokuapp.com" rel="nofollow noindex noopener external ugc"><img src="https://camo.githubusercontent.com/f21b09fbe2280a6ee4a1badd19dd95404a233c132c021239d80d07a5e44bc8ec/68747470733a2f2f696d6775722e636f6d2f7a5875765264772e706e67" alt="Join our Slack channel" /> Join our Slack Channel!</a></p>
            <p><em>The Fork CMS team</em></p>
            <img src="https://private-user-images.githubusercontent.com/abcdef" />
            <a href="https://github.com/user-attachments/assets/1bf9b427-0daf-4b69-9b45-a9a8fc09467f" rel="nofollow noindex noopener external ugc"><img src="https://github.com/user-attachments/assets/1bf9b427-0daf-4b69-9b45-a9a8fc09467f" /></a>


            EXPECTED, $readme);
    }

    public function testStableVersionWithUnchangedRefStaysSkipped(): void
    {
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');

        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->never())->method('notifyVersionReferenceChangeBlocked');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $blocked = $this->countAudits(AuditLogEventType::VersionReferenceChangeBlocked);
        self::assertSame(0, $blocked);
    }

    public function testStableVersionWithChangedRefIsBlockedAndAudited(): void
    {
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');

        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', '9999999999999999');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->once())->method('notifyVersionReferenceChangeBlocked')
            ->with($this->package, '1.0.0', 'abcdef1234567890', '9999999999999999');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($reloaded);
        self::assertSame('abcdef1234567890', $reloaded->getSource()['reference'] ?? null, 'stored source ref must not change on block');
        self::assertSame('9999999999999999', $reloaded->getLastBlockedReference());

        $audit = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::VersionReferenceChangeBlocked->value,
            'packageId' => $this->package->getId(),
        ]);
        self::assertNotNull($audit);
        self::assertSame('abcdef1234567890', $audit->attributes['ref_from']);
        self::assertSame('9999999999999999', $audit->attributes['ref_to']);
    }

    public function testStableBlockedTwiceWithSameRefDoesNotDuplicateAudit(): void
    {
        $version = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $version->setLastBlockedReference('9999999999999999');
        self::getEM()->persist($version);
        self::getEM()->flush();

        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', '9999999999999999');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->never())->method('notifyVersionReferenceChangeBlocked');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionReferenceChangeBlocked));
    }

    public function testStableRevertClearsLastBlockedReference(): void
    {
        $version = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $version->setLastBlockedReference('9999999999999999');
        self::getEM()->persist($version);
        self::getEM()->flush();

        // upstream goes back to the original ref
        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->never())->method('notifyVersionReferenceChangeBlocked');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg']);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getLastBlockedReference(), 'lastBlockedReference must be cleared when upstream reverts');
        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionReferenceChangeBlocked));
    }

    public function testIntentionallySoftDeletedStableIsNotRecreated(): void
    {
        $version = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $version->setSoftDeletedAt(new \DateTimeImmutable('-2 hours'));
        $version->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        self::getEM()->persist($version);
        self::getEM()->flush();

        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg']);
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getSoftDeletedAt(), 'maintainer-soft-deleted row must stay soft-deleted across an update run');
        self::assertSame(VersionDeletionReason::DeletedByMaintainer, $reloaded->getDeletionReason());
    }

    public function testBrandNewVersionWithoutEffectiveRefIsRejected(): void
    {
        // construct an upstream version with neither source nor dist reference
        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $row = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg']);
        self::assertNull($row, 'a version with no usable reference must not be created');
    }

    public function testAutoSoftDeletedDevVersionIsRecoveredWhenBranchReappearsWithNewRef(): void
    {
        $existing = $this->seedVersion($this->package, 'dev-main', 'oldref1234567890');
        $existing->setSoftDeletedAt(new \DateTimeImmutable('-2 hours'));
        $existing->setDeletionReason(VersionDeletionReason::AutoDeletedMissing);
        self::getEM()->persist($existing);
        self::getEM()->flush();

        $upstream = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'newref9999999999');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => 'dev-main']);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getSoftDeletedAt(), 'dev version must be recovered when branch reappears');
        self::assertNull($reloaded->getDeletionReason());
        self::assertSame('newref9999999999', $reloaded->getSource()['reference'] ?? null);
    }

    public function testDefaultBranchMissingUpstreamLosesItsFlagAndRegainsItWhenBack(): void
    {
        $em = self::getEM();
        $master = $this->seedVersion($this->package, 'dev-master', 'aaaa');
        $master->setIsDefaultBranch(true);
        $em->flush();
        $masterId = $master->getId();

        $upstreamMaster = $this->buildCompletePackage('test/pkg', 'dev-master', 'dev-master', 'aaaa');
        $upstreamMain = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'bbbb');
        $upstreamMain->setIsDefaultBranch(true);
        $upstream = [$upstreamMain];
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturnCallback(static function () use (&$upstream) {
            return $upstream;
        });
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        // master renamed to main
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $softDeleted = $em->getRepository(Version::class)->find($masterId);
        self::assertNotNull($softDeleted);
        self::assertSame(VersionDeletionReason::AutoDeletedMissing, $softDeleted->getDeletionReason());
        self::assertFalse($softDeleted->isDefaultBranch());
        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionSoftDeleted), 'dev branch churn is not audited');
        $defaults = $em->getRepository(Version::class)->findBy(['package' => $this->package->getId(), 'isDefaultBranch' => true]);
        self::assertSame(['dev-main'], array_map(static fn (Version $v): string => $v->getVersion(), $defaults));

        // master comes back as the default within the grace period
        $upstreamMain->setIsDefaultBranch(false);
        $upstreamMaster->setIsDefaultBranch(true);
        $upstream = [$upstreamMaster, $upstreamMain];
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $this->repositoryMock);

        $em->clear();
        $recovered = $em->getRepository(Version::class)->find($masterId);
        self::assertNotNull($recovered);
        self::assertNull($recovered->getSoftDeletedAt());
        self::assertTrue($recovered->isDefaultBranch());
        $defaults = $em->getRepository(Version::class)->findBy(['package' => $this->package->getId(), 'isDefaultBranch' => true]);
        self::assertSame(['dev-master'], array_map(static fn (Version $v): string => $v->getVersion(), $defaults));
    }

    public function testDeleteBeforeWipesDevRowsButPreservesStableAndSoftDeletedStable(): void
    {
        // Seed three rows: an active stable, a maintainer-soft-deleted stable, and a dev branch.
        // DELETE_BEFORE must wipe only the dev row, leave both stable rows untouched, and the
        // post-loop prune must not crash on the survivors after $em->refresh($package).
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $softDeleted = $this->seedVersion($this->package, '1.1.0', '1234567890abcdef');
        $softDeleted->setSoftDeletedAt(new \DateTimeImmutable('-2 hours'));
        $softDeleted->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        self::getEM()->persist($softDeleted);
        self::getEM()->flush();

        // Upstream only returns the active stable version — dev-main has disappeared from upstream
        // and 1.1.0 is also missing (consistent with the maintainer pull).
        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->never())->method('notifyVersionReferenceChangeBlocked');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, Updater::DELETE_BEFORE);

        $em = self::getEM();
        $em->clear();
        $versionRepo = $em->getRepository(Version::class);

        $active = $versionRepo->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']);
        self::assertNotNull($active, 'active stable row must survive DELETE_BEFORE');
        self::assertNull($active->getSoftDeletedAt());
        self::assertSame('abcdef1234567890', $active->getSource()['reference'] ?? null);

        $reloadedSoftDeleted = $versionRepo->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.1.0.0']);
        self::assertNotNull($reloadedSoftDeleted, 'maintainer-soft-deleted stable row must survive DELETE_BEFORE');
        self::assertNotNull($reloadedSoftDeleted->getSoftDeletedAt(), 'soft-delete marker must stay');
        self::assertSame(VersionDeletionReason::DeletedByMaintainer, $reloadedSoftDeleted->getDeletionReason());

        $dev = $versionRepo->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => 'dev-main']);
        self::assertNull($dev, 'dev row must be hard-deleted by DELETE_BEFORE');

        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionReferenceChangeBlocked));
    }

    public function testDependentSuggesterSourceUpdatedForUnchangedStableVersion(): void
    {
        // Regression guard: a non-soft-deleted stable row that survives the immutability gate
        // unchanged must still seed the dependent/suggester tables for the package — even though
        // updateInformation returns VersionSkippedResult (no entity is loaded for the skipped row).
        // Previously $versionId defaulted to false on the skip path, so the first such version
        // pinned $dependentSuggesterSource to false and updateDependentSuggesters() never ran.
        $em = self::getEM();
        $version = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $link = new RequireLink();
        $link->setVersion($version);
        $link->setPackageName('composer/semver');
        $link->setPackageVersion('^3.2.0');
        $em->persist($link);
        $em->flush();

        $upstream = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $dependents = $em->getRepository(Dependent::class)->findBy(['package' => $this->package->getId()]);
        self::assertCount(1, $dependents, 'dependent row must be (re)inserted from the unchanged stable version');
        self::assertSame('composer/semver', $dependents[0]->getPackageName());
    }

    public function testUpdateSourceDistUrlRewritesUrlsViaEntityAndKeepsRefsAndShasumIntact(): void
    {
        $em = self::getEM();
        $ref = str_repeat('a', 40);
        $shasum = str_repeat('b', 64);

        $version = $this->seedVersion($this->package, '1.0.0', $ref);
        $version->setSource(['type' => 'git', 'url' => 'https://old.example.com/test/pkg.git', 'reference' => $ref]);
        $version->setDist(['type' => 'zip', 'url' => 'https://old.example.com/dist/'.$ref, 'reference' => $ref, 'shasum' => $shasum]);
        $em->persist($version);
        $em->flush();
        $versionId = $version->getId();

        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://new.example.com/test/pkg.git');
        $upstream->setSourceReference($ref);
        $upstream->setDistType('zip');
        $upstream->setDistUrl('https://new.example.com/dist/'.$ref);
        $upstream->setDistReference($ref);
        // upstream shasum intentionally differs to prove the rewrite does NOT touch shasum
        $upstream->setDistSha1Checksum(str_repeat('c', 64));

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);

        $driver = $this->createStub(GitDriver::class);
        $driver->method('getRootIdentifier')->willReturn('master');
        $driver->method('getComposerInformation')->willReturn([]);
        $driver->method('getDist')->willReturn(['type' => 'zip', 'url' => 'https://new.example.com/dist/'.$ref, 'reference' => $ref, 'shasum' => $shasum]);
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $packageManagerMock = $this->createMock(PackageManager::class);
        $packageManagerMock->expects($this->never())->method('notifyVersionReferenceChangeBlocked');
        $this->rebuildUpdater($packageManagerMock);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, Updater::UPDATE_SOURCE_DIST_URL);

        $em->clear();
        $reloaded = $em->getRepository(Version::class)->find($versionId);
        self::assertNotNull($reloaded);
        self::assertSame('https://new.example.com/test/pkg.git', $reloaded->getSource()['url'] ?? null);
        self::assertSame($ref, $reloaded->getSource()['reference'] ?? null, 'source.reference must not change');
        self::assertSame('git', $reloaded->getSource()['type'] ?? null);
        self::assertSame('https://new.example.com/dist/'.$ref, $reloaded->getDist()['url'] ?? null);
        self::assertSame($ref, $reloaded->getDist()['reference'] ?? null, 'dist.reference must not change');
        self::assertSame($shasum, $reloaded->getDist()['shasum'] ?? null, 'dist.shasum must not be overwritten');

        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionReferenceChangeBlocked));
    }

    public function testUpdateSourceDistUrlSkipsWhenDriverDistUrlDoesNotMatch(): void
    {
        $em = self::getEM();
        $ref = str_repeat('a', 40);
        $shasum = str_repeat('b', 64);

        $version = $this->seedVersion($this->package, '1.0.0', $ref);
        $version->setSource(['type' => 'git', 'url' => 'https://old.example.com/test/pkg.git', 'reference' => $ref]);
        $version->setDist(['type' => 'zip', 'url' => 'https://old.example.com/dist/'.$ref, 'reference' => $ref, 'shasum' => $shasum]);
        $em->persist($version);
        $em->flush();
        $versionId = $version->getId();

        $upstream = new CompletePackage('test/pkg', '1.0.0.0', '1.0.0');
        $upstream->setSourceType('git');
        $upstream->setSourceUrl('https://attacker.example.com/test/pkg.git');
        $upstream->setSourceReference($ref);
        $upstream->setDistType('zip');
        $upstream->setDistUrl('https://attacker.example.com/dist/'.$ref);
        $upstream->setDistReference($ref);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);

        $driver = $this->createStub(GitDriver::class);
        $driver->method('getRootIdentifier')->willReturn('master');
        $driver->method('getComposerInformation')->willReturn([]);
        // driver-confirmed dist URL points elsewhere — the incoming claim must be rejected
        $driver->method('getDist')->willReturn(['type' => 'zip', 'url' => 'https://different.example.com/dist/'.$ref, 'reference' => $ref, 'shasum' => $shasum]);
        $this->repositoryMock->method('getDriver')->willReturn($driver);

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, Updater::UPDATE_SOURCE_DIST_URL);

        $em->clear();
        $reloaded = $em->getRepository(Version::class)->find($versionId);
        self::assertNotNull($reloaded);
        self::assertSame('https://old.example.com/test/pkg.git', $reloaded->getSource()['url'] ?? null, 'URL must not be rewritten when driver disagrees');
        self::assertSame('https://old.example.com/dist/'.$ref, $reloaded->getDist()['url'] ?? null);
    }

    public function testAutoSoftDeletedDevVersionIsRecoveredWhenBranchReappearsWithUnchangedRef(): void
    {
        $existing = $this->seedVersion($this->package, 'dev-main', 'sameref1234567890');
        $existing->setSoftDeletedAt(new \DateTimeImmutable('-2 hours'));
        $existing->setDeletionReason(VersionDeletionReason::AutoDeletedMissing);
        self::getEM()->persist($existing);
        self::getEM()->flush();

        // upstream re-appears with the *same* ref the row had before being auto-soft-deleted
        $upstream = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'sameref1234567890');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => 'dev-main']);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getSoftDeletedAt(), 'auto-soft-deleted dev rows must be recovered even when the ref is unchanged');
        self::assertNull($reloaded->getDeletionReason());
        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionRecovered), 'dev branch churn is not audited');
    }

    public function testStableVersionMissingUpstreamIsSoftDeletedNotRemovedThenRecovers(): void
    {
        $em = self::getEM();
        // Two active stable versions. Upstream will drop 1.0.0 but keep 1.1.0 around so the version
        // list is never empty (and the recover SQL always has a non-empty id set to work with).
        $gone = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $kept = $this->seedVersion($this->package, '1.1.0', 'fedcba0987654321');
        $goneId = $gone->getId();
        $keptId = $kept->getId();

        // Crawl 1: 1.0.0 has disappeared upstream. As an immutable stable version it must be
        // soft-deleted (auto_missing), never hard-deleted — its (package, version) slot must persist.
        $upstreamKept = $this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'fedcba0987654321');
        $repo1 = $this->createStub(VcsRepository::class);
        $repo1->method('getPackages')->willReturn([$upstreamKept]);
        $repo1->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $repo1);

        $em->clear();
        $afterPrune = $em->getRepository(Version::class)->find($goneId);
        self::assertNotNull($afterPrune, 'immutable stable version must never be hard-deleted when its tag disappears');
        self::assertNotNull($afterPrune->getSoftDeletedAt(), 'missing stable version must be soft-deleted');
        self::assertSame(VersionDeletionReason::AutoDeletedMissing, $afterPrune->getDeletionReason());
        self::assertNull($em->getRepository(Version::class)->find($keptId)?->getSoftDeletedAt(), 'still-present stable version stays active');

        $softDeleteAudit = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::VersionSoftDeleted, 'packageId' => $this->package->getId()]);
        self::assertNotNull($softDeleteAudit);
        self::assertSame('1.0.0', $softDeleteAudit->attributes['version']);
        self::assertSame(VersionDeletionReason::AutoDeletedMissing->value, $softDeleteAudit->attributes['reason']);
        self::assertNull($softDeleteAudit->userId);

        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);

        // the version stays missing: no repeat audit
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repo1);
        self::assertSame(1, $this->countAudits(AuditLogEventType::VersionSoftDeleted));
        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionRecovered));

        // Crawl 2: the tag reappears at the same ref → the version auto-recovers.
        $upstreamGone = $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890');
        $repo2 = $this->createStub(VcsRepository::class);
        $repo2->method('getPackages')->willReturn([$upstreamGone, $upstreamKept]);
        $repo2->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repo2);

        $em->clear();
        $recovered = $em->getRepository(Version::class)->find($goneId);
        self::assertNotNull($recovered);
        self::assertNull($recovered->getSoftDeletedAt(), 'stable version must auto-recover when its tag reappears');
        self::assertNull($recovered->getDeletionReason());

        $recoverAudit = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::VersionRecovered, 'packageId' => $this->package->getId()]);
        self::assertNotNull($recoverAudit);
        self::assertSame('1.0.0', $recoverAudit->attributes['version']);
        self::assertSame(VersionDeletionReason::AutoDeletedMissing->value, $recoverAudit->attributes['previousReason']);
        self::assertSame(1, $this->countAudits(AuditLogEventType::VersionRecovered));
        self::assertSame(1, $this->countAudits(AuditLogEventType::VersionSoftDeleted));
    }

    public function testVersionPulledDuringACrawlIsNotOverwrittenByTheAutoSoftDelete(): void
    {
        $em = self::getEM();
        $pulled = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $this->seedVersion($this->package, '1.1.0', 'fedcba0987654321');
        $em->flush();
        $pulledId = $pulled->getId();

        // the crawl read the versions before the maintainer pulled 1.0.0
        $staleVersions = $em->getRepository(Version::class)->getVersionMetadataForUpdate($this->package);
        $pulled->setSoftDeletedAt(new \DateTimeImmutable());
        $pulled->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        $em->flush();

        $upstreamKept = $this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'fedcba0987654321');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstreamKept]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, 0, $staleVersions);

        $em->clear();
        self::assertSame(VersionDeletionReason::DeletedByMaintainer, $em->getRepository(Version::class)->find($pulledId)?->getDeletionReason());
        self::assertSame(0, $this->countAudits(AuditLogEventType::VersionSoftDeleted));
    }

    public function testStableVersionRejectedByTheLoaderIsKeptWhileDevVersionIsSoftDeleted(): void
    {
        $em = self::getEM();
        $stable = $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $dev = $this->seedVersion($this->package, 'dev-main', '1234567890abcdef');
        $this->seedVersion($this->package, '1.1.0', 'fedcba0987654321');
        $stableId = $stable->getId();
        $devId = $dev->getId();

        $loader = new PackagistValidatingLoader(new ArrayLoader());
        foreach ([['1.0.0', '1.0.0.0'], ['dev-main', 'dev-main']] as [$version, $normalized]) {
            try {
                $loader->load(['name' => 'test/pkg', 'version' => $version, 'version_normalized' => $normalized, 'source' => ['type' => 'svn', 'url' => 'https://example.com/svn', 'reference' => 'trunk@1']]);
                self::fail('The svn source should have been rejected');
            } catch (\UnexpectedValueException) {
            }
        }

        $repo = $this->createStub(VcsRepository::class);
        $repo->method('getPackages')->willReturn([$this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'fedcba0987654321')]);
        $repo->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $repo, 0, null, null, $loader);

        $em->clear();
        self::assertNull($em->getRepository(Version::class)->find($stableId)?->getSoftDeletedAt());
        self::assertNotNull($em->getRepository(Version::class)->find($devId)?->getSoftDeletedAt());
    }

    /**
     * @param list<string> $expected
     */
    #[TestWith([0, ['1.0.0', 'dev-Feature+1', '2.x-dev', '1.1.0']])]
    #[TestWith([Updater::DELETE_BEFORE, ['1.0.0', '1.1.0']])]
    public function testVersionsWhichCouldNotBeReadAreKeptUnlessRebuilding(int $flags, array $expected): void
    {
        $em = self::getEM();
        $ids = [];
        foreach (['1.0.0', 'dev-Feature+1', '2.x-dev', '1.1.0', 'dev-gone', 'dev-no-composer-json'] as $version) {
            $ids[$version] = $this->seedVersion($this->package, $version, 'abcdef1234567890')->getId();
        }

        $this->updateWithUnreadVersions(
            [$this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'abcdef1234567890')],
            [
                'tags' => ['v1.0.0' => self::timeout()],
                'branches' => ['Feature#1' => self::timeout(), '2.x' => self::timeout(), 'no-composer-json' => new TransportException('Not found', 404)],
            ],
            $flags,
        );

        $em->clear();
        $kept = [];
        foreach ($ids as $version => $id) {
            $row = $em->getRepository(Version::class)->find($id);
            if ($row !== null && $row->getSoftDeletedAt() === null) {
                $kept[] = $version;
            }
        }
        self::assertSame($expected, $kept);
    }

    public function testUnreadVersionSoftDeletedEarlierIsNotPurged(): void
    {
        $em = self::getEM();
        $dev = $this->seedVersion($this->package, 'dev-main', 'abcdef1234567890');
        $dev->setSoftDeletedAt(new \DateTimeImmutable('-2 days'));
        $dev->setDeletionReason(VersionDeletionReason::AutoDeletedMissing);
        $em->flush();
        $id = $dev->getId();

        $this->updateWithUnreadVersions([], ['branches' => ['main' => self::timeout()]]);

        $em->clear();
        self::assertNotNull($em->getRepository(Version::class)->find($id));
    }

    public function testUnreadDefaultBranchKeepsItsFlagAndItsDependents(): void
    {
        $em = self::getEM();
        $main = $this->seedVersion($this->package, 'dev-main', 'abcdef1234567890');
        $main->setIsDefaultBranch(true);
        $link = new RequireLink();
        $link->setPackageName('acme/dependency');
        $link->setPackageVersion('^1.0');
        $link->setVersion($main);
        $main->addRequireLink($link);
        $em->persist($link);
        $this->seedVersion($this->package, '1.0.0', 'fedcba0987654321');
        $em->flush();
        $id = $main->getId();

        $this->updateWithUnreadVersions(
            [$this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'fedcba0987654321')],
            ['branches' => ['main' => self::timeout()]],
        );

        $em->clear();
        self::assertTrue($em->getRepository(Version::class)->find($id)?->isDefaultBranch());
        self::assertSame(['acme/dependency'], $em->getConnection()->fetchFirstColumn('SELECT packageName FROM dependent WHERE package_id = ?', [$this->package->getId()]));
    }

    public function testUnreadBranchLosesTheDefaultFlagToTheNewDefaultBranch(): void
    {
        $em = self::getEM();
        $master = $this->seedVersion($this->package, 'dev-master', 'abcdef1234567890');
        $master->setIsDefaultBranch(true);
        $em->flush();
        $id = $master->getId();
        $main = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'fedcba0987654321');
        $main->setIsDefaultBranch(true);

        $this->updateWithUnreadVersions([$main], ['branches' => ['master' => self::timeout()]]);

        $em->clear();
        $master = $em->getRepository(Version::class)->find($id);
        self::assertNotNull($master);
        self::assertNull($master->getSoftDeletedAt());
        self::assertFalse($master->isDefaultBranch());
    }

    /**
     * @param list<CompletePackage>                                       $packages
     * @param array<'tags'|'branches', array<string, TransportException>> $exceptions
     */
    private function updateWithUnreadVersions(array $packages, array $exceptions, int $flags = 0): void
    {
        $repository = $this->createStub(VcsRepository::class);
        $repository->method('getPackages')->willReturn($packages);
        $repository->method('getVersionTransportExceptions')->willReturn($exceptions);
        $repository->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $repository, $flags);
    }

    private static function timeout(): TransportException
    {
        return new TransportException('curl error 28 while downloading https://api.github.com/repos/test/pkg/contents/composer.json: Operation timed out');
    }

    public function testMarksForDumpWhenAVersionChanges(): void
    {
        $this->markPackageAsDumped();

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpRequested(), 'a created version must mark the package for re-dump');
    }

    public function testDoesNotMarkForDumpWhileVersionsAreStillBeingWritten(): void
    {
        // Marking mid-loop lets a dumper dump a half-written package and stamp dumpedAtV2 past the
        // mark, and the crawl has no reason to mark twice, so the rows written after it never get
        // dumped. insertVersion() runs once per stored version, i.e. exactly in the window that must
        // stay unmarked.
        $this->markPackageAsDumped();

        $package = $this->package;
        $marksSeenWhileWriting = [];
        $versionIdCache = $this->createStub(VersionIdCache::class);
        $versionIdCache->method('insertVersion')->willReturnCallback(
            static function () use ($package, &$marksSeenWhileWriting): void {
                $marksSeenWhileWriting[] = $package->getDumpRequestedAt();
            }
        );
        $this->rebuildUpdater($this->createStub(PackageManager::class), versionIdCache: $versionIdCache);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
            $this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'abcdef1234567891'),
            $this->buildCompletePackage('test/pkg', '1.2.0', '1.2.0.0', 'abcdef1234567892'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        self::assertCount(3, $marksSeenWhileWriting, 'all three versions must have been stored');
        self::assertSame([null, null, null], $marksSeenWhileWriting, 'the package must stay unmarked until the version loop is done');

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpRequested(), 'the mark still has to land once the crawl is done writing');
    }

    public function testMarksForDumpEvenWhenTheCrawlFailsAfterTheVersionWasWritten(): void
    {
        // Version writes are committed as they happen, so a failure in the crawl's network-bound tail
        // must not lose the mark: the next crawl finds the row already matching upstream and marks
        // nothing, leaving the change unpublished until some later crawl trips the crawledAt clause.
        $this->markPackageAsDumped();

        $providerManager = $this->createStub(ProviderManager::class);
        $providerManager->method('packageExists')->willThrowException(new \RuntimeException('provider list unreachable'));
        $this->rebuildUpdater($this->createStub(PackageManager::class), $providerManager);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        try {
            $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
            self::fail('the crawl was expected to fail after the version had been written');
        } catch (\RuntimeException $e) {
            self::assertSame('provider list unreachable', $e->getMessage());
        }

        self::assertNotNull(
            $this->getEM()->getRepository(Version::class)->findOneBy(['name' => 'test/pkg', 'normalizedVersion' => '1.0.0.0']),
            'the version must have been committed before the failure, or this test proves nothing'
        );

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpRequested(), 'a committed version change must stay marked when the rest of the crawl fails');
    }

    public function testMarksForDumpWhenTheCrawlFailsWhileWritingVersions(): void
    {
        $this->markPackageAsDumped();

        // the first version is committed, then the crawl dies with the EntityManager closed, as after a failed flush
        $em = $this->getEM();
        $versionIdCache = $this->createStub(VersionIdCache::class);
        $versionIdCache->method('insertVersion')->willReturnCallback(static function () use ($em): never {
            $em->close();

            throw new \RuntimeException('Lock wait timeout exceeded');
        });
        $this->rebuildUpdater($this->createStub(PackageManager::class), versionIdCache: $versionIdCache);

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
            $this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'abcdef1234567891'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        try {
            $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
            self::fail('the crawl was expected to fail while writing versions');
        } catch (\RuntimeException $e) {
            self::assertSame('Lock wait timeout exceeded', $e->getMessage());
        }

        $conn = $em->getConnection();
        self::assertSame(['1.0.0.0'], $conn->fetchFirstColumn('SELECT normalizedVersion FROM package_version WHERE package_id = :id', ['id' => $this->package->getId()]), 'the first version must have been committed before the failure, or this test proves nothing');
        $row = $conn->fetchAssociative('SELECT dumpRequestedAt, dumpedAtV2 FROM package WHERE id = :id', ['id' => $this->package->getId()]);
        self::assertIsArray($row);
        self::assertNotNull($row['dumpRequestedAt'], 'a crawl failing after committing a version must still mark the package for dump');
        self::assertGreaterThanOrEqual($row['dumpedAtV2'], $row['dumpRequestedAt']);
    }

    public function testDoesNotMarkForDumpWhenTheCrawlFailsBeforeWritingAnything(): void
    {
        $this->markPackageAsDumped();

        // fails inside the version loop, on the first version, before any row is written
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            new \Composer\Package\Package('test/pkg', '1.0.0.0', '1.0.0'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        try {
            $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);
            self::fail('the crawl was expected to fail');
        } catch (\LogicException $e) {
            self::assertStringContainsString('expected a CompletePackageInterface instance', $e->getMessage());
        }

        $this->getEM()->refresh($this->package);
        self::assertNull($this->package->getDumpRequestedAt(), 'a crawl that wrote nothing has nothing to dump');
    }

    public function testDoesNotMarkForDumpOnUnchangedStableRecrawl(): void
    {
        // an existing stable version already present with a reference matching the upstream below
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $this->markPackageAsDumped();

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $this->getEM()->refresh($this->package);
        self::assertNull($this->package->getDumpRequestedAt(), 'an unchanged re-crawl must not re-stale the metadata');
        self::assertFalse($this->package->isDumpRequested());
    }

    public function testForceDumpEscalatesAnUnchangedRecrawlToAFullRewrite(): void
    {
        // The manual update button schedules with force_dump, which must republish the files even
        // though nothing changed — that is what busts the CDN cache and can unstick replication.
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $this->markPackageAsDumped();

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.0.0', '1.0.0.0', 'abcdef1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock, Updater::FORCE_DUMP);

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpForced(), 'FORCE_DUMP must escalate past the dumper content comparison');
        self::assertNotNull($this->package->getDumpRequestedAt(), 'forcing must mark too, or an in-flight dump run erases the null');
    }

    public function testDoesNotMarkForDumpOnUnchangedDevRecrawl(): void
    {
        // The stable path short-circuits at the immutability gate, so it never reaches the dev flow —
        // cover a dev branch whose reference has not moved separately.
        $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        $this->markPackageAsDumped();

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'devref1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $this->getEM()->refresh($this->package);
        self::assertNull($this->package->getDumpRequestedAt(), 'a dev branch at an unchanged ref must not re-stale the metadata');
        self::assertFalse($this->package->isDumpRequested());
    }

    public function testMarksForDumpWhenAVersionDisappearsUpstream(): void
    {
        // 1.1.0 stays put at an unchanged ref so it contributes no marking of its own; only 1.0.0
        // vanishing (and so being auto-soft-deleted out of the dump) should mark the package.
        $this->seedVersion($this->package, '1.0.0', 'abcdef1234567890');
        $this->seedVersion($this->package, '1.1.0', 'fedcba0987654321');
        $this->markPackageAsDumped();

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', '1.1.0', '1.1.0.0', 'fedcba0987654321'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpRequested(), 'a version dropping out of the dump must mark the package for re-dump');
    }

    public function testMarksForDumpWhenAnAutoSoftDeletedVersionReappears(): void
    {
        $existing = $this->seedVersion($this->package, 'dev-main', 'sameref1234567890');
        $existing->setSoftDeletedAt(new \DateTimeImmutable('-2 hours'));
        $existing->setDeletionReason(VersionDeletionReason::AutoDeletedMissing);
        self::getEM()->persist($existing);
        $this->markPackageAsDumped();

        // same ref as the soft-deleted row, so only the auto-recovery — not a version rewrite — can
        // be what marks the package here
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([
            $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'sameref1234567890'),
        ]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $this->getEM()->refresh($this->package);
        self::assertTrue($this->package->isDumpRequested(), 'a recovered version rejoining the dump must mark the package for re-dump');
    }

    public function testAbandonedReplacementMismatchConvergesInsteadOfRebuildingEveryCrawl(): void
    {
        $em = self::getEM();
        $existing = $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        $existing->setIsDefaultBranch(true);
        $em->persist($existing);
        $versionId = $existing->getId();

        // package already abandoned with a replacement that disagrees with composer.json — before the
        // reconciliation this mismatch could never be written back, so every crawl rebuilt the version
        $this->package->setAbandoned(true);
        $this->package->setReplacementPackage('old/replacement');
        $this->markPackageAsDumped();

        $upstream = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'devref1234567890');
        $upstream->setIsDefaultBranch(true);
        $upstream->setAbandoned('new/replacement');
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertSame('new/replacement', $package->getReplacementPackage(), 'the crawl must reconcile the replacement, not just rebuild around it');
        self::assertTrue($package->isDumpRequested(), 'the reconciling crawl did change the version, so it marks for re-dump');

        $updatedAtAfterFirstCrawl = $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt();
        self::assertNotNull($updatedAtAfterFirstCrawl);

        // second crawl against the very same upstream must now be a no-op
        $package->setDumpedAtV2(new \DateTimeImmutable('+1 minute'));
        $em->flush();

        $repo2 = $this->createStub(VcsRepository::class);
        $repo2->method('getPackages')->willReturn([$upstream]);
        $repo2->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repo2);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertFalse($package->isDumpRequested(), 'a converged abandoned package must not re-stale its metadata on every crawl');
        self::assertEquals(
            $updatedAtAfterFirstCrawl,
            $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt(),
            'the version must not be rebuilt again, which would bump published-time and force a real CDN write'
        );
    }

    public function testAbandonmentDeclaredOnANonDefaultBranchDoesNotRebuildItOnEveryCrawl(): void
    {
        $em = self::getEM();
        $default = $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        $default->setIsDefaultBranch(true);
        $em->persist($default);
        $legacy = $this->seedVersion($this->package, 'dev-legacy', 'legacyref12345678');
        $legacyId = $legacy->getId();
        // a distinctly old timestamp, so a rebuild during the crawl cannot hide in the same second
        $legacyUpdatedAt = new \DateTimeImmutable('2026-01-01 00:00:00');
        $legacy->setUpdatedAt($legacyUpdatedAt);
        $em->flush();
        $this->markPackageAsDumped();

        // only the non-default branch declares abandonment. The package-level reconciliation runs for
        // the default branch only, so the package stays unabandoned — and the trigger has to be scoped
        // the same way, or it can never agree with the package and rebuilds dev-legacy forever.
        $upstreamDefault = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'devref1234567890');
        $upstreamDefault->setIsDefaultBranch(true);
        $upstreamLegacy = $this->buildCompletePackage('test/pkg', 'dev-legacy', 'dev-legacy', 'legacyref12345678');
        $upstreamLegacy->setAbandoned('some/replacement');

        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstreamDefault, $upstreamLegacy]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertFalse($package->isAbandoned(), 'only the default branch composer.json may abandon a package');
        self::assertFalse($package->isDumpRequested(), 'nothing dumpable changed, so the crawl must not re-stale the metadata');
        self::assertEquals(
            $legacyUpdatedAt,
            $em->getRepository(Version::class)->find($legacyId)?->getUpdatedAt(),
            'the non-default branch must not be rebuilt, which would bump published-time and force a real CDN write'
        );
    }

    public function testAReplacementThatNeedsSanitizingStillConverges(): void
    {
        $em = self::getEM();
        $existing = $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        $existing->setIsDefaultBranch(true);
        $em->persist($existing);
        $versionId = $existing->getId();
        $this->markPackageAsDumped();

        // the control char and tags are stripped on the way into the DB, so comparing the stored value against
        // the raw upstream one could never agree — the trigger has to normalize before comparing
        $upstream = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'devref1234567890');
        $upstream->setIsDefaultBranch(true);
        $upstream->setAbandoned("<fg=red>new/replace\x08ment</>");
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertSame('new/replacement', $package->getReplacementPackage());

        $updatedAtAfterFirstCrawl = $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt();
        self::assertNotNull($updatedAtAfterFirstCrawl);

        // second crawl against the very same upstream must now be a no-op
        $package->setDumpedAtV2(new \DateTimeImmutable('+1 minute'));
        $em->flush();

        $repo2 = $this->createStub(VcsRepository::class);
        $repo2->method('getPackages')->willReturn([$upstream]);
        $repo2->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repo2);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertFalse($package->isDumpRequested(), 'a sanitized replacement must converge like any other');
        self::assertEquals(
            $updatedAtAfterFirstCrawl,
            $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt(),
            'the version must not be rebuilt again on an unchanged crawl'
        );
    }

    public function testAnOverlongReplacementIsCappedAndStillConverges(): void
    {
        $em = self::getEM();
        $existing = $this->seedVersion($this->package, 'dev-main', 'devref1234567890');
        $existing->setIsDefaultBranch(true);
        $em->persist($existing);
        $versionId = $existing->getId();
        $this->markPackageAsDumped();

        // replacementPackage is a 255 char column, so an over-long value has to be capped before it is
        // stored or the flush fails under strict mode — and truncating it in the DB instead would leave
        // stored and declared forever unequal, rebuilding the version on every crawl
        $overlong = 'new/'.str_repeat('a', 300);
        $upstream = $this->buildCompletePackage('test/pkg', 'dev-main', 'dev-main', 'devref1234567890');
        $upstream->setIsDefaultBranch(true);
        $upstream->setAbandoned($overlong);
        $this->repositoryMock = $this->createStub(VcsRepository::class);
        $this->repositoryMock->method('getPackages')->willReturn([$upstream]);
        $this->repositoryMock->method('getDriver')->willReturn($this->stableDriver());

        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $this->package, $this->repositoryMock);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertSame(mb_substr($overlong, 0, 255), $package->getReplacementPackage());

        $updatedAtAfterFirstCrawl = $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt();
        self::assertNotNull($updatedAtAfterFirstCrawl);

        // second crawl against the very same upstream must now be a no-op
        $package->setDumpedAtV2(new \DateTimeImmutable('+1 minute'));
        $em->flush();

        $repo2 = $this->createStub(VcsRepository::class);
        $repo2->method('getPackages')->willReturn([$upstream]);
        $repo2->method('getDriver')->willReturn($this->stableDriver());
        $this->updater->update($this->ioMock, $this->config, $this->httpDownloader, $package, $repo2);

        $em->clear();
        $package = $em->getRepository(Package::class)->find($this->package->getId());
        self::assertNotNull($package);
        self::assertFalse($package->isDumpRequested(), 'a capped replacement must converge like any other');
        self::assertEquals(
            $updatedAtAfterFirstCrawl,
            $em->getRepository(Version::class)->find($versionId)?->getUpdatedAt(),
            'the version must not be rebuilt again on an unchanged crawl'
        );
    }

    /**
     * Puts the package in a "freshly dumped, nothing pending" state, i.e. isDumpRequested() === false.
     */
    private function markPackageAsDumped(): void
    {
        $this->package->setDumpedAtV2(new \DateTimeImmutable());
        $this->store($this->package);
    }

    private function stableDriver(): VcsDriverInterface&Stub
    {
        $driver = $this->createStub(GitDriver::class);
        $driver->method('getRootIdentifier')->willReturn('master');
        $driver->method('getComposerInformation')->willReturn([]);

        return $driver;
    }

    private function seedVersion(Package $package, string $prettyVersion, string $sourceRef): Version
    {
        $v = self::createVersion($package, $prettyVersion, source: ['type' => 'git', 'url' => 'https://example.com/test/pkg', 'reference' => $sourceRef]);
        // the Updater detaches the versions it flushes, which only works while the package's collection is
        // unloaded as in a real crawl; a detached version left in it fails the final flush
        $package->getVersions()->removeElement($v);
        $this->store($v);

        return $v;
    }

    private function buildCompletePackage(string $name, string $prettyVersion, string $normalizedVersion, string $sourceRef): CompletePackage
    {
        $p = new CompletePackage($name, $normalizedVersion, $prettyVersion);
        $p->setSourceType('git');
        $p->setSourceUrl('https://example.com/'.$name);
        $p->setSourceReference($sourceRef);

        return $p;
    }

    private function rebuildUpdater(PackageManager $packageManager, ?ProviderManager $providerManager = null, ?VersionIdCache $versionIdCache = null, ?Scheduler $scheduler = null, ?GitHubRepositorySecurityAdvisoriesSource $repositoryAdvisoriesSource = null, ?RemoteIdMismatchResolver $remoteIdMismatchResolver = null, ?MailerInterface $mailer = null): void
    {
        $registry = static::getContainer()->get(ManagerRegistry::class);
        $providerManagerMock = $providerManager ?? $this->createStub(ProviderManager::class);
        $versionIdCache ??= $this->createStub(VersionIdCache::class);
        $mailerMock = $mailer ?? $this->createStub(MailerInterface::class);
        $routerMock = $this->createStub(UrlGeneratorInterface::class);
        $eventDispatcherMock = $this->createStub(EventDispatcher::class);

        $this->updater = new Updater($registry, $providerManagerMock, $versionIdCache, $mailerMock, 'foo@example.org', $routerMock, $eventDispatcherMock, $packageManager, new NullLogger(), $scheduler ?? $this->createStub(Scheduler::class), $repositoryAdvisoriesSource ?? $this->createStub(GitHubRepositorySecurityAdvisoriesSource::class), $remoteIdMismatchResolver ?? $this->createStub(RemoteIdMismatchResolver::class));
    }

    private function countAudits(AuditLogEventType $type): int
    {
        return \count(self::getEM()->getRepository(AuditRecord::class)->findBy([
            'type' => $type->value,
            'packageId' => $this->package->getId(),
        ]));
    }
}
