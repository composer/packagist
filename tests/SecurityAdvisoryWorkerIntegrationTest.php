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

use App\Entity\AuditRecord;
use App\Entity\Job;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SecurityAdvisory;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\Log\AuditLogEventType;
use App\Model\PackageManager;
use App\Model\ProviderManager;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\RemoteSecurityAdvisoryCollection;
use App\SecurityAdvisory\SecurityAdvisoryResolver;
use App\SecurityAdvisory\SecurityAdvisorySourceInterface;
use App\Service\FallbackGitHubAuthProvider;
use App\Service\Locker;
use App\Service\SecurityAdvisoryWorker;
use Composer\IO\ConsoleIO;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\NullLogger;
use Seld\Signal\SignalHandler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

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

    public function testCveCorrectedToOneHeldByAnotherSourceMergesAdvisories(): void
    {
        $holder = new SecurityAdvisory($this->remoteAdvisory('acme/package/CVE-2024-10001.yaml', 'acme/package', 'CVE-2024-10001', source: FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $duplicate = new SecurityAdvisory($this->remoteAdvisory('GHSA-dup-0000-0000', 'acme/package', 'CVE-2024-20002'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($holder, $duplicate);
        $duplicateAdvisoryId = $duplicate->getPackagistAdvisoryId();

        // GitHub corrects the CVE of GHSA-dup to the one the FriendsOfPHP advisory already holds.
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->remoteAdvisory('GHSA-dup-0000-0000', 'acme/package', 'CVE-2024-10001')]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame($holder->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame('CVE-2024-10001', $advisories[0]->getCve());
        $this->assertSame('GHSA-dup-0000-0000', $advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertSame('acme/package/CVE-2024-10001.yaml', $advisories[0]->getSourceRemoteId(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertMergeAudited($duplicateAdvisoryId, $holder->getPackagistAdvisoryId());
    }

    /**
     * Doctrine runs inserts before updates in one flush, so the new advisory must not take the
     * CVE before the UPDATE that frees it reaches the database.
     */
    public function testCveFreedByUpdateCanBeTakenByNewAdvisory(): void
    {
        $existing = new SecurityAdvisory($this->remoteAdvisory('GHSA-aaaa-aaaa-aaaa', 'acme/package', 'CVE-2024-50001'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($existing);
        $existingId = $existing->getPackagistAdvisoryId();

        $collection = new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-aaaa-aaaa-aaaa', 'acme/package', 'CVE-2024-50009'),
            $this->remoteAdvisory('GHSA-bbbb-bbbb-bbbb', 'acme/package', 'CVE-2024-50001'),
        ]);

        $this->runWorkerWithSource($collection);

        $this->getEM()->clear();
        $cves = $this->cvesByRemoteId('acme/package');
        $this->assertSame(['GHSA-aaaa-aaaa-aaaa' => 'CVE-2024-50009', 'GHSA-bbbb-bbbb-bbbb' => 'CVE-2024-50001'], $cves);
        $this->assertSame($existingId, $this->getEM()->getRepository(SecurityAdvisory::class)->findOneBy(['remoteId' => 'GHSA-aaaa-aaaa-aaaa'])?->getPackagistAdvisoryId());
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

    public function testFriendsOfPhpGhsaMergesSeparateGitHubAdvisory(): void
    {
        $github = new SecurityAdvisory($this->remoteAdvisory('GHSA-h58v-c6rf-g9f7', 'acme/package', 'CVE-2024-40004', ['GHSA-h58v-c6rf-g9f7', 'CVE-2024-40004']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($github);
        // Stored separately as the FriendsOfPHP file did not have the CVE assigned yet
        $fop = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, null), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($fop);
        $githubAdvisoryId = $github->getPackagistAdvisoryId();
        $fopAdvisoryId = $fop->getPackagistAdvisoryId();

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->friendsOfPhpAdvisory('CVE-2024-40004', 'GHSA-h58v-c6rf-g9f7')]), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame($githubAdvisoryId, $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('acme/package/2024-01-01.yaml', $advisories[0]->getRemoteId());
        $this->assertSame('FriendsOfPHP title', $advisories[0]->getTitle());
        $this->assertSame('CVE-2024-40004', $advisories[0]->getCve());
        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertSame(['CVE-2024-40004', 'GHSA-h58v-c6rf-g9f7'], $advisories[0]->findSecurityAdvisorySource(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME)?->getAliases());
        $this->assertMergeAudited($fopAdvisoryId, $githubAdvisoryId);
    }

    public function testGitHubRunLinksNewAdvisoryToFriendsOfPhpGhsa(): void
    {
        $fop = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, 'GHSA-h58v-c6rf-g9f7'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($fop);

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->remoteAdvisory('GHSA-h58v-c6rf-g9f7', 'acme/package', 'CVE-2024-50005', ['GHSA-h58v-c6rf-g9f7', 'CVE-2024-50005'])]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame($fop->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
    }

    public function testGitHubRunMergesIntoOlderFriendsOfPhpAdvisory(): void
    {
        $fop = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, 'GHSA-h58v-c6rf-g9f7'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($fop);
        $github = new SecurityAdvisory($this->remoteAdvisory('GHSA-h58v-c6rf-g9f7', 'acme/package', 'CVE-2024-60006', ['GHSA-h58v-c6rf-g9f7', 'CVE-2024-60006']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($github);

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->remoteAdvisory('GHSA-h58v-c6rf-g9f7', 'acme/package', 'CVE-2024-60006', ['GHSA-h58v-c6rf-g9f7', 'CVE-2024-60006'])]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame($fop->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('FriendsOfPHP title', $advisories[0]->getTitle());
        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
    }

    public function testFriendsOfPhpCveMergesSeparateGitHubAdvisory(): void
    {
        $github = new SecurityAdvisory($this->remoteAdvisory('GHSA-h58v-c6rf-g9f7', 'acme/package', 'CVE-2024-80008', ['GHSA-h58v-c6rf-g9f7', 'CVE-2024-80008']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($github);
        $fop = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, null), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($fop);

        // Only the CVE gets added to the FriendsOfPHP file, no ghsa
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->friendsOfPhpAdvisory('CVE-2024-80008', null)]), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertSame($github->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame('CVE-2024-80008', $advisories[0]->getCve());
        $this->assertSame('acme/package/2024-01-01.yaml', $advisories[0]->getSourceRemoteId(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
    }

    public function testSourceMissingFromImportIsDeleted(): void
    {
        $combined = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, 'GHSA-h58v-c6rf-g9f7'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $combined->addSource('GHSA-h58v-c6rf-g9f7', GitHubSecurityAdvisoriesSource::SOURCE_NAME, null, ['GHSA-h58v-c6rf-g9f7']);
        $this->store($combined);

        // GitHub no longer reports the advisory at all (an unrelated one keeps the import non-empty)
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$this->remoteAdvisory('GHSA-f7wm-x4gw-6m23', 'acme/other', 'CVE-2024-90009')]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertNull($advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertNotNull($advisories[0]->getSourceRemoteId(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
    }

    public function testWithdrawnSourceIsDeletedFromCombinedAdvisory(): void
    {
        $combined = new SecurityAdvisory($this->friendsOfPhpAdvisory(null, 'GHSA-h58v-c6rf-g9f7'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $combined->addSource('GHSA-h58v-c6rf-g9f7', GitHubSecurityAdvisoriesSource::SOURCE_NAME, null, ['GHSA-h58v-c6rf-g9f7']);
        $this->store($combined);

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([], ['acme/package' => ['GHSA-h58v-c6rf-g9f7' => true]]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');

        $this->assertCount(1, $advisories);
        $this->assertNull($advisories[0]->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertNotNull($advisories[0]->getSourceRemoteId(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
    }

    private function assertMergeAudited(string $advisoryId, string $mergedInto): void
    {
        $audit = $this->getEM()->getConnection()->fetchAllAssociative('SELECT type, attributes FROM audit_log WHERE type IN (?, ?)', [AuditLogEventType::SecurityAdvisoryMerged->value, AuditLogEventType::SecurityAdvisoryWithdrawn->value]);
        $this->assertCount(1, $audit);
        $this->assertSame(AuditLogEventType::SecurityAdvisoryMerged->value, $audit[0]['type']);
        $attributes = json_decode($audit[0]['attributes'], true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame($advisoryId, $attributes['advisoryId']);
        $this->assertSame($mergedInto, $attributes['mergedInto']);
    }

    public function testRepositoryFetchImportsAdvisoriesForThePackagesItNames(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $forms = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/2');
        $renamed = self::createPackage('acme-old/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main, $forms, $renamed);

        $source = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $vendors = $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, source: $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/acme', null, source: $source),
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

    public function testSplitFetchDoesNotMarkAnExcludedVendorAsImported(): void
    {
        $main = self::createPackage('acme/framework', 'https://github.com/acme/framework', 'github.com/42');
        $main->freeze(PackageFreezeReason::Temporary);
        $split = self::createPackage('other/forms', 'https://github.com/other/forms', 'github.com/1');
        $split->setAdvisoryMonorepo('acme/framework', 42);
        $this->store($main, $split);

        $this->assertSame([], $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([])));
        $this->getEM()->clear();
        $packages = $this->getEM()->getRepository(Package::class);
        self::assertNotNull($packages->find($split->getId())->monorepoAdvisoriesChangeKey);
        self::assertNull($packages->find($main->getId())->getRepositoryAdvisoriesChangeKey());
    }

    public function testUnpublishedMonorepoOnlySpeaksForActiveSplitsThatStillPointToIt(): void
    {
        $forms = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1');
        $tables = self::createPackage('other/tables', 'https://github.com/other/tables', 'github.com/2');
        $frozen = self::createPackage('acme/frozen', 'https://github.com/acme/frozen', 'github.com/3');
        $removed = self::createPackage('acme/removed', 'https://github.com/acme/removed', 'github.com/4');
        foreach ([$forms, $tables, $frozen, $removed] as $split) {
            $split->setAdvisoryMonorepo('acme/framework', 42);
        }
        $this->store($forms, $tables, $frozen, $removed);
        $job = new Job('monorepo', 'security:repository-advisory', ['id' => $removed->getId(), 'repositoryId' => 42]);
        $frozen->freeze(PackageFreezeReason::Temporary);
        $this->getEM()->flush();

        $state = 'published';
        $client = new MockHttpClient(static function (string $method, string $url) use (&$state, $removed) {
            self::assertSame(GitHubRepositorySecurityAdvisoriesSource::getListUrl(42), $url);

            // The split that queued the job opts out while the worker is waiting for GitHub.
            if (null !== $removed->advisoryMonorepoId) {
                $removed->setAdvisoryMonorepo(null, null);
                self::getEM()->flush();
            }

            return new MockResponse(json_encode([[
                'ghsa_id' => 'GHSA-aaaa-bbbb-cccc', 'state' => $state,
                'published_at' => '2026-12-01T00:00:00Z', 'updated_at' => '2026-12-01T00:00:00Z',
                'vulnerabilities' => array_map(static fn (string $name) => [
                    'package' => ['ecosystem' => 'composer', 'name' => $name],
                    'vulnerable_version_range' => '<1.2.3',
                ], ['Acme/Forms', 'other/tables', 'acme/frozen', 'acme/removed', 'other/unrelated']),
            ]], \JSON_THROW_ON_ERROR));
        });
        $source = new GitHubRepositorySecurityAdvisoriesSource($client, new NullLogger(), $this->createStub(ProviderManager::class), $this->createStub(FallbackGitHubAuthProvider::class));
        $result = $this->repositoryWorker($source)->process($job, SignalHandler::create());
        self::assertSame(Job::STATUS_COMPLETED, $result['status']);
        $this->getEM()->clear();
        self::assertSame(['acme/forms', 'other/tables'], $this->getEM()->getConnection()->fetchFirstColumn('SELECT packageName FROM security_advisory ORDER BY packageName'));
        $packages = $this->getEM()->getRepository(Package::class);
        $key = $packages->find($forms->getId())->monorepoAdvisoriesChangeKey;
        self::assertNotEmpty($key);
        self::assertSame($key, $packages->find($tables->getId())->monorepoAdvisoriesChangeKey);
        self::assertNull($packages->find($forms->getId())->getRepositoryAdvisoriesChangeKey());
        self::assertNull($packages->find($frozen->getId())->monorepoAdvisoriesChangeKey);

        // Removing support.source is not a withdrawal of a previously published advisory.
        $packages->find($tables->getId())->setAdvisoryMonorepo(null, null);
        $this->getEM()->flush();
        $this->repositoryWorker($source)->process($job, SignalHandler::create());
        self::assertCount(1, $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('other/tables'));

        $state = 'withdrawn';
        $this->repositoryWorker($source)->process($job, SignalHandler::create());
        self::assertSame([], $this->getEM()->getConnection()->fetchFirstColumn('SELECT packageName FROM security_advisory'));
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
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, source: $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/actions', null, source: $source),
            $this->remoteAdvisory('GHSA-0002', 'acme/mailer', null, source: $source),
        ]));
        // GHSA-0001 is withdrawn, and GHSA-0002 no longer names acme/mailer
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0002', 'acme/actions', null, source: $source),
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
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, source: $source),
        ]));

        // the split repository publishes its own advisory for the same package
        $this->runRepositoryWorker($forms, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0009', 'acme/forms', null, source: $source),
        ]));
        // and the monorepo's next fetch does not see it
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, source: $source),
        ]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms');
        $ids = array_map(static fn (SecurityAdvisory $advisory): string => $advisory->getRemoteId(), $advisories);
        sort($ids);
        $this->assertSame(['GHSA-0001', 'GHSA-0009'], $ids);
    }

    public function testFailedRepositoryFetchKeepsTheAdvisories(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $this->store($main);

        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, ['GHSA-0001'], GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME),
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
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, ['GHSA-0001'], $repositorySource),
        ]));

        // the global database lists it days later, by then with a CVE
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001', ['GHSA-0001', 'CVE-2026-0001']),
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
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, ['GHSA-0001'], $repositorySource),
        ]));
        $this->getEM()->clear();
        $advisories = $repo->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
        $this->assertNotNull($advisories[0]->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME));

        // the repository withdraws it: the global copy remains and takes over
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([]), withdrawnIds: ['GHSA-0001']);
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001', ['GHSA-0001', 'CVE-2026-0001']),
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
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001', ['GHSA-0001', 'CVE-2026-0001']),
        ]));
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', null, ['GHSA-0001'], GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME),
        ]));

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms');
        $this->assertCount(1, $advisories);
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
    }

    public function testRepositoryAdvisoryGainingACveHeldByAnotherAdvisoryMergesIntoIt(): void
    {
        $main = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $fop = new SecurityAdvisory($this->friendsOfPhpAdvisory('CVE-2026-0001', null), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($main, $fop);
        $repositorySource = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;

        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/package', null, ['GHSA-0001'], $repositorySource),
        ]));
        $this->getEM()->clear();
        $repo = $this->getEM()->getRepository(SecurityAdvisory::class);
        $repositoryAdvisoryId = null;
        foreach ($repo->findByPackageName('acme/package') as $advisory) {
            if (null !== $advisory->getSourceRemoteId($repositorySource)) {
                $repositoryAdvisoryId = $advisory->getPackagistAdvisoryId();
            }
        }
        $this->assertNotNull($repositoryAdvisoryId, 'the repository advisory is stored separately at first');

        // the repository advisory gets the CVE assigned that FriendsOfPHP already lists
        $this->runRepositoryWorker($main, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/package', 'CVE-2026-0001', ['GHSA-0001', 'CVE-2026-0001'], $repositorySource),
        ]));

        $this->getEM()->clear();
        $advisories = $repo->findByPackageName('acme/package');
        $this->assertCount(1, $advisories);
        $this->assertSame($fop->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame('CVE-2026-0001', $advisories[0]->getCve());
        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisories[0]->getSource());
        $this->assertSame('GHSA-0001', $advisories[0]->getSourceRemoteId($repositorySource));
        $this->assertSame('acme/package/2024-01-01.yaml', $advisories[0]->getSourceRemoteId(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertMergeAudited($repositoryAdvisoryId, $fop->getPackagistAdvisoryId());
    }

    public function testExistingRepositoryPrimarySwitchesOnFriendsOfPhpSync(): void
    {
        $repositorySource = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;
        $friendsOfPhpSource = FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME;
        $repositoryAdvisory = $this->remoteAdvisory('GHSA-0001', 'acme/package', 'CVE-2026-0001', source: $repositorySource);
        $friendsOfPhpAdvisory = $this->friendsOfPhpAdvisory('CVE-2026-0001', null);
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositorySource);
        $advisory->addSource($friendsOfPhpAdvisory->id, $friendsOfPhpSource, null);
        $this->store($advisory);

        // Recreate the stored primary source and remote ID from before the priority order changed
        $em = $this->getEM();
        $em->getConnection()->update('security_advisory', [
            'source' => $repositorySource,
            'remoteId' => $repositoryAdvisory->id,
        ], ['id' => $advisory->getId()]);
        $em->clear();

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$friendsOfPhpAdvisory]), $friendsOfPhpSource);

        $em->clear();
        $advisories = $em->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');
        $this->assertCount(1, $advisories);
        $this->assertSame($advisory->getPackagistAdvisoryId(), $advisories[0]->getPackagistAdvisoryId());
        $this->assertSame($friendsOfPhpSource, $advisories[0]->getSource());
        $this->assertSame($friendsOfPhpAdvisory->id, $advisories[0]->getRemoteId());
        $this->assertSame($friendsOfPhpAdvisory->affectedVersions, $advisories[0]->getAffectedVersions());
    }

    /**
     * The FriendsOfPHP advisory moves to the advisory holding its CVE, which then makes it its main
     * source: the advisory it leaves must give up its (source, remoteId, package) key first.
     */
    public function testSourceMovingToTheCveHolderBecomesItsMainSource(): void
    {
        $friendsOfPhpSource = FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME;
        $githubSource = GitHubSecurityAdvisoriesSource::SOURCE_NAME;
        $holder = new SecurityAdvisory($this->remoteAdvisory('GHSA-0002', 'acme/package', 'CVE-2026-0001'), $githubSource);
        // created after the holder, so Doctrine updates the holder first
        $previous = new SecurityAdvisory($this->remoteAdvisory('acme/package/CVE-2026-0001.yaml', 'acme/package', null, source: $friendsOfPhpSource), $friendsOfPhpSource);
        $previous->addSource('GHSA-0001', $githubSource, null);
        $this->store($holder);
        $this->store($previous);
        $this->getEM()->clear();

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('acme/package/CVE-2026-0001.yaml', 'acme/package', 'CVE-2026-0001', source: $friendsOfPhpSource),
        ]), $friendsOfPhpSource);

        $this->getEM()->clear();
        $repository = $this->getEM()->getRepository(SecurityAdvisory::class);
        $holder = $repository->findOneBy(['packagistAdvisoryId' => $holder->getPackagistAdvisoryId()]);
        $previous = $repository->findOneBy(['packagistAdvisoryId' => $previous->getPackagistAdvisoryId()]);
        $this->assertNotNull($holder);
        $this->assertNotNull($previous);
        $this->assertSame($friendsOfPhpSource, $holder->getSource());
        $this->assertSame('acme/package/CVE-2026-0001.yaml', $holder->getRemoteId());
        $this->assertSame('CVE-2026-0001', $holder->getCve());
        $this->assertSame('GHSA-0002', $holder->getSourceRemoteId($githubSource));
        $this->assertSame($githubSource, $previous->getSource());
        $this->assertSame('GHSA-0001', $previous->getRemoteId());
        $this->assertNull($previous->getSourceRemoteId($friendsOfPhpSource));
    }

    public function testRepositoryAdvisoryForACveAnotherRepositoryHoldsIsSkipped(): void
    {
        $first = self::createPackage('acme/acme', 'https://github.com/acme/monorepo', 'github.com/1');
        $second = self::createPackage('acme/other', 'https://github.com/acme/other', 'github.com/2');
        $this->store($first, $second);
        $repositorySource = GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME;

        $this->runRepositoryWorker($first, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0001', 'acme/forms', 'CVE-2026-0001', ['GHSA-0001', 'CVE-2026-0001'], $repositorySource),
        ]));

        // the second repository publishes the same CVE for the same package, next to an unrelated advisory
        $this->runRepositoryWorker($second, new RemoteSecurityAdvisoryCollection([
            $this->remoteAdvisory('GHSA-0002', 'acme/forms', 'CVE-2026-0001', ['GHSA-0002', 'CVE-2026-0001'], $repositorySource),
            $this->remoteAdvisory('GHSA-0003', 'acme/forms', 'CVE-2026-0003', ['GHSA-0003', 'CVE-2026-0003'], $repositorySource),
        ]));

        $this->getEM()->clear();
        $remoteIds = [];
        foreach ($this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/forms') as $advisory) {
            $remoteIds[$advisory->getCve()] = $advisory->getSourceRemoteId($repositorySource);
        }
        ksort($remoteIds);
        $this->assertSame(['CVE-2026-0001' => 'GHSA-0001', 'CVE-2026-0003' => 'GHSA-0003'], $remoteIds);
    }

    public function testAdvisoryWithBrokenAffectedVersionsIsStoredBlocked(): void
    {
        $package = self::createPackage('acme/package', 'https://example.com/acme/package');
        $this->store($package);

        $packageManager = $this->createMock(PackageManager::class);
        $packageManager->expects($this->once())->method('notifySecurityAdvisoryBlocked')->with(
            $this->callback(static fn (Package $notified): bool => $notified->getName() === 'acme/package'),
            $this->callback(static fn (SecurityAdvisory $advisory): bool => $advisory->getRemoteId() === 'GHSA-aaaa-aaaa-aaaa'),
        );
        $broken = $this->remoteAdvisory('GHSA-aaaa-aaaa-aaaa', 'acme/package', 'CVE-2026-0001')->withAffectedVersions('<=1.5.0')->withFixedVersions(['1.5.0']);
        $published = $this->remoteAdvisory('GHSA-bbbb-bbbb-bbbb', 'acme/package', 'CVE-2026-0002')->withAffectedVersions('<2.0.0')->withFixedVersions(['2.0.0']);

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$broken, $published]), packageManager: $packageManager);
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$broken, $published]), packageManager: $packageManager);

        $this->getEM()->clear();
        $repository = $this->getEM()->getRepository(SecurityAdvisory::class);
        $blocked = array_values(array_filter($repository->findByPackageName('acme/package'), static fn (SecurityAdvisory $advisory): bool => $advisory->isBlocked()));
        $this->assertCount(1, $blocked);
        $this->assertSame('GHSA-aaaa-aaaa-aaaa', $blocked[0]->getRemoteId());
        $this->assertSame(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, $blocked[0]->getBlockedReason());

        $this->assertSame(['CVE-2026-0002'], array_column($repository->searchSecurityAdvisories([], 0)['acme/package'], 'cve'));
        $this->assertSame(['<2.0.0'], array_column($repository->getAdvisoryIdsAndVersions(['acme/package'])['acme/package'], 'affectedVersions'));

        $created = $this->getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::SecurityAdvisoryCreated]);
        $blockedReasons = array_map(static fn (AuditRecord $record) => $record->attributes['blockedReason'] ?? null, $created);
        sort($blockedReasons);
        $this->assertSame([null, AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value], $blockedReasons);

        // clients fetching incrementally get the advisory once it is unblocked
        $this->getEM()->getConnection()->executeStatement('UPDATE security_advisory SET updatedAt = :past', ['past' => '2020-01-01 00:00:00']);
        $this->getEM()->clear();
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$broken->withAffectedVersions('<1.5.0'), $published]));

        $this->getEM()->clear();
        $cves = array_column($repository->searchSecurityAdvisories([], 0)['acme/package'], 'cve');
        sort($cves);
        $this->assertSame(['CVE-2026-0001', 'CVE-2026-0002'], $cves);
        $this->assertSame(['CVE-2026-0001'], array_column($repository->searchSecurityAdvisories([], strtotime('2021-01-01'))['acme/package'], 'cve'));
        $edited = $this->getEM()->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::SecurityAdvisoryEdited]);
        $this->assertCount(1, $edited);
        $this->assertEquals(['from' => AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, 'to' => null], $edited[0]->attributes['changes']['blockedReason']);
    }

    public function testPublishedAdvisoryIsBlockedWhenTheSourceBreaksIt(): void
    {
        $remoteAdvisory = $this->remoteAdvisory('GHSA-aaaa-aaaa-aaaa', 'acme/package', 'CVE-2026-0001')->withAffectedVersions('>=1.0,<1.5.0')->withFixedVersions(['1.5.0']);
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$remoteAdvisory]));

        $packageManager = $this->createMock(PackageManager::class);
        // acme/package is not on Packagist, so there is no one to mail
        $packageManager->expects($this->never())->method('notifySecurityAdvisoryBlocked');
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$remoteAdvisory->withAffectedVersions('>=2.0,<1.0')]), packageManager: $packageManager);

        $this->getEM()->clear();
        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName('acme/package');
        $this->assertCount(1, $advisories);
        $this->assertSame(AdvisoryBlockReason::AffectedVersionsMatchNothing->value, $advisories[0]->getBlockedReason());
        $this->assertSame([], $this->getEM()->getRepository(SecurityAdvisory::class)->getAdvisoryIdsAndVersions(['acme/package']));
    }

    public function testPackagesChangedByAnEarlierFlushAreMarkedWhenALaterFlushFails(): void
    {
        $withdrawnPackage = self::createPackage('acme/withdrawn', 'https://github.com/acme/withdrawn');
        $insertPackage = self::createPackage('acme/insert', 'https://github.com/acme/insert');
        $this->store($withdrawnPackage, $insertPackage);
        $this->store(new SecurityAdvisory($this->remoteAdvisory('GHSA-gone-0000-0000', 'acme/withdrawn', 'CVE-2026-1001'), GitHubSecurityAdvisoriesSource::SOURCE_NAME));

        // the worker can't see an advisory without sources, so inserting the same one again violates the unique key in the last flush
        $hidden = new SecurityAdvisory($this->remoteAdvisory('GHSA-dupe-0000-0000', 'acme/insert', 'CVE-2026-1002'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($hidden);
        $this->getEM()->getConnection()->executeStatement('DELETE FROM security_advisory_source WHERE securityAdvisory_id = ?', [$hidden->getId()]);
        $this->markDumpedInThePast('acme/withdrawn', 'acme/insert');

        $collection = new RemoteSecurityAdvisoryCollection(
            [$this->remoteAdvisory('GHSA-dupe-0000-0000', 'acme/insert', 'CVE-2026-1002')],
            ['acme/withdrawn' => ['GHSA-gone-0000-0000' => true]],
        );

        try {
            $this->runWorkerWithSource($collection);
            $this->fail('The last flush should have failed');
        } catch (UniqueConstraintViolationException) {
        }

        $this->assertSame([], $this->getEM()->getConnection()->fetchFirstColumn('SELECT id FROM security_advisory WHERE packageName = ?', ['acme/withdrawn']));
        $this->assertTrue($this->isDumpRequested('acme/withdrawn'));
    }

    public function testUnchangedAdvisoriesDoNotMarkTheirPackage(): void
    {
        $package = self::createPackage('acme/package', 'https://github.com/acme/package');
        $this->store($package);
        $remoteAdvisory = $this->remoteAdvisory('GHSA-same-0000-0000', 'acme/package', 'CVE-2026-1003');
        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$remoteAdvisory]));
        $this->markDumpedInThePast('acme/package');

        $this->runWorkerWithSource(new RemoteSecurityAdvisoryCollection([$remoteAdvisory]));

        $this->assertFalse($this->isDumpRequested('acme/package'));
    }

    private function markDumpedInThePast(string ...$packageNames): void
    {
        $this->getEM()->getConnection()->executeStatement(
            'UPDATE package SET dumpedAtV2 = :dumped, dumpRequestedAt = :requested WHERE name IN (:names)',
            ['dumped' => '2026-01-02 00:00:00', 'requested' => '2026-01-01 00:00:00', 'names' => $packageNames],
            ['names' => ArrayParameterType::STRING],
        );
    }

    private function isDumpRequested(string $packageName): bool
    {
        return (bool) $this->getEM()->getConnection()->fetchOne('SELECT dumpRequestedAt >= dumpedAtV2 FROM package WHERE name = ?', [$packageName]);
    }

    /**
     * @param list<string> $withdrawnIds GHSA ids the repository lists as withdrawn
     *
     * @return list<string> the vendors the source was allowed to import advisories for
     */
    private function runRepositoryWorker(Package $package, ?RemoteSecurityAdvisoryCollection $collection, string $expectedStatus = Job::STATUS_COMPLETED, bool $expectFetch = true, array $withdrawnIds = []): array
    {
        $allowedVendors = [];
        $repositorySource = $this->createMock(GitHubRepositorySecurityAdvisoriesSource::class);
        $repositorySource->expects($expectFetch ? $this->once() : $this->never())->method('getAdvisories')->willReturnCallback(static function (int $repositoryId, array $vendors) use ($collection, $withdrawnIds, &$allowedVendors): ?array {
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

            return ['advisories' => $collection, 'changeKey' => 'GHSA-latest@2026-12-01T00:00:00Z', 'listedIds' => array_values(array_unique($listedIds)), 'withdrawnIds' => $withdrawnIds];
        });

        $job = new Job('repository-advisory-job', 'security:repository-advisory', ['id' => $package->getId()]);
        $result = $this->repositoryWorker($repositorySource)->process($job, SignalHandler::create());

        $this->assertSame($expectedStatus, $result['status']);
        sort($allowedVendors);

        return $allowedVendors;
    }

    private function repositoryWorker(GitHubRepositorySecurityAdvisoriesSource $repositorySource): SecurityAdvisoryWorker
    {
        return new SecurityAdvisoryWorker(
            self::getService(Locker::class),
            new NullLogger(),
            self::getService(ManagerRegistry::class),
            [],
            new SecurityAdvisoryResolver(),
            static::getContainer()->get(SecurityAdvisoryUpdateListener::class),
            $repositorySource,
            $this->createStub(PackageManager::class),
        );
    }

    private function runWorkerWithSource(RemoteSecurityAdvisoryCollection $collection, string $sourceName = GitHubSecurityAdvisoriesSource::SOURCE_NAME, ?PackageManager $packageManager = null): void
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
            self::getService(Locker::class),
            new NullLogger(),
            $doctrine,
            [$sourceName => $source],
            new SecurityAdvisoryResolver(),
            static::getContainer()->get(SecurityAdvisoryUpdateListener::class),
            $this->createStub(GitHubRepositorySecurityAdvisoriesSource::class),
            $packageManager ?? $this->createStub(PackageManager::class),
        );

        $job = new Job('advisory-job', 'security:advisory', ['source' => $sourceName]);
        $result = $worker->process($job, SignalHandler::create());

        $this->assertSame(Job::STATUS_COMPLETED, $result['status']);
    }

    private function friendsOfPhpAdvisory(?string $cve, ?string $ghsa): RemoteSecurityAdvisory
    {
        return RemoteSecurityAdvisory::createFromFriendsOfPhp('acme/package/2024-01-01.yaml', [
            'title' => 'FriendsOfPHP title',
            'link' => 'https://example.org/fop',
            'cve' => $cve,
            'ghsa' => $ghsa,
            'branches' => ['1.x' => ['versions' => ['>=1.0', '<1.5']]],
            'reference' => 'composer://acme/package',
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function cvesByRemoteId(string $packageName): array
    {
        $cves = [];
        foreach ($this->getEM()->getRepository(SecurityAdvisory::class)->findByPackageName($packageName) as $advisory) {
            $cves[$advisory->getRemoteId()] = $advisory->getCve();
        }
        ksort($cves);

        return $cves;
    }

    /**
     * @param list<string> $aliases
     */
    private function remoteAdvisory(string $remoteId, string $packageName, ?string $cve, array $aliases = [], string $source = GitHubSecurityAdvisoriesSource::SOURCE_NAME): RemoteSecurityAdvisory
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
            $aliases,
        );
    }
}
