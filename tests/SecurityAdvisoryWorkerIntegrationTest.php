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
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SecurityAdvisory;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\RemoteSecurityAdvisoryCollection;
use App\SecurityAdvisory\SecurityAdvisoryResolver;
use App\SecurityAdvisory\SecurityAdvisorySourceInterface;
use App\Service\Locker;
use App\Service\SecurityAdvisoryWorker;
use Composer\IO\ConsoleIO;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client;
use Psr\Log\NullLogger;
use Seld\Signal\SignalHandler;

class SecurityAdvisoryWorkerIntegrationTest extends IntegrationTestCase
{
    /**
     * Exercises the real unique constraint on (packageName, cve): a withdrawn advisory holds a CVE
     * that the source reassigns to another advisory in the same run. The worker must delete the
     * withdrawn advisory (and flush) before resolve() updates the survivor, otherwise Doctrine
     * commits the UPDATE before the DELETE and the package_name_cve_idx constraint is violated.
     */
    public function testWithdrawnAdvisoryRemovalFreesCveForReassignment(): void
    {
        $withdrawn = new SecurityAdvisory($this->remoteAdvisory('GHSA-old-0000-0000', 'acme/package', 'CVE-2024-10001'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $survivor = new SecurityAdvisory($this->remoteAdvisory('GHSA-new-1111-1111', 'acme/package', 'CVE-2024-20002'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($withdrawn, $survivor);

        // GHSA-old is withdrawn at the source; the survivor (GHSA-new) now carries the freed CVE.
        $collection = new RemoteSecurityAdvisoryCollection(
            [$this->remoteAdvisory('GHSA-new-1111-1111', 'acme/package', 'CVE-2024-10001')],
            ['acme/package' => ['GHSA-old-0000-0000' => true]],
        );

        $this->runWorkerWithSource($collection);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame('GHSA-new-1111-1111', $advisories[0]->getRemoteId());
        $this->assertSame('CVE-2024-10001', $advisories[0]->getCve());
    }

    public function testPureOrphanWithdrawnAdvisoryIsRemoved(): void
    {
        $withdrawn = new SecurityAdvisory($this->remoteAdvisory('GHSA-orphan-0000', 'acme/orphan', 'CVE-2024-30003'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($withdrawn);

        // The source reports the advisory only as withdrawn, with no live advisory for the package.
        $collection = new RemoteSecurityAdvisoryCollection([], ['acme/orphan' => ['GHSA-orphan-0000' => true]]);

        $this->runWorkerWithSource($collection);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/orphan');

        $this->assertSame([], $advisories);
    }

    public function testRepositoryFetchImportsAdvisoriesForThePackagesItNames(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $forms = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/2');
        $renamed = self::createPackage('acme-old/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main, $forms, $renamed);

        $source = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $vendors = $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/acme', null, $source),
        ]));

        // packages built from the same repository vouch for their vendor
        $this->assertSame(['acme', 'acme-old'], $vendors);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame('GHSA-0001', $advisories[0]->getRemoteId());
        $this->assertSame($source, $advisories[0]->getSource());

        // the GHSA id resolves for advisories that only came from the repository
        $this->assertCount(1, $this->getEM()->getRepository(SecurityAdvisory::class)->findByGitHubAdvisoryId('GHSA-0001'));

        // every package of the repository records the fetched change, so their next update does not fetch again
        $packages = $this->getEM()->getRepository(Package::class);
        $this->assertSame('GHSA-latest@2026-12-01T00:00:00Z', $packages->find($main->getId())?->getRepositoryAdvisoriesChangeKey());
        $this->assertSame('GHSA-latest@2026-12-01T00:00:00Z', $packages->find($renamed->getId())?->getRepositoryAdvisoriesChangeKey());
        $this->assertNull($packages->find($forms->getId())?->getRepositoryAdvisoriesChangeKey());
    }

    public function testOnlyUnfrozenPackagesOfTheSameRepositoryIdVouchForTheirVendor(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $frozen = self::createPackage('frozen/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $frozen->freeze(PackageFreezeReason::RemoteIdMismatch);
        // same URL but another repository id, e.g. a repository recreated under a deleted one's name
        $otherRepository = self::createPackage('other/acme', 'https://github.com/acme/monorepo', 'github.com/2');
        $this->store($main, $frozen, $otherRepository);

        $this->assertSame(['acme'], $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([])));
    }

    public function testRepositoryFetchSkipsFrozenPackagesAndUnknownRepositoryIds(): void
    {
        $frozen = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $frozen->freeze(PackageFreezeReason::RemoteIdMismatch);
        $uncrawled = self::createPackage('acme/forms', 'https://github.com/acme/forms');
        $this->store($frozen, $uncrawled);

        $this->runRepositoryWorker($frozen, null, Job::STATUS_COMPLETED, expectFetch: false);
        $this->runRepositoryWorker($uncrawled, null, Job::STATUS_COMPLETED, expectFetch: false);
    }

    public function testRepositoryFetchRemovesWithdrawnAdvisoriesAndDroppedPackages(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main);

        $source = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/actions', null, $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/mailer', null, $source),
        ]));
        // GHSA-0001 is withdrawn, and GHSA-0002 no longer names acme/mailer
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0002', 'acme/actions', null, $source),
        ]), withdrawnIds: ['GHSA-0001']);

        $this->getEM()->clear();
        $repo = $this->getEM()->getRepository(SecurityAdvisory::class);
        $this->assertSame([], $repo->findByPackageName('acme/forms'));
        $this->assertSame([], $repo->findByPackageName('acme/mailer'));
        $this->assertCount(1, $repo->findByPackageName('acme/actions'));

        // withdrawing the last advisory leaves no published one, which must still clean up
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([]), withdrawnIds: ['GHSA-0002']);

        $this->getEM()->clear();
        $this->assertSame([], $repo->findByPackageName('acme/actions'));
    }

    public function testRepositoryFetchLeavesAdvisoriesItDoesNotListAlone(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $forms = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/2');
        $this->store($main, $forms);

        $source = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $source),
        ]));

        // the split repository publishes its own advisory for the same package
        $this->runRepositoryWorker($forms, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0009', 'acme/forms', null, $source),
        ]));
        // and the monorepo's next fetch does not see it
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $source),
        ]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms');
        $ids = array_map(static fn (SecurityAdvisory $advisory) => $advisory->getRemoteId(), $advisories);
        sort($ids);
        $this->assertSame(['GHSA-0001', 'GHSA-0009'], $ids);
    }

    public function testFailedRepositoryFetchKeepsTheAdvisories(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main);

        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME),
        ]));
        $this->getEM()->getConnection()->executeStatement('UPDATE package SET repositoryAdvisoriesChangeKey = NULL');
        $this->runRepositoryWorker($main, null, Job::STATUS_ERRORED);

        $this->getEM()->clear();
        $this->assertCount(1, $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms'));
        // so the next update tries again
        $this->assertNull($this->getEM()->getRepository(Package::class)->find($main->getId())?->getRepositoryAdvisoriesChangeKey());
    }

    public function testRepositoryAndGlobalCopiesOfAnAdvisoryAreMerged(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main);
        $repositorySource = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;

        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $repositorySource),
        ]));

        // the global database lists it days later, by then with a CVE
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001'),
        ]));

        $this->getEM()->clear();
        $repo = $this->getEM()->getRepository(SecurityAdvisory::class);
        $advisories = $repo->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        // the maintainers' copy stays authoritative, so they can correct it on GitHub, but gains the CVE
        $this->assertSame($repositorySource, $advisories[0]->getSource());
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());

        // nor does the next fetch of the repository copy, which still has no CVE, drop it
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, $repositorySource),
        ]));
        $this->getEM()->clear();
        $advisories = $repo->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
        $this->assertNotNull($advisories[0]->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME));

        // the repository withdraws it: the global copy remains and takes over
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([]), withdrawnIds: ['GHSA-0001']);
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001'),
        ]));

        $this->getEM()->clear();
        $advisories = $repo->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame(GitHubSecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
    }

    public function testTheRepositoryCopyKeepsTheCveOfTheGlobalCopy(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main);

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001'),
        ]));
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME),
        ]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
    }

    /**
     * @param list<string> $withdrawnIds GHSA ids the repository lists as withdrawn
     *
     * @return list<string> the vendors the source was allowed to import advisories for
     */
    private function runRepositoryWorker(Package $package, ?RemoteSecurityAdvisoryCollection $collection, string $expectedStatus = Job::STATUS_COMPLETED, bool $expectFetch = true, array $withdrawnIds = []): array
    {
        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        \assert($doctrine instanceof ManagerRegistry);

        $allowedVendors = [];
        $repositorySource = $this->createMock(GitHubRepositorySecurityAdvisoriesSource::class);
        $repositorySource->expects($expectFetch ? $this->once() : $this->never())->method('getAdvisories')->willReturnCallback(static function (string $repository, array $vendors) use ($collection, $withdrawnIds, &$allowedVendors) {
            $allowedVendors = $vendors;
            if (null === $collection) {
                return null;
            }

            $listedIds = $withdrawnIds;
            foreach ($collection->getPackageNames() as $packageName) {
                foreach ($collection->getAdvisoriesForPackageName($packageName) as $advisory) {
                    $listedIds[] = $advisory->id;
                }
            }

            return ['advisories' => $collection, 'changeKey' => 'GHSA-latest@2026-12-01T00:00:00Z', 'listedIds' => array_values(array_unique($listedIds))];
        });

        $worker = new SecurityAdvisoryWorker(
            new Locker($doctrine),
            new NullLogger(),
            $doctrine,
            [],
            new SecurityAdvisoryResolver(),
            new SecurityAdvisoryUpdateListener($doctrine, $this->createStub(Client::class)),
            $repositorySource,
        );

        $job = new Job('repository-advisory-job', 'security:repository-advisory', ['id' => $package->getId()]);
        $result = $worker->process($job, SignalHandler::create());

        $this->assertSame($expectedStatus, $result['status']);
        sort($allowedVendors);

        return $allowedVendors;
    }

    private function runWorkerWithSource(RemoteSecurityAdvisoryCollection $collection): void
    {
        $doctrine = static::getContainer()->get(ManagerRegistry::class);
        \assert($doctrine instanceof ManagerRegistry);

        $source = new class($collection) implements SecurityAdvisorySourceInterface {
            public function __construct(private readonly RemoteSecurityAdvisoryCollection $collection)
            {
            }

            public function getAdvisories(ConsoleIO $io): ?RemoteSecurityAdvisoryCollection
            {
                return $this->collection;
            }
        };

        $worker = new SecurityAdvisoryWorker(
            new Locker($doctrine),
            new NullLogger(),
            $doctrine,
            [GitHubSecurityAdvisoriesSource::SOURCE_NAME => $source],
            new SecurityAdvisoryResolver(),
            new SecurityAdvisoryUpdateListener($doctrine, $this->createStub(Client::class)),
            $this->createStub(GitHubRepositorySecurityAdvisoriesSource::class),
        );

        $job = new Job('advisory-job', 'security:advisory', ['source' => GitHubSecurityAdvisoriesSource::SOURCE_NAME]);
        $result = $worker->process($job, SignalHandler::create());

        $this->assertSame(Job::STATUS_COMPLETED, $result['status']);
    }

    private function remoteAdvisory(string $remoteId, string $packageName, ?string $cve, string $source = GitHubSecurityAdvisoriesSource::SOURCE_NAME): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $remoteId,
            'Advisory '.($cve ?? $remoteId),
            $packageName,
            '^1.0',
            'https://example.org/'.$remoteId,
            $cve,
            new \DateTimeImmutable('2024-01-01 00:00:00'),
            null,
            [],
            $source,
            null,
        );
    }
}
