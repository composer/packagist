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

namespace App\Tests;

use App\Entity\Job;
use App\Entity\SecurityAdvisory;
use App\Entity\SecurityAdvisoryRepository;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\Model\PackageManager;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\RemoteSecurityAdvisoryCollection;
use App\SecurityAdvisory\SecurityAdvisoryResolver;
use App\SecurityAdvisory\SecurityAdvisorySourceInterface;
use App\Service\Locker;
use App\Service\SecurityAdvisoryWorker;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Psr\Log\NullLogger;
use Seld\Signal\SignalHandler;

class SecurityAdvisoryWorkerTest extends TestCase
{
    private SecurityAdvisoryWorker $worker;
    private SecurityAdvisorySourceInterface&MockObject $source;
    private EntityManager&MockObject $em;
    private SecurityAdvisoryRepository&MockObject $securityAdvisoryRepository;
    private EntityRepository&MockObject $packageRepository;

    protected function setUp(): void
    {
        $this->source = $this->createMock(SecurityAdvisorySourceInterface::class);
        $locker = $this->createStub(Locker::class);
        $doctrine = $this->createStub(ManagerRegistry::class);
        $redis = $this->createStub(Client::class);
        $this->worker = new SecurityAdvisoryWorker($locker, new NullLogger(), $doctrine, ['test' => $this->source], new SecurityAdvisoryResolver(), new SecurityAdvisoryUpdateListener($doctrine, $redis), $this->createStub(GitHubRepositorySecurityAdvisoriesSource::class), $this->createStub(PackageManager::class));

        $this->em = $this->createMock(EntityManager::class);

        $doctrine
            ->method('getManager')
            ->willReturn($this->em);

        $this->em
            ->method('getConnection')
            ->willReturn($this->createStub(Connection::class));

        $locker
            ->method('lockSecurityAdvisory')
            ->willReturn(true);

        $this->securityAdvisoryRepository = $this->createMock(SecurityAdvisoryRepository::class);

        $doctrine
            ->method('getRepository')
            ->willReturnMap([
                [SecurityAdvisory::class, null, $this->securityAdvisoryRepository],
            ]);
    }

    public function testProcess(): void
    {
        $advisory1Existing = $this->createRemoteAdvisory('package/existing', 'remote-id-1');
        $advisory2New = $this->createRemoteAdvisory('package/new', 'remote-id-2');
        $advisories = [
            $advisory1Existing,
            $advisory2New,
        ];

        $existingAdvisory1 = new SecurityAdvisory($advisory1Existing, 'test');
        $existingAdvisory2ToBeDeleted = new SecurityAdvisory($this->createRemoteAdvisory('vendor/delete', 'to-be-deleted'), 'test');

        $this->source
            ->expects($this->once())
            ->method('getAdvisories')
            ->willReturn(new RemoteSecurityAdvisoryCollection($advisories));

        $this->em
            ->expects($this->once())
            ->method('persist');

        $this->em
            ->expects($this->once())
            ->method('remove')
            ->with($this->equalTo($existingAdvisory2ToBeDeleted));

        $this->securityAdvisoryRepository
            ->expects($this->once())
            ->method('getPackageAdvisoriesWithSources')
            ->with($this->equalTo(['package/existing', 'package/new']))
            ->willReturn([$existingAdvisory1->getPackagistAdvisoryId() => $existingAdvisory1, $existingAdvisory2ToBeDeleted->getPackagistAdvisoryId() => $existingAdvisory2ToBeDeleted]);

        $job = new Job('job', 'security:advisory', ['source' => 'test']);
        $job->setPackageId(42);
        $this->worker->process($job, SignalHandler::create());
    }

    public function testProcessRemovesWithdrawnAdvisoryBeforeResolve(): void
    {
        $newRemote = $this->createRemoteAdvisory('package/new', 'new-id');
        $withdrawnExisting = new SecurityAdvisory($this->createRemoteAdvisory('package/withdrawn', 'withdrawn-id'), 'test');

        $collection = new RemoteSecurityAdvisoryCollection([$newRemote], ['package/withdrawn' => ['withdrawn-id' => true]]);

        $this->source
            ->expects($this->once())
            ->method('getAdvisories')
            ->willReturn($collection);

        $this->securityAdvisoryRepository
            ->expects($this->once())
            ->method('getPackageAdvisoriesWithSources')
            ->willReturn([$withdrawnExisting->getPackagistAdvisoryId() => $withdrawnExisting]);

        $calls = [];
        $this->em
            ->method('remove')
            ->willReturnCallback(static function (object $entity) use (&$calls): void {
                $calls[] = $entity instanceof SecurityAdvisory ? 'remove:advisory' : 'remove:source';
            });
        $this->em
            ->method('persist')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'persist';
            });
        $this->em
            ->expects($this->exactly(4))
            ->method('flush')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'flush';
            });

        $job = new Job('job', 'security:advisory', ['source' => 'test']);
        $job->setPackageId(42);
        $this->worker->process($job, SignalHandler::create());

        // The withdrawn advisory is removed and flushed on its own before the new advisory is
        // persisted, freeing any (packageName, cve) unique key for reuse. Its source rows are
        // removed by orphanRemoval. Released sources, then updates made by resolve() are flushed
        // before the new advisory is persisted, as Doctrine would otherwise insert it first.
        $this->assertSame(['remove:advisory', 'flush', 'flush', 'flush', 'persist', 'flush'], $calls);
    }

    public function testProcessNoAdvisories(): void
    {
        $this->source
            ->expects($this->once())
            ->method('getAdvisories')
            ->willReturn(new RemoteSecurityAdvisoryCollection([]));

        $this->em
            ->expects($this->never())
            ->method('persist');

        $this->securityAdvisoryRepository
            ->expects($this->once())
            ->method('getPackageAdvisoriesWithSources')
            ->with($this->equalTo([]))
            ->willReturn([]);

        $job = new Job('job', 'security:advisory', ['source' => 'test']);
        $job->setPackageId(42);
        $this->worker->process($job, SignalHandler::create());
    }

    public function testProcessAdvisoryFailed(): void
    {
        $this->source
            ->expects($this->once())
            ->method('getAdvisories')
            ->willReturn(null);

        $this->em
            ->expects($this->never())
            ->method('flush');

        $this->securityAdvisoryRepository
            ->expects($this->never())
            ->method('findBy');

        $job = new Job('job', 'security:advisory', ['source' => 'test']);
        $job->setPackageId(42);
        $this->worker->process($job, SignalHandler::create());
    }

    private function createRemoteAdvisory(string $packageName, string $remoteId): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $remoteId,
            'Advisory'.$packageName,
            $packageName,
            '^1.0',
            'https://example/'.$packageName,
            null,
            new \DateTimeImmutable(),
            null,
            [],
            'test',
            null,
        );
    }
}
