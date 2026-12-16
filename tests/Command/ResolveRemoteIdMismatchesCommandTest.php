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

namespace App\Tests\Command;

use App\Command\ResolveRemoteIdMismatchesCommand;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Model\DownloadManager;
use App\Model\PackageManager;
use App\Package\RemoteIdMismatchResolver;
use App\Service\FallbackGitHubAuthProvider;
use App\Tests\IntegrationTestCase;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ResolveRemoteIdMismatchesCommandTest extends IntegrationTestCase
{
    private CommandTester $commandTester;

    protected function setUp(): void
    {
        parent::setUp();

        $repositories = [
            // recreated after the known repository was deleted
            'repos/test/recreated' => ['id' => 2, 'owner' => ['id' => 20]],
            'repositories/1' => null,
            // the known repository moved away, someone else now holds the URL
            'repos/test/taken' => ['id' => 4, 'owner' => ['id' => 40]],
            'repositories/3' => ['id' => 3, 'full_name' => 'moved/taken', 'owner' => ['id' => 30]],
            'repos/test/gone' => null,
        ];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use ($repositories): MockResponse {
            $path = substr($url, \strlen('https://api.github.com/'));
            if (!\array_key_exists($path, $repositories)) {
                throw new \LogicException('Unexpected request to '.$url);
            }

            return null === $repositories[$path] ? new MockResponse('', ['http_code' => 404]) : new MockResponse(json_encode($repositories[$path]));
        });

        $downloadManager = $this->createStub(DownloadManager::class);
        $downloadManager->method('getPackagesDownloads')->willReturn([]);
        $resolver = new RemoteIdMismatchResolver($httpClient, $this->createStub(FallbackGitHubAuthProvider::class), $downloadManager, new MockClock('2026-12-10 12:00:00 UTC'), new NullLogger());

        $this->commandTester = new CommandTester(new ResolveRemoteIdMismatchesCommand(
            self::getContainer()->get(ManagerRegistry::class),
            self::getContainer()->get(PackageManager::class),
            $resolver,
            $downloadManager,
        ));

        foreach ([['test/recreated', 'github.com/1'], ['test/taken', 'github.com/3'], ['test/gone', 'github.com/5']] as [$name, $remoteId]) {
            $package = self::createPackage($name, 'https://github.com/'.$name, $remoteId);
            $package->freeze(PackageFreezeReason::RemoteIdMismatch);
            $this->store($package);
        }
        $gitLab = self::createPackage('test/gitlab', 'https://gitlab.com/test/gitlab', 'gitlab.com/7');
        $gitLab->freeze(PackageFreezeReason::RemoteIdMismatch);
        $this->store($gitLab);
        $other = self::createPackage('test/spam', 'https://github.com/test/spam', 'github.com/6');
        $other->freeze(PackageFreezeReason::Spam);
        $this->store($other);
    }

    public function testDryRunListsVerdictsWithoutUnfreezing(): void
    {
        $this->commandTester->execute([]);
        $this->commandTester->assertCommandIsSuccessful();

        $output = $this->commandTester->getDisplay();
        self::assertMatchesRegularExpression('{test/recreated .* grace_period \(adopt\)}', $output);
        self::assertMatchesRegularExpression('{test/taken .* other_owner .* now lives at moved/taken}', $output);
        self::assertMatchesRegularExpression('{test/gone .* unsupported .* No GitHub repository found}', $output);
        self::assertMatchesRegularExpression('{test/gitlab .* unsupported .* Only GitHub repositories can be reviewed}', $output);
        self::assertStringNotContainsString('test/spam', $output);

        self::getEM()->clear();
        self::assertSame(PackageFreezeReason::RemoteIdMismatch, $this->findPackage('test/recreated')->getFreezeReason());
    }

    public function testApplyUnfreezesAdoptedPackagesWithTheirNewId(): void
    {
        $this->commandTester->execute(['--apply' => true]);
        $this->commandTester->assertCommandIsSuccessful();

        self::getEM()->clear();
        $recreated = $this->findPackage('test/recreated');
        self::assertFalse($recreated->isFrozen());
        self::assertSame('github.com/2', $recreated->getRemoteId());

        foreach (['test/taken' => 'github.com/3', 'test/gone' => 'github.com/5', 'test/gitlab' => 'gitlab.com/7'] as $name => $remoteId) {
            $package = $this->findPackage($name);
            self::assertSame(PackageFreezeReason::RemoteIdMismatch, $package->getFreezeReason(), $name);
            self::assertSame($remoteId, $package->getRemoteId(), $name);
        }
    }

    private function findPackage(string $name): Package
    {
        $package = self::getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
        self::assertNotNull($package);

        return $package;
    }
}
