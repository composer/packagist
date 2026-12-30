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

namespace App\Tests\Controller;

use App\Audit\VersionDeletionReason;
use App\Entity\AuditRecord;
use App\Entity\Dependent;
use App\Entity\Download;
use App\Entity\FilterListEntry;
use App\Entity\Job;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\PackageReadme;
use App\Entity\PackageRepository;
use App\Entity\PhpStat;
use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Entity\Vendor;
use App\Entity\Version;
use App\FilterList\FilterLists;
use App\FilterList\FilterSources;
use App\FilterList\RemoteFilterListEntry;
use App\Log\AuditLogEventType;
use App\Model\ProviderManager;
use App\Package\PackageListCache;
use App\Package\VcsRepositoryFactory;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\Severity;
use App\Service\Spam\FeatureExtractor;
use App\Service\Spam\SpamClassifier;
use App\Tests\IntegrationTestCase;
use App\Tests\Package\Git\GitHttpBackendDownloader;
use App\Tests\Package\Git\GitRepositoryBuilder;
use Composer\Util\Http\Response as ComposerResponse;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Predis\Client;
use Psr\Log\NullLogger;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

class PackageControllerTest extends IntegrationTestCase
{
    private const int ER_QUERY_TIMEOUT = 3024;

    public function testProvidersJsonIncludesDownloadsAndFavers(): void
    {
        $popular = self::createPackage('test/popular', 'https://example.com/test/popular');
        $popular->setType('php-ext');
        $popular->setDescription('Popular extension');
        $popular->setGitHubStars(12);
        $unused = self::createPackage('test/unused', 'https://example.com/test/unused');
        $unused->setType('php-ext');

        $popularVersion = self::createVersion($popular, 'dev-main', development: true);
        $popularVersion->setPhpExt(['extension-name' => 'example']);
        $unusedVersion = self::createVersion($unused, 'dev-main', development: true);
        $unusedVersion->setPhpExt(['extension-name' => 'example']);
        $this->store($popular, $unused, $popularVersion, $unusedVersion);

        $redis = $this->redis();
        $redis->set('dl:'.$popular->getId(), '1234');

        try {
            $this->client->request('GET', '/providers/ext-example.json');
        } finally {
            $redis->del('dl:'.$popular->getId());
        }

        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([
            ['name' => 'test/popular', 'description' => 'Popular extension', 'type' => 'php-ext', 'downloads' => 1234, 'favers' => 12],
            ['name' => 'test/unused', 'description' => null, 'type' => 'php-ext', 'downloads' => 0, 'favers' => 0],
        ], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['providers']);
    }

    public function testDependentsPaginationIgnoresACachedCount(): void
    {
        $required = self::createPackage('test/required', 'https://example.com/test/required');
        $requirer = self::createPackage('test/requirer', 'https://example.com/test/requirer');
        $this->store($required, $requirer);
        $this->store(new Dependent($requirer, 'test/required', Dependent::TYPE_REQUIRE));

        // a stale count drove the pager, so `next` pointed at a page that does not exist and,
        // when it was low instead, the listing stopped short of the rows that were really there
        self::redisCache()->set('dep-count:test/required:all', '500');

        $this->client->request('GET', '/packages/test/required/dependents.json');
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertCount(1, $data['packages']);
        self::assertArrayNotHasKey('next', $data);

        // the listing must not refresh the key it refused to read either
        self::assertSame('500', self::redisCache()->get('dep-count:test/required:all'));
    }

    #[DataProvider('extensionListingProvider')]
    public function testExtensionListingsReachedThroughThePackagePageRoute(string $url): void
    {
        $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<array{string}>
     */
    public static function extensionListingProvider(): iterable
    {
        yield ['/packages/ext-json/dependents'];
        yield ['/packages/ext-json/suggesters'];
    }

    public function testView(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $this->store($package);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertSame('composer require test/pkg', $crawler->filter('.requireme input')->attr('value'));

        // The package page deep-links into the transparency log filtered to this package, and does not
        // expose the admin audit log to non-auditors.
        $transparencyLink = $crawler->filter('a[href*="transparency-log"]');
        self::assertCount(1, $transparencyLink);
        self::assertSame('Transparency log', trim($transparencyLink->text()));
        self::assertStringContainsString('package=test/pkg', (string) $transparencyLink->attr('href'));
        self::assertStringContainsString('noindex', (string) $transparencyLink->attr('rel'));
        self::assertCount(0, $crawler->filter('a[href*="/admin/audit-log"]'));
    }

    #[DataProvider('provideReplacementLinks')]
    public function testAbandonedReplacementOnlyLinksHttpUrlsAndExistingPackages(string $replacement, ?string $expectedHref): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $package->setAbandoned(true);
        $package->setReplacementPackage($replacement);
        $existing = self::createPackage('test/new', 'https://example.com/test/new');
        $this->store($package, $existing);
        self::getService(ProviderManager::class)->insertPackage($existing);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        $notice = $crawler->filter('.alert-danger')->reduce(static fn ($node): bool => str_contains($node->text(), 'abandoned'));
        self::assertCount(1, $notice);
        self::assertStringContainsString($replacement, $notice->text());
        $links = $notice->filter('a')->reduce(static fn ($node): bool => $node->text() === $replacement);
        if ($expectedHref === null) {
            self::assertCount(0, $links);
        } else {
            self::assertCount(1, $links);
            self::assertSame($expectedHref, $links->attr('href'));
        }
    }

    /**
     * @return iterable<array{string, string|null}>
     */
    public static function provideReplacementLinks(): iterable
    {
        yield 'existing package' => ['test/new', '/packages/test/new'];
        yield 'unknown package' => ['test/missing', null];
        yield 'https url' => ['https://example.org/new', 'https://example.org/new'];
        yield 'uppercase http url' => ['HTTP://example.org/new', 'HTTP://example.org/new'];
        yield 'javascript url' => ['javascript://%0aalert(1)', null];
        yield 'data url' => ['data://text/html,x', null];
    }

    public function testVersionListMakesTheWholeVersionNumberCellALink(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $version = self::createVersion($package, '1.0.0');
        $this->store($package, $version);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        // .version-number is the flex item spanning the row, so it has to be the anchor itself:
        // wrapped in a div, only the version text links and clicking the rest of the cell leaves
        // the URL hash on the previously opened version. css/app.scss and js/view.js both resolve
        // .version-number to this element.
        $link = $crawler->filter('.versions .version a.version-number');
        self::assertCount(1, $link);
        self::assertSame('#1.0.0', $link->attr('href'));
        self::assertCount(0, $crawler->filter('.versions .version div.version-number'));
    }

    public function testVersionDetailsMarkDatesForClientSideFormatting(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $version = self::createVersion(
            $package,
            '1.0.0',
            releasedAt: new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('UTC')),
            createdAt: new \DateTimeImmutable('2024-01-03 10:20:30', new \DateTimeZone('UTC')),
        );
        $this->store($package, $version);

        $this->client->request('GET', '/versions/'.$version->getId().'.json');
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $crawler = new Crawler($payload['content']);

        $released = $crawler->filter('.release-date time.js-date');
        self::assertCount(1, $released);
        self::assertSame('2024-01-02T03:04:05Z', $released->attr('datetime'));
        self::assertSame('2024-01-02 03:04 UTC', $released->text());
        // on the date itself, so dates.js keeps it when it adds its own tooltip
        self::assertSame('Release Date (can be forged)', $released->attr('title'));

        $published = $crawler->filter('.publish-time');
        self::assertSame('Published on Packagist: 2024-01-03 10:20 UTC', $published->text());
        self::assertSame('2024-01-03T10:20:30Z', $published->filter('time.js-date')->attr('datetime'));
    }

    public function testPackageAdvisoriesShowWhenTheyWereReportedAndUpdated(): void
    {
        $package = self::createPackage('acme/package', 'https://example.com/acme/package');
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory(
            'GHSA-1234-1234-1234',
            'Advisory Title',
            'acme/package',
            '<1.0.1',
            'https://example.org',
            null,
            new \DateTimeImmutable('2025-05-06 07:08:09', new \DateTimeZone('UTC')),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            Severity::MEDIUM,
        ), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($package, $advisory);

        $crawler = $this->client->request('GET', '/packages/acme/package/advisories');
        self::assertResponseIsSuccessful();

        $reported = $crawler->filter('.advisory-reported-at time.js-date');
        self::assertCount(1, $reported);
        self::assertSame('2025-05-06T07:08:09Z', $reported->attr('datetime'));
        self::assertSame('2025-05-06 07:08 UTC', $reported->text());

        $updated = $crawler->filter('.advisory-updated-at time.js-date');
        self::assertCount(1, $updated);
        self::assertSame($advisory->getUpdatedAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'), $updated->attr('datetime'));
    }

    public function testSecurityAdvisoryLookupIsPostedButAdvisoriesAreOnlyShownOnGet(): void
    {
        $this->client->request('GET', '/security-advisories/');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/security-advisories/', ['id' => ' PKSA-abcd-efgh-ijkl ']);
        self::assertResponseRedirects('/security-advisories/PKSA-abcd-efgh-ijkl');

        $this->client->request('POST', '/security-advisories/PKSA-abcd-efgh-ijkl');
        self::assertResponseStatusCodeSame(405);
    }

    public function testPackagePageOmitsManagementFormsForVisitorsWhoCannotUseThem(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        // a second maintainer is required for remove_maintainer to be granted at all
        $comaintainer = self::createUser('comaintainer', 'comaintainer@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner, $comaintainer]);
        $this->store($owner, $comaintainer, $package);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        // The controller skips building these entirely when the visitor lacks the grant, which also
        // skips the EntityType choice-list query behind the remove-maintainer form.
        self::assertCount(0, $crawler->filter('[name="add_maintainer_form"]'));
        self::assertCount(0, $crawler->filter('[name="remove_maintainer_form"]'));
        self::assertCount(0, $crawler->filter('[name="transfer_package_form"]'));
        self::assertCount(0, $crawler->filter('form.delete'));

        // ...and still builds them for someone who can, so the skip is keyed on the grant only.
        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('[name="add_maintainer_form"]'));
        self::assertCount(1, $crawler->filter('[name="remove_maintainer_form"]'));
        self::assertCount(1, $crawler->filter('[name="transfer_package_form"]'));
        self::assertCount(1, $crawler->filter('form.delete'));
    }

    public function testNeverCrawledPackageOnlyAutoUpdatesForVisitorsWhoCanUpdateIt(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        // ROLE_EDIT_PACKAGES and ROLE_UPDATE_PACKAGES are siblings in the role hierarchy, so an
        // edit-only moderator sees the Manage menu without the force-update form in it
        $editor = self::createUser('editor', 'editor@example.org', githubId: '23456', roles: ['ROLE_EDIT_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner]);
        self::assertNull($package->getCrawledAt());
        $this->store($owner, $editor, $package);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.package[data-force-crawl]'));

        // js/view.js submits .force-update on seeing data-force-crawl, so the two have to be granted
        // together - on its own the attribute makes the page fire a request with no action URL
        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.package[data-force-crawl]'));
        self::assertCount(1, $crawler->filter('.package form.force-update'));

        $this->client->loginUser($editor);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.package form.force-update'));
        self::assertCount(0, $crawler->filter('.package[data-force-crawl]'));
    }

    public function testMaintainerOfAPopularPackageIsPointedToTheDeletionRequest(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $stranger = self::createUser('stranger', 'stranger@example.org');
        $package = self::createPackage('owner/popular', 'https://example.com/owner/popular', maintainers: [$owner]);
        $this->store($owner, $stranger, $package);

        $redis = $this->redis();
        $keys = ['dl:'.$package->getId(), 'dl:'.$package->getId().':'.date('Ymd')];
        $redis->set($keys[0], '500000');
        $redis->set($keys[1], '10');

        try {
            $this->client->loginUser($owner);
            $crawler = $this->client->request('GET', '/packages/owner/popular');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('form.delete'));
            self::assertCount(1, $crawler->filter('a[href="/packages/owner/popular/delete"]'));

            $crawler = $this->client->request('GET', '/packages/owner/popular/delete');
            self::assertResponseStatusCodeSame(403);
            self::assertCount(1, $crawler->filter('a[href="/contact/delete-packages?package=owner/popular"]'));

            $this->client->loginUser($stranger);
            $crawler = $this->client->request('GET', '/packages/owner/popular');
            self::assertCount(0, $crawler->filter('a[href="/packages/owner/popular/delete"]'));

            $crawler = $this->client->request('GET', '/packages/owner/popular/delete');
            self::assertResponseStatusCodeSame(403);
            self::assertCount(0, $crawler->filter('a[href*="/contact/delete-packages"]'));
        } finally {
            $redis->del($keys);
        }
    }

    public function testDeletionRequestPageSendsMaintainersWhoCanDeleteBackToThePackage(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('owner/small', 'https://example.com/owner/small', maintainers: [$owner]);
        $this->store($owner, $package);

        $this->client->request('GET', '/packages/owner/small/delete');
        self::assertResponseRedirects('/login/');

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/owner/small');
        self::assertCount(1, $crawler->filter('form.delete'));
        self::assertCount(0, $crawler->filter('a[href="/packages/owner/small/delete"]'));

        $this->client->request('GET', '/packages/owner/small/delete');
        self::assertResponseRedirects('/packages/owner/small');
    }

    /**
     * The constraint message stays plain text because three consumers render it with three different
     * escaping rules, so the support workflow has to be offered by the template instead.
     */
    public function testBlockedUrlEditOffersTheSupportWorkflow(): void
    {
        $user = self::createUser('mover', 'mover@example.org');
        $this->store($user);
        $package = self::createPackage('mover/popular', 'https://example.com/mover/popular', maintainers: [$user]);
        $this->store($package);

        $redis = $this->redis();
        $redis->set('dl:'.$package->getId(), '500000');

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/packages/mover/popular/edit');
        $form = $crawler->selectButton('Update')->form();
        $form->setValues(['form[repository]' => 'https://example.com/mover/moved']);

        $crawler = $this->client->submit($form);

        $redis->del(['dl:'.$package->getId()]);

        self::assertCount(1, $crawler->filter('a[href*="/contact/package-url-change"]'));
        // and the constraint message itself carries no markup to be escaped into view
        self::assertStringNotContainsString('&lt;a href', $crawler->filter('body')->html());
    }

    /**
     * The prefill goes through the form field's data option rather than Package::setRepository(),
     * which probes the URL over the network. A GET that merely renders the form must not touch the
     * package or reach out to the host somebody put in the query string.
     */
    public function testPrefilledEditFormChangesNothingUntilItIsSaved(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($admin);
        $package = self::createPackage('mover/thing', 'https://example.com/mover/thing', maintainers: [$admin]);
        $this->store($package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/mover/thing/edit?repository=https://example.com/mover/moved&supportRequest=PKSR-test');

        self::assertResponseIsSuccessful();
        self::assertSame('https://example.com/mover/moved', $crawler->filter('#form_repository')->attr('value'));
        // the admin is told where the value came from, so it cannot be saved unnoticed
        self::assertStringContainsString('PKSR-test', $crawler->filter('.alert-warning')->html());

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->findOneBy(['name' => 'mover/thing']);
        self::assertNotNull($reloaded);
        self::assertSame('https://example.com/mover/thing', $reloaded->getRepository());
    }

    /**
     * The reference has to survive the POST: the form's action is generated without a query string,
     * so once the admin hits save there is nothing left on the URL to read it back off. Asserted on
     * the rendered field rather than by saving, because a successful save runs the real VCS probe
     * in ValidPackageRepositoryValidator and there is no driver stub in the test kernel.
     */
    public function testPrefilledEditCarriesTheSupportReferenceThroughThePost(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($admin);
        $package = self::createPackage('mover/thing', 'https://example.com/mover/thing', maintainers: [$admin]);
        $this->store($package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/mover/thing/edit?repository=https://example.com/mover/moved&supportRequest=PKSR-1111-2222-3333');

        self::assertResponseIsSuccessful();
        $hidden = $crawler->filter('input[name="form[supportRequest]"]');
        self::assertCount(1, $hidden);
        self::assertSame('PKSR-1111-2222-3333', $hidden->attr('value'));

        // and the form posts back to a URL that carries nothing, which is why the field has to exist
        self::assertSame('/packages/mover/thing/edit', $crawler->filter('form[action*="/edit"]')->first()->attr('action'));
    }

    public function testOverlongPrefillIsDroppedAlongWithItsBanner(): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($admin);
        $package = self::createPackage('mover/thing', 'https://example.com/mover/thing', maintainers: [$admin]);
        $this->store($package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/mover/thing/edit?repository='.urlencode('https://example.com/'.str_repeat('a', 300)));

        self::assertResponseIsSuccessful();
        self::assertSame('https://example.com/mover/thing', $crawler->filter('#form_repository')->attr('value'));
        self::assertCount(0, $crawler->filter('.alert-warning'));
    }

    public function testPrefillAndReferenceAreIgnoredForPlainMaintainers(): void
    {
        $user = self::createUser('mover', 'mover@example.org');
        $this->store($user);
        $package = self::createPackage('mover/thing', 'https://example.com/mover/thing', maintainers: [$user]);
        $this->store($package);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/packages/mover/thing/edit?repository=https://evil.example/mover/thing&supportRequest=Approved-by-staff');

        self::assertResponseIsSuccessful();
        self::assertSame('https://example.com/mover/thing', $crawler->filter('#form_repository')->attr('value'));
        self::assertCount(0, $crawler->filter('.alert-warning'));
        self::assertCount(0, $crawler->filter('input[name="form[supportRequest]"]'));
    }

    public function testPackagePageOnlyCountsViewsWhileTheSpamHeuristicCanUseThem(): void
    {
        $fresh = self::createPackage('test/fresh', 'https://example.com/test/fresh');
        $established = self::createPackage('test/established', 'https://example.com/test/established');
        $this->store($fresh, $established);

        $redis = $this->redis();
        $redis->del(['views:'.$fresh->getId(), 'views:'.$established->getId()]);
        // getDownloads() reads the package total straight off this key
        $redis->set('dl:'.$established->getId(), '5000');

        $this->client->request('GET', '/packages/test/fresh');
        self::assertResponseIsSuccessful();
        self::assertSame('1', $redis->get('views:'.$fresh->getId()));

        $this->client->request('GET', '/packages/test/established');
        self::assertResponseIsSuccessful();
        self::assertNull(
            $redis->get('views:'.$established->getId()),
            'a package past the download threshold can never trip the heuristic, so it must not pay for the counter',
        );

        $redis->del(['views:'.$fresh->getId(), 'dl:'.$established->getId()]);
    }

    public function testPackagePageDropsTheViewCounterOnceTheHeuristicHasFired(): void
    {
        $package = self::createPackage('test/spammy', 'https://example.com/test/spammy');
        $this->store($package);

        $redis = $this->redis();
        $redis->set('views:'.$package->getId(), '99');

        $this->client->request('GET', '/packages/test/spammy');
        self::assertResponseIsSuccessful();

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->find(Package::class, $package->getId());
        self::assertNotNull($reloaded);
        self::assertSame('Too many views', $reloaded->getSuspect());
        self::assertNull(
            $redis->get('views:'.$package->getId()),
            'the counter has done its job, keeping it would only grow a key nothing reads',
        );
    }

    public function testPackagePageDropsTheViewCounterOfAVerifiedVendor(): void
    {
        $vendor = new Vendor('verifiedvendor');
        $vendor->setVerified(true);
        $package = self::createPackage('verifiedvendor/pkg', 'https://example.com/verifiedvendor/pkg');
        $this->store($vendor, $package);

        $redis = $this->redis();
        $redis->set('views:'.$package->getId(), '99');

        $this->client->request('GET', '/packages/verifiedvendor/pkg');
        self::assertResponseIsSuccessful();

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->find(Package::class, $package->getId());
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isSuspect(), 'a verified vendor is never flagged');
        self::assertNull(
            $redis->get('views:'.$package->getId()),
            'nothing can ever come of this counter, and resetting it stops the isVerified() lookup running on every view',
        );
    }

    private function redis(): Client
    {
        $client = static::getContainer()->get('snc_redis.default');
        self::assertInstanceOf(Client::class, $client);

        return $client;
    }

    #[TestWith(['/packages/test/pkg/dependents', 'text/html'])]
    #[TestWith(['/packages/test/pkg/dependents.json', 'application/json'])]
    #[TestWith(['/packages/test/pkg/suggesters', 'text/html'])]
    #[TestWith(['/packages/test/pkg/suggesters.json', 'application/json'])]
    public function testListingsDegradeWhenTheStatementTimeoutFires(string $url, string $expectedType): void
    {
        $this->stubListingsWith(new DriverException(self::driverException(self::ER_QUERY_TIMEOUT), null));

        $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(503);
        self::assertStringStartsWith($expectedType, (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('300', $this->client->getResponse()->headers->get('Retry-After'), 'crawlers must be told to back off');
    }

    #[TestWith(['/packages/test/pkg/dependents'])]
    #[TestWith(['/packages/test/pkg/suggesters'])]
    public function testListingsDoNotSwallowOtherDatabaseErrors(string $url): void
    {
        // Every DBAL failure extends DriverException, so only the timeout may degrade to a 503 -
        // a lost connection or a syntax error has to surface instead of being reported as a listing
        // that is merely too large to sort.
        $this->stubListingsWith(new ConnectionLost(self::driverException(2006), null));

        $this->client->catchExceptions(true);
        $this->client->request('GET', $url);

        self::assertResponseStatusCodeSame(500);
    }

    public function testJsonSuggestersRefuseToPageBeyondTheCap(): void
    {
        // it sorts the whole set to build each page, so the cost grows with the offset. The
        // dependents listing is deliberately not capped alongside it - see the test below.
        $this->client->request('GET', '/packages/test/pkg/suggesters.json', ['page' => '999999']);

        self::assertResponseStatusCodeSame(400);
        self::assertStringStartsWith('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testJsonDependentsLinksKeepTheRequiresFilter(): void
    {
        // A consumer walking next must stay on the filter it asked for, otherwise it gets rows of
        // every type back and the traversal never matches what it asked for.
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentsUnsorted')->willReturn(['packages' => [
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ], 'cursor' => 42]);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        static::getContainer()->set(PackageRepository::class, $repo);

        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['requires' => 'require']);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertStringContainsString('requires=require', $data['next'] ?? '');
        self::assertStringContainsString('after=42', $data['next'] ?? '', 'json walks by cursor, not by page');
        self::assertStringContainsString('requires=require', $data['unordered'] ?? '');
        self::assertStringContainsString('requires=require', $data['ordered_by_downloads'] ?? '');
    }

    public function testDependentsPageDegradesToAnUnsortedListing(): void
    {
        $this->stubDependentsTimingOutWhenSorted(fallbackWorks: true);

        $this->client->request('GET', '/packages/test/pkg/dependents', ['order_by' => 'downloads']);

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('no particular order', $body, 'the reader has to be told the listing is not ordered');
        self::assertStringContainsString('test/dep', $body, 'the rows themselves are still shown');
        self::assertStringContainsString('<span class="active">downloads</span>', $body, 'the tab still reflects what was asked for - the url and the pager links say the same');
        self::assertStringContainsString('order_by=none', $body, 'and the cheap listing stays a link, so the reader is not left on the sort that just failed');
    }

    public function testDependentsJsonStillFailsWhenTheSortTimesOut(): void
    {
        // Deliberate asymmetry: a json client cannot see the warning, so it gets the error instead
        // of silently receiving arbitrarily ordered rows.
        $this->stubDependentsTimingOutWhenSorted(fallbackWorks: true);

        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['order_by' => 'downloads']);

        self::assertResponseStatusCodeSame(503);
    }

    public function testDependentsPageFailsWhenEvenTheUnsortedQueryTimesOut(): void
    {
        $this->stubDependentsTimingOutWhenSorted(fallbackWorks: false);

        $this->client->request('GET', '/packages/test/pkg/dependents');

        self::assertResponseStatusCodeSame(503);
    }

    public function testDependentsPageDropsTheRequirementWhenItsLookupTimesOut(): void
    {
        // this query only annotates rows already in hand, so losing it costs the "Latest version
        // requires" line and nothing else - a 503 for the whole listing would be the worse trade
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(1);
        $repo->method('getDependents')->willReturn([
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ]);
        $repo->method('getDefaultBranchRequireFor')->willThrowException(new DriverException(self::driverException(self::ER_QUERY_TIMEOUT), null));
        static::getContainer()->set(PackageRepository::class, $repo);

        $this->client->request('GET', '/packages/test/pkg/dependents');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('test/dep', $body, 'the rows themselves are still shown');
        self::assertStringNotContainsString('Latest version requires', $body);
    }

    public function testDependentsRejectsTheRemovedNameOrderInJson(): void
    {
        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['order_by' => 'name']);

        self::assertResponseStatusCodeSame(400);
        // a consumer that was paging through it needs to be told where to go, not just refused
        self::assertStringContainsString('order_by=none', (string) $this->client->getResponse()->getContent());
    }

    public function testDependentsRedirectsTheRemovedNameOrderInHtml(): void
    {
        // it was the html default, so bookmarks and inbound links carry it; they land on the
        // current default instead of an unstyled 400, keeping the filter they came with
        $this->client->request('GET', '/packages/test/pkg/dependents', ['order_by' => 'name', 'requires' => 'require-dev']);

        self::assertResponseRedirects('/packages/test/pkg/dependents?requires=require-dev');
    }

    public function testDependentsCapsThePagesOfASortedListing(): void
    {
        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['order_by' => 'downloads', 'page' => 6]);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('order_by=none', (string) $this->client->getResponse()->getContent());
    }

    public function testDependentsPagesTheUnsortedHtmlListingAsDeepAsAsked(): void
    {
        // no sort means no cost that grows with the page, so the sorted listing's cap has nothing
        // to buy here. Page 600 is past where the json cap used to stop, and short of where
        // illuminate/support ends.
        $this->loginPastThePageWall();

        $this->client->request('GET', '/packages/test/pkg/dependents', ['order_by' => 'none', 'page' => 600]);

        self::assertResponseIsSuccessful();
    }

    public function testDependentsSurvivesAPageNumberThatWouldOverflowTheOffset(): void
    {
        // uncapped paging means nothing rejects an absurd page before (page - 1) * perPage runs,
        // and that arithmetic overflowing to a float is a TypeError under strict_types
        $this->loginPastThePageWall();

        $this->client->request('GET', '/packages/test/pkg/dependents', ['order_by' => 'none', 'page' => (string) \PHP_INT_MAX]);

        self::assertResponseIsSuccessful();
    }

    public function testJsonDependentsDefaultsToTheUnsortedListing(): void
    {
        $this->stubUnsortedDependents(cursor: 42);

        $this->client->request('GET', '/packages/test/pkg/dependents.json');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertStringContainsString('after=42', $data['next'] ?? '');
        self::assertStringContainsString('order_by=none', $data['next'] ?? '');
    }

    public function testJsonDependentsStopsOfferingNextAtTheEndOfTheSet(): void
    {
        $this->stubUnsortedDependents(cursor: null);

        $this->client->request('GET', '/packages/test/pkg/dependents.json');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayNotHasKey('next', $data);
    }

    public function testHtmlDependentsDefaultsToTheDownloadOrder(): void
    {
        // an anonymous visitor only gets three pages, so 45 arbitrary packages would be no use;
        // the sort is affordable here because html traffic is spread across small packages
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(1);
        $repo->method('getDependents')->willReturn([
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ]);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        static::getContainer()->set(PackageRepository::class, $repo);

        $this->client->request('GET', '/packages/test/pkg/dependents');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('test/dep', $body);
        self::assertStringContainsString('<span class="active">downloads</span>', $body);
        self::assertStringNotContainsString('listing.unsorted_warning', $body);
    }

    public function testJsonDependentsRefusesAPageNumber(): void
    {
        // json iterates this listing by following next. Answering a self-constructed page number
        // with the first page and a 200 is the one outcome that corrupts a consumer silently.
        $this->stubUnsortedDependents(cursor: 42);

        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['page' => 2]);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('next', (string) $this->client->getResponse()->getContent());
    }

    public function testJsonDependentsStopsOfferingNextAtTheSortedCap(): void
    {
        // the docs say to follow next until it is gone, so it must never point at a page the
        // listing itself refuses
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(100000);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        $repo->method('getDependents')->willReturn([
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ]);
        static::getContainer()->set(PackageRepository::class, $repo);

        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['order_by' => 'downloads', 'page' => 4]);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayHasKey('next', $data, 'still short of the cap');

        $this->client->request('GET', '/packages/test/pkg/dependents.json', ['order_by' => 'downloads', 'page' => 5]);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($data);
        self::assertArrayNotHasKey('next', $data, 'page 6 would be a 400');
    }

    public function testDependentsPagerStopsAtTheSortedCap(): void
    {
        // a pager built from the real count would offer thousands of numbered links, every one of
        // them past page 5 a bare 400
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(100000);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        $repo->method('getDependents')->willReturn([
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ]);
        static::getContainer()->set(PackageRepository::class, $repo);

        $this->client->request('GET', '/packages/test/pkg/dependents');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('100000', $body, 'the header still shows the real total');
        self::assertStringContainsString('page=5', $body, 'the pager is rendering links at all');
        self::assertStringNotContainsString('page=6', $body);
    }

    /**
     * Anonymous visitors are refused past page 3, so the deep pages need someone logged in. No
     * repository stub here: these run against the real query, which simply comes back empty.
     */
    private function loginPastThePageWall(): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);
    }

    private function stubUnsortedDependents(?int $cursor): void
    {
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(1);
        $repo->method('getDependentsUnsorted')->willReturn(['packages' => [
            ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
        ], 'cursor' => $cursor]);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        static::getContainer()->set(PackageRepository::class, $repo);
    }

    private function stubDependentsTimingOutWhenSorted(bool $fallbackWorks): void
    {
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependentCount')->willReturn(1);
        $repo->method('getDefaultBranchRequireFor')->willReturn([]);
        $repo->method('getDependents')->willThrowException(new DriverException(self::driverException(self::ER_QUERY_TIMEOUT), null));
        $repo->method('getDependentsUnsorted')->willReturnCallback(
            static function () use ($fallbackWorks): array {
                if (!$fallbackWorks) {
                    throw new DriverException(self::driverException(self::ER_QUERY_TIMEOUT), null);
                }

                return ['packages' => [
                    ['id' => 1, 'name' => 'test/dep', 'description' => null, 'type' => 'library', 'language' => null, 'abandoned' => 0, 'replacementPackage' => null],
                ], 'cursor' => null];
            },
        );
        static::getContainer()->set(PackageRepository::class, $repo);
    }

    /**
     * Replaces the repository before any DB work, because the TestContainer refuses to swap a
     * private service that has already been instantiated.
     */
    private function stubListingsWith(DriverException $e): void
    {
        $repo = $this->createStub(PackageRepository::class);
        $repo->method('getDependents')->willThrowException($e);
        $repo->method('getDependentsUnsorted')->willThrowException($e);
        $repo->method('getSuggests')->willThrowException($e);
        static::getContainer()->set(PackageRepository::class, $repo);
    }

    /**
     * DBAL's PDO exception class is internal and final, so build the driver-level exception off the
     * public Driver\Exception interface instead.
     */
    private static function driverException(int $code): DriverExceptionInterface
    {
        return new class($code) extends \Exception implements DriverExceptionInterface {
            public function __construct(int $code)
            {
                parent::__construct('Query execution was interrupted', $code);
            }

            public function getSQLState(): ?string
            {
                return 'HY000';
            }
        };
    }

    public function testFreezePackageAsModeratorAuditsAndSchedulesPurge(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('#freeze-package-modal form')->form();
        $form['reason'] = 'spam';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $package = $em->find(Package::class, $packageId);
        self::assertSame(PackageFreezeReason::Spam, $package->getFreezeReason());

        // Freezing goes through the entity, so PackageListener records the transition.
        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen->value, 'packageId' => $packageId]);
        self::assertNotNull($record, 'a PackageFrozen audit record should be created');

        // Spam suppresses the package, so a purge is scheduled.
        $job = $em->getRepository(Job::class)->findOneBy(['type' => 'package:purge']);
        self::assertNotNull($job, 'a package:purge job should be scheduled for a suppressing freeze');
        self::assertSame('test/pkg', $job->getPayload()['name']);
    }

    public function testFreezePackageAsGoneDoesNotPurge(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('#freeze-package-modal form')->form();
        $form['reason'] = 'gone';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $package = $em->find(Package::class, $packageId);
        self::assertSame(PackageFreezeReason::Gone, $package->getFreezeReason());

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen->value, 'packageId' => $packageId]);
        self::assertNotNull($record, 'a PackageFrozen audit record should be created');
        self::assertSame('gone', $record->attributes['reason']);
        // a manual freeze is attributed to the moderator, unlike the crawler's 'automation'
        self::assertIsArray($record->attributes['actor']);
        self::assertSame('mod', $record->attributes['actor']['username']);

        // Gone is a gentle freeze: the package stops being crawled but its metadata keeps being served.
        self::assertNull($em->getRepository(Job::class)->findOneBy(['type' => 'package:purge']), 'no purge should be scheduled for a gentle freeze');
    }

    public function testFreezePackageRecordsTheInternalReason(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('#freeze-package-modal form')->form();
        $form['reason'] = 'gone';
        $form['internalReason'] = "  Owner confirmed by email that the repo moved to a private host\n";
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        self::assertSame(PackageFreezeReason::Gone, $em->find(Package::class, $packageId)->getFreezeReason());

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen->value, 'packageId' => $packageId]);
        self::assertNotNull($record, 'a PackageFrozen audit record should be created');
        self::assertSame('Owner confirmed by email that the repo moved to a private host', $record->attributes['internalReason']);
    }

    public function testFreezePackageWithBlankInternalReasonRecordsNone(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('#freeze-package-modal form')->form();
        $form['reason'] = 'spam';
        $form['internalReason'] = " \n ";
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(302);

        $em = self::getEM();
        $em->clear();
        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen->value, 'packageId' => $packageId]);
        self::assertNotNull($record, 'a PackageFrozen audit record should be created');
        self::assertArrayHasKey('internalReason', $record->attributes);
        self::assertNull($record->attributes['internalReason']);
    }

    public function testFreezePackageDeniedWithoutRole(): void
    {
        $user = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($user, $package);
        $packageId = $package->getId();

        $this->client->loginUser($user);
        $this->client->request('POST', '/package/test/pkg/freeze', ['reason' => 'spam', 'token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        self::assertFalse(self::getEM()->getRepository(Package::class)->find($packageId)->isFrozen());
    }

    public function testFreezePackageRejectsInvalidCsrfToken(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $this->client->request('POST', '/package/test/pkg/freeze', ['reason' => 'spam', 'token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/package/test/pkg/freeze', ['reason' => 'spam']);
        self::assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        self::assertFalse(self::getEM()->getRepository(Package::class)->find($packageId)->isFrozen());
    }

    public function testUnfreezePackageRejectsInvalidCsrfToken(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->freeze(PackageFreezeReason::Spam);
        $this->store($mod, $package);
        $packageId = $package->getId();

        $this->client->loginUser($mod);
        $this->client->request('POST', '/package/test/pkg/unfreeze', ['token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        self::assertTrue(self::getEM()->getRepository(Package::class)->find($packageId)->isFrozen());
    }

    #[TestWith([PackageFreezeReason::Spam, 404])]
    #[TestWith([PackageFreezeReason::Malware, 404])]
    #[TestWith([PackageFreezeReason::Temporary, 200])]
    public function testPackageDataIsOnlyHiddenForSuppressingFreezes(PackageFreezeReason $reason, int $expectedStatus): void
    {
        foreach ($this->createFrozenPackageUrls($reason) as $url) {
            $this->client->request('GET', $url);
            self::assertSame($expectedStatus, $this->client->getResponse()->getStatusCode(), $url);
        }
    }

    public function testSuppressedPackageDataIsHiddenFromItsMaintainer(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $this->store($owner);
        $urls = $this->createFrozenPackageUrls(PackageFreezeReason::Spam, $owner);

        $this->client->loginUser($owner);
        foreach ($urls as $url) {
            $this->client->request('GET', $url);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $url);
        }
    }

    public function testModeratorsSeeSuppressedPackageDataUncached(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $this->store($mod);
        $urls = $this->createFrozenPackageUrls(PackageFreezeReason::Malware);

        $this->client->loginUser($mod);
        foreach ($urls as $url) {
            $this->client->request('GET', $url);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
            self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('s-maxage'), $url.' would be served to everyone from the shared cache');
        }
    }

    /**
     * @return list<string>
     */
    private function createFrozenPackageUrls(PackageFreezeReason $reason, ?User $maintainer = null): array
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg', maintainers: $maintainer ? [$maintainer] : []);
        $package->freeze($reason);
        $version = self::createVersion($package, '1.0.0', releasedAt: new \DateTimeImmutable('-1 day'));
        $this->store($package, $version);
        $this->store(new PhpStat($package, PhpStat::TYPE_PLATFORM, ''));

        return [
            '/packages/test/pkg/downloads.json',
            '/packages/test/pkg/versions.json?constraint=1.0.0',
            '/packages/test/pkg/stats',
            '/packages/test/pkg/stats.json',
            '/packages/test/pkg/stats/all.json',
            '/packages/test/pkg/stats/major/all.json',
            '/packages/test/pkg/stats/1.0.0.json',
            '/packages/test/pkg/php-stats',
            '/packages/test/pkg/php-stats.json',
            '/packages/test/pkg/php-stats/platform/all.json?from=2026-01-01&to=2026-01-05',
            '/versions/'.$version->getId().'.json',
        ];
    }

    public function testMarkVendorNotSpamRejectsInvalidCsrfToken(): void
    {
        $mod = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $this->store($mod);

        $this->client->loginUser($mod);
        $this->client->request('POST', '/admin/spam/nospam', ['vendor' => ['spammy'], 'token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);

        self::assertNull(self::getEM()->getRepository(Vendor::class)->find('spammy'));
    }

    public function testSpamListingShowsClassifierScoresWhenModelAvailable(): void
    {
        // Fixture weights: name token "widget" is strongly safe, "spam" strongly spammy.
        $antispam = self::createUser('mod', 'mod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $safe = self::createPackage('goodvendor/widget', 'https://example.org/goodvendor/widget');
        $safe->setSuspect('Too many views');
        $spam = self::createPackage('badvendor/spam', 'https://example.org/badvendor/spam');
        $spam->setSuspect('Too many views');
        $this->store($antispam, $safe, $spam);

        // A spammy README on the spam package exercises the second (readme) score column.
        $this->store(new PackageReadme($spam, '<p>Best deals <a href="https://casino.example/win">buy now</a></p>'));

        // Override the autowired classifier with one backed by the committed test fixture model.
        self::getContainer()->set(SpamClassifier::class, new SpamClassifier(
            new FeatureExtractor(),
            new NullLogger(),
            __DIR__.'/../Fixtures/spam-model.json',
        ));

        $this->client->loginUser($antispam);
        $crawler = $this->client->request('GET', '/admin/spam');
        self::assertResponseIsSuccessful();

        $listing = $crawler->filter('.packages')->text();
        self::assertStringContainsString('auto-safe', $listing, 'the metadata-safe package should be flagged auto-safe');
        self::assertStringContainsString('review', $listing, 'the spammy package should be flagged for review');
        self::assertStringContainsString('readme', $listing, 'the spam package has a README so its readme score should show');
        self::assertGreaterThanOrEqual(2, $crawler->filter('.packages .badge')->count());
    }

    public function testViewVendor(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $this->store($package);

        $crawler = $this->client->request('GET', '/packages/test/');
        self::assertResponseIsSuccessful();

        $auditLink = $crawler->filter('a[href*="transparency-log"]');
        self::assertCount(1, $auditLink);
        self::assertStringContainsString('vendor=test', (string) $auditLink->attr('href'));
        self::assertStringContainsString('noindex', (string) $auditLink->attr('rel'));
    }

    #[DataProvider('provideAliasRedirects')]
    public function testViewPackageAliasRedirects(string $url, string $expectedLocation): void
    {
        $this->client->request('GET', $url);
        self::assertResponseRedirects($expectedLocation);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function provideAliasRedirects(): iterable
    {
        yield ['/p/test/pkg', '/packages/test/pkg'];
        yield ['/p/test', '/packages/test/'];
        yield ['/packages/test/pkg/', '/packages/test/pkg'];
        yield ['/packages/test.dot/pkg.dot/', '/packages/test.dot/pkg.dot'];
    }

    #[DataProvider('provideDotSegmentAliases')]
    public function testViewPackageAliasRejectsDotSegments(string $url): void
    {
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideDotSegmentAliases(): iterable
    {
        yield ['/packages/test/../'];
        yield ['/packages/test/./'];
        yield ['/packages/../test/'];
        yield ['/p/../test'];
        yield ['/p/..'];
    }

    public function testEdit(): void
    {
        $projectRoot = GitRepositoryBuilder::createTempDir('package-edit-test');
        $builder = new GitRepositoryBuilder($projectRoot.'/work');
        $builder->commit(['composer.json' => '{"name":"test/pkg"}']);
        $builder->publish($projectRoot, 'pkg.git');
        VcsRepositoryFactory::$httpDownloaderFactory = static fn (): GitHttpBackendDownloader => new GitHttpBackendDownloader($projectRoot);

        $user = self::createUser();
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$user]);

        $this->store($user, $package);

        $this->client->loginUser($user);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertSame('example.com/test/pkg', $crawler->filter('.canonical')->text());

        $form = $crawler->selectButton('Edit')->form();
        $crawler = $this->client->submit($form);

        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Update')->form(['form[repository]' => GitHttpBackendDownloader::BASE_URL.'pkg.git']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSame('8.8.8.8/pkg.git', $crawler->filter('.canonical')->text());

        new Filesystem()->remove($projectRoot);
    }

    public function testEditKeepsTheRemoteIdsOfTheNewRepository(): void
    {
        $downloader = new GitHttpBackendDownloader(sys_get_temp_dir());
        $downloader->interceptor = static fn (string $url): ComposerResponse => match ($url) {
            'https://api.github.com/repos/acme/moved' => new ComposerResponse(['url' => $url], 200, [], (string) json_encode([
                'id' => 123, 'owner' => ['id' => 456, 'login' => 'acme'], 'name' => 'moved', 'html_url' => 'https://github.com/acme/moved', 'default_branch' => 'main',
            ])),
            'https://api.github.com/repos/acme/moved/contents/composer.json?ref=main' => new ComposerResponse(['url' => $url], 200, [], (string) json_encode([
                'encoding' => 'base64', 'content' => base64_encode('{"name":"test/pkg"}'),
            ])),
            'https://api.github.com/repos/acme/moved/commits/main' => new ComposerResponse(['url' => $url], 200, [], (string) json_encode([
                'commit' => ['committer' => ['date' => '2026-01-01T00:00:00Z']],
            ])),
            'https://api.github.com/repos/acme/moved/tags?per_page=100' => new ComposerResponse(['url' => $url], 200, [], '[]'),
            'https://api.github.com/repos/acme/moved/git/refs/heads?per_page=100' => new ComposerResponse(['url' => $url], 200, [], (string) json_encode([
                ['ref' => 'refs/heads/main', 'object' => ['sha' => str_repeat('a', 40)]],
            ])),
            default => new ComposerResponse(['url' => $url], 404, [], '{}'),
        };
        VcsRepositoryFactory::$httpDownloaderFactory = static fn (): GitHttpBackendDownloader => $downloader;

        $user = self::createUser();
        $package = self::createPackage('test/pkg', 'https://github.com/old/pkg', maintainers: [$user]);
        $package->setRemoteId('github.com/1', '2');
        $this->store($user, $package);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/packages/test/pkg/edit');
        $this->client->submit($crawler->selectButton('Update')->form(['form[repository]' => 'https://github.com/acme/moved']));
        self::assertResponseRedirects();

        $em = self::getEM();
        $em->clear();
        $package = $em->find(Package::class, $package->getId());
        self::assertNotNull($package);
        self::assertSame('github.com/123', $package->getRemoteId());
        self::assertSame('456', $package->remoteOwnerId);

        $record = $em->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::CanonicalUrlChanged->value, 'packageId' => $package->getId()]);
        self::assertNotNull($record);
        self::assertSame('2', $record->attributes['remote_owner_id_from']);
        self::assertSame('456', $record->attributes['remote_owner_id_to']);
    }

    public function testCreateMaintainer(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $newMaintainer = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner]);

        $this->store($owner, $newMaintainer, $package);

        $this->client->loginUser($owner);

        $this->assertFalse($package->isMaintainer($newMaintainer));

        $crawler = $this->client->request('GET', '/packages/test/pkg');

        $form = $crawler->filter('[name="add_maintainer_form"]')->form();
        $form->setValues([
            'add_maintainer_form[user]' => 'maintainer',
        ]);

        $this->client->enableProfiler(); // This is required in 7.3.4 to assert emails were sent, see https://github.com/symfony/symfony/issues/61873
        $this->client->submit($form);

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', $newMaintainer->getEmail());

        $this->assertEmailHeaderSame($email, 'Subject', 'You have been invited to maintain test/pkg');
        $this->assertEmailTextBodyContains($email, '/packages/test/pkg/maintainer-invitation');

        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('maintainer has been invited to maintain test/pkg', $crawler->filter('.flash-container')->text());
        $this->assertStringContainsString('maintainer', $crawler->filter('.pending-maintainer-invitations')->text());

        $em = self::getEM();
        $em->clear();

        $maintainer = $em->getRepository(User::class)->find($newMaintainer->getId());
        $package = $em->getRepository(Package::class)->find($package->getId());

        $this->assertFalse($package->isMaintainer($maintainer), 'the user only becomes a maintainer after accepting');
        $this->assertNotNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $maintainer));

        $auditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerInvited->value,
            'packageId' => $package->getId(),
            'actorId' => $owner->getId(),
        ]);
        $this->assertNotNull($auditRecord);
    }

    public function testRemoveMaintainer(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner, $maintainer]);

        $this->store($owner, $maintainer, $package);

        $this->client->loginUser($owner);

        $this->assertTrue($package->isMaintainer($maintainer));

        $crawler = $this->client->request('GET', '/packages/test/pkg');

        $form = $crawler->filter('[name="remove_maintainer_form"]')->form();
        $form->setValues([
            'remove_maintainer_form[user]' => $maintainer->getId(),
        ]);

        $this->client->enableProfiler();
        $this->client->submit($form);

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', $maintainer->getEmail());

        $this->assertResponseRedirects('/packages/test/pkg');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $em = self::getEM();
        $em->clear();

        $maintainer = $em->getRepository(User::class)->find($maintainer->getId());
        $package = $em->getRepository(Package::class)->find($package->getId());

        $this->assertFalse($package->isMaintainer($maintainer));

        $auditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::MaintainerRemoved->value,
            'packageId' => $package->getId(),
            'actorId' => $owner->getId(),
        ]);

        $this->assertNotNull($auditRecord);
    }

    #[TestWith(['inactive', 'The user could not be found.', false])]
    #[TestWith(['existing', 'existing is already a test/pkg maintainer.', false])]
    #[TestWith(['newbie', 'Too many maintainer additions, try again later.', true])]
    public function testCreateMaintainerRefusals(string $username, string $flash, bool $rateLimited): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $existing = self::createUser('existing', 'existing@example.org');
        $inactive = self::createUser('inactive', 'inactive@example.org', enabled: false);
        $newbie = self::createUser('newbie', 'newbie@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner, $existing]);
        $this->store($owner, $existing, $inactive, $newbie, $package);
        if ($rateLimited) {
            self::redisCache()->set('maintainer-add:user:'.$newbie->getId(), 20);
        }

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('[name="add_maintainer_form"]')->form();
        $form->setValues(['add_maintainer_form[user]' => $username]);

        $this->client->enableProfiler();
        $this->client->submit($form);

        $this->assertEmailCount(0);
        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString($flash, $crawler->filter('.flash-container')->text());

        $em = self::getEM();
        $em->clear();
        $this->assertCount(2, $em->getRepository(Package::class)->find($package->getId())->getMaintainers());
    }

    public function testCreateMaintainerIsHiddenAtTheMaintainerLimit(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $maintainers = [$owner];
        for ($i = 1; $i < Package::MAX_MAINTAINERS; ++$i) {
            $maintainers[] = self::createUser('maintainer'.$i, 'maintainer'.$i.'@example.org');
        }
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: $maintainers);
        $this->store($package, ...$maintainers);

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $this->assertCount(0, $crawler->filter('[name="add_maintainer_form"]'));
        $this->assertCount(1, $crawler->filter('[name="remove_maintainer_form"]'));
    }

    public function testMaintainerLimitsAreEnforcedWhenTheFormIsStale(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $other = self::createUser('other', 'other@example.org');
        $newbie = self::createUser('newbie', 'newbie@example.org');
        $maintainers = [$owner, $other];
        for ($i = 2; $i < Package::MAX_MAINTAINERS - 1; ++$i) {
            $maintainers[] = self::createUser('maintainer'.$i, 'maintainer'.$i.'@example.org');
        }
        $late = self::createUser('late', 'late@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: $maintainers);
        $this->store($newbie, $late, $package, ...$maintainers);

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $addForm = $crawler->filter('[name="add_maintainer_form"]')->form();
        $addForm->setValues(['add_maintainer_form[user]' => 'newbie']);

        // the package fills up between rendering the form and submitting it
        $package = self::getEM()->getRepository(Package::class)->find($package->getId());
        $package->addMaintainer(self::getEM()->getRepository(User::class)->find($late->getId()));
        self::getEM()->flush();

        $this->client->submit($addForm);
        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('A package can have at most 10 maintainers.', $crawler->filter('.flash-container')->text());

        $em = self::getEM();
        $em->clear();
        $this->assertCount(Package::MAX_MAINTAINERS, $em->getRepository(Package::class)->find($package->getId())->getMaintainers());
    }

    public function testRemovingTheLastMaintainerIsRefused(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $other = self::createUser('other', 'other@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner, $other]);
        $this->store($owner, $other, $package);

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $removeForm = $crawler->filter('[name="remove_maintainer_form"]')->form();
        $removeForm->setValues(['remove_maintainer_form[user]' => (string) $owner->getId()]);

        // the other maintainer leaves between rendering the form and submitting it
        $package = self::getEM()->getRepository(Package::class)->find($package->getId());
        $package->getMaintainers()->removeElement(self::getEM()->getRepository(User::class)->find($other->getId()));
        self::getEM()->flush();

        $this->client->submit($removeForm);
        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('A package must keep at least one maintainer.', $crawler->filter('.flash-container')->text());
        $this->assertCount(0, $crawler->filter('[name="remove_maintainer_form"]'));

        $em = self::getEM();
        $em->clear();
        $this->assertCount(1, $em->getRepository(Package::class)->find($package->getId())->getMaintainers());
    }

    public function testAdminCanRemoveTheLastMaintainer(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $owner = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner]);
        $this->store($admin, $owner, $package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $removeForm = $crawler->filter('[name="remove_maintainer_form"]')->form();
        $removeForm->setValues(['remove_maintainer_form[user]' => (string) $owner->getId()]);
        $this->client->submit($removeForm);

        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('test/pkg has no maintainers now.', $crawler->filter('.flash-container')->text());

        $em = self::getEM();
        $em->clear();
        $this->assertCount(0, $em->getRepository(Package::class)->find($package->getId())->getMaintainers());
    }

    #[TestWith(['/packages/test/pkg/maintainers/'])]
    #[TestWith(['/packages/test/pkg/maintainers/delete'])]
    public function testMaintainerChangesAreDeniedOnSuppressedPackages(string $path): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $other = self::createUser('other', 'other@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner, $other]);
        $package->freeze(PackageFreezeReason::Spam);
        $this->store($owner, $other, $package);

        $this->client->loginUser($owner);
        $this->client->request('POST', $path);
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * The request carries no valid form, so a 400 means that the deletion itself was authorized.
     *
     * @param list<string> $roles
     */
    #[TestWith([PackageFreezeReason::Spam, [], 403])]
    #[TestWith([PackageFreezeReason::Malware, [], 403])]
    #[TestWith([PackageFreezeReason::Gone, [], 400])]
    #[TestWith([PackageFreezeReason::Malware, ['ROLE_DELETE_PACKAGES'], 400])]
    public function testOnlyAdminsCanDeleteSuppressedPackages(PackageFreezeReason $reason, array $roles, int $expectedStatus): void
    {
        $owner = self::createUser('owner', 'owner@example.org', roles: $roles);
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner]);
        $package->freeze($reason);
        $this->store($owner, $package);

        $this->client->loginUser($owner);
        $this->client->request('DELETE', '/packages/test/pkg');
        self::assertResponseStatusCodeSame($expectedStatus);
    }

    public function testDeleteBlockedPageIsNotShownForSuppressedPackages(): void
    {
        $owner = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$owner]);
        $package->freeze(PackageFreezeReason::Spam);
        $this->store($owner, $package);

        $this->client->loginUser($owner);
        $this->client->request('GET', '/packages/test/pkg/delete');
        self::assertResponseRedirects('/packages/test/pkg');
    }

    public function testTransferPackage(): void
    {
        $john = self::createUser('john', 'john@example.org');
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$john, $alice]);

        $this->store($john, $alice, $bob, $package);

        $this->client->loginUser($john);

        $this->assertTrue($package->isMaintainer($john));
        $this->assertTrue($package->isMaintainer($alice));
        $this->assertFalse($package->isMaintainer($bob));

        $crawler = $this->client->request('GET', '/packages/test/pkg');

        $form = $crawler->filter('[name="transfer_package_form"]')->form();
        $form->setValues([
            'transfer_package_form[maintainers][0]' => 'alice',
            'transfer_package_form[maintainers][1]' => 'bob',
        ]);

        $this->client->submit($form);

        $this->assertResponseRedirects('/packages/test/pkg');

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', $bob->getEmail());
        $this->assertEmailHeaderSame($email, 'Subject', 'You have been invited to maintain test/pkg');

        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $flashes = $crawler->filter('.flash-container')->text();
        $this->assertStringContainsString('Removed maintainers: john', $flashes);
        $this->assertStringContainsString('Invited maintainers: bob', $flashes);

        $em = self::getEM();
        $em->clear();

        $package = $em->getRepository(Package::class)->find($package->getId());
        $this->assertNotNull($package);

        // john is removed right away, bob only becomes a maintainer after accepting
        $maintainerIds = array_map(static fn (User $user) => $user->getId(), $package->getMaintainers()->toArray());
        $this->assertSame([$alice->getId()], array_values($maintainerIds));
        $this->assertNotNull($em->getRepository(MaintainerInvitation::class)->findOneByPackageAndUser($package, $em->getRepository(User::class)->find($bob->getId())));

        $auditRecord = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PackageTransferred->value,
            'packageId' => $package->getId(),
        ]);

        $this->assertNotNull($auditRecord, 'Audit record not found');
        $this->assertSame(['alice'], array_map(static fn (array $user) => $user['username'], $auditRecord->attributes['current_maintainers']));
    }

    #[TestWith([false, ['alice']])]
    #[TestWith([true, []])]
    public function testAdminTransferInvitesTheNewMaintainers(bool $removeCurrentMaintainersNow, array $expectedMaintainers): void
    {
        $admin = self::createUser('pkgadmin', 'pkgadmin@example.org', roles: ['ROLE_EDIT_PACKAGES']);
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$alice]);
        $this->store($admin, $alice, $bob, $package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('[name="transfer_package_form"]')->form();
        $form->setValues(['transfer_package_form[maintainers][0]' => 'bob']);
        if ($removeCurrentMaintainersNow) {
            $form['transfer_package_form[removeCurrentMaintainersNow]']->tick();
        }
        $this->client->submit($form);

        $this->assertResponseRedirects('/packages/test/pkg');

        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $this->assertNotNull($package);
        $this->assertSame($expectedMaintainers, array_values(array_map(static fn (User $user) => $user->getUsername(), $package->getMaintainers()->toArray())));
        $invitations = $em->getRepository(MaintainerInvitation::class)->findByPackage($package);
        $this->assertSame(['bob'], array_map(static fn (MaintainerInvitation $invitation) => $invitation->user->getUsername(), $invitations));
        $this->assertSame($removeCurrentMaintainersNow ? [] : [$alice->getId()], $invitations[0]->maintainerIdsToRemove);
    }

    public function testMaintainersDoNotSeeTheRemoveNowOption(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$alice]);
        $this->store($alice, $package);

        $this->client->loginUser($alice);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $this->assertCount(1, $crawler->filter('[name="transfer_package_form"]'));
        $this->assertCount(0, $crawler->filter('[name="transfer_package_form[removeCurrentMaintainersNow]"]'));
    }

    public function testTransferPackageToOnlyNewUsersWaitsForAnAcceptance(): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$alice]);
        $this->store($alice, $bob, $package);

        $this->client->loginUser($alice);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        $form = $crawler->filter('[name="transfer_package_form"]')->form();
        $form->setValues(['transfer_package_form[maintainers][0]' => 'bob']);

        $this->client->enableProfiler();
        $this->client->submit($form);

        $this->assertResponseRedirects('/packages/test/pkg');
        $this->assertEmailCount(1);
        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('alice will be removed when the first invited maintainer accepts', $crawler->filter('.flash-container')->text());
        $this->assertStringContainsString('Pending transfer: alice will be removed', $crawler->filter('.pending-maintainer-invitations')->text());

        // alice stays until bob accepts
        $em = self::getEM();
        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $this->assertSame(['alice'], array_values(array_map(static fn (User $user) => $user->getUsername(), $package->getMaintainers()->toArray())));

        $this->client->loginUser($bob);
        $crawler = $this->client->request('GET', '/packages/test/pkg/maintainer-invitation');
        $this->assertStringContainsString('the current maintainer (alice) will be removed', $crawler->filter('.pending-transfer')->text());
        $this->client->submit($crawler->selectButton('Accept invitation')->form());
        $this->assertResponseRedirects('/packages/test/pkg');

        $em->clear();
        $package = $em->getRepository(Package::class)->find($package->getId());
        $this->assertSame(['bob'], array_values(array_map(static fn (User $user) => $user->getUsername(), $package->getMaintainers()->toArray())));
        $record = $em->getRepository(AuditRecord::class)->findOneBy([
            'type' => AuditLogEventType::PackageTransferred->value,
            'packageId' => $package->getId(),
            'actorId' => $bob->getId(),
        ]);
        $this->assertNotNull($record);
        $this->assertSame(['id' => $alice->getId(), 'username' => 'alice'], $record->attributes['invited_by']);
    }

    #[TestWith(['does_not_exist', 'value is not a valid username'])]
    #[TestWith([null, 'at least one maintainer must be specified'])]
    #[TestWith(['carol', 'Too many maintainer additions, try again later'])]
    public function testTransferPackageReturnsValidationError(?string $value, string $message): void
    {
        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org', enabled: false);
        $carol = self::createUser('carol', 'carol@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$alice]);

        $this->store($alice, $bob, $carol, $package);
        self::redisCache()->set('maintainer-add:user:'.$carol->getId(), 20);

        $this->client->loginUser($alice);

        $crawler = $this->client->request('GET', '/packages/test/pkg');

        $form = $crawler->filter('[name="transfer_package_form"]')->form();
        $form->setValues([
            'transfer_package_form[maintainers][0]' => $value,
        ]);

        $this->client->submit($form);

        $this->assertResponseRedirects('/packages/test/pkg');
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        $elements = $crawler->filter('.flash-container .alert-error');
        $this->assertCount(1, $elements);
        $text = $elements->text();
        $this->assertStringContainsStringIgnoringCase($message, $text);
        $this->assertEmailCount(0);
        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Package::class)->find($package->getId());
        $this->assertNotNull($reloaded);
        $this->assertSame(['alice'], array_values(array_map(static fn (User $user): string => $user->getUsername(), $reloaded->getMaintainers()->toArray())));
    }

    #[TestWith([null, null, 200])]
    #[TestWith([null, 'auto_missing', 200])]
    #[TestWith([null, 'maintainer', 200])]
    #[TestWith([null, 'admin', 200])]
    #[TestWith([null, 'hidden', 404])]
    #[TestWith(['maintainer', 'hidden', 200])]
    #[TestWith(['admin', 'hidden', 200])]
    public function testViewPackageVersionRespectsHiddenVisibility(?string $actor, ?string $reason, int $expectedStatus): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);
        $version = self::createVersion($package, '1.0.0');
        if ($reason !== null) {
            $version->setSoftDeletedAt(new \DateTimeImmutable());
            $version->setDeletionReason(VersionDeletionReason::from($reason));
        }
        $this->store($maintainer, $admin, $package, $version);

        match ($actor) {
            'maintainer' => $this->client->loginUser($maintainer),
            'admin' => $this->client->loginUser($admin),
            null => null,
        };

        $this->client->request('GET', '/versions/'.$version->getId().'.json');
        self::assertResponseStatusCodeSame($expectedStatus);

        if ($expectedStatus === 404) {
            $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertSame('error', $payload['status'] ?? null);
        }
    }

    public function testVersionsMatchingConstraint(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $branch = self::createVersion($package, 'dev-main', defaultBranch: true);
        $branch->setExtra(['branch-alias' => ['dev-main' => '2.x-dev']]);
        $this->store($package, $branch, self::createVersion($package, '1.0.0'), self::createVersion($package, '2.0.0'), self::createVersion($package, '2.1.0'), self::createVersion($package, '2.2.0-beta1'));

        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => '^2.0']);
        self::assertResponseIsSuccessful();
        self::assertSame(['constraint' => '^2.0', 'versions' => ['2.1.0', '2.0.0']], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertStringContainsString('s-maxage=300', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => '^2.0@dev']);
        self::assertResponseIsSuccessful();
        self::assertSame(['dev-main', '2.2.0-beta1', '2.1.0', '2.0.0'], json_decode((string) $this->client->getResponse()->getContent(), true)['versions']);
    }

    #[TestWith(['not a constraint', 400])]
    #[TestWith(['', 400])]
    public function testVersionsMatchingRejectsBadConstraints(string $constraint, int $expectedStatus): void
    {
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg');
        $this->store($package, self::createVersion($package, '1.0.0'));

        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => $constraint]);
        self::assertResponseStatusCodeSame($expectedStatus);
        self::assertSame('error', json_decode((string) $this->client->getResponse()->getContent(), true)['status']);
    }

    public function testVersionsMatchingOfUnknownPackageIsNotFound(): void
    {
        $this->client->request('GET', '/packages/test/missing/versions.json', ['constraint' => '*']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testVersionsMatchingOnlyListsHiddenVersionsToThoseWhoCanSeeThem(): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);
        $hidden = self::createVersion($package, '1.1.0');
        $hidden->setSoftDeletedAt(new \DateTimeImmutable());
        $hidden->setDeletionReason(VersionDeletionReason::Hidden);
        $pulled = self::createVersion($package, '1.2.0');
        $pulled->setSoftDeletedAt(new \DateTimeImmutable());
        $pulled->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        $this->store($maintainer, $package, $hidden, $pulled, self::createVersion($package, '1.0.0'));

        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => '^1.0']);
        self::assertSame(['1.2.0', '1.0.0'], json_decode((string) $this->client->getResponse()->getContent(), true)['versions']);

        // the privileged URL must not be cacheable even for a visitor, or they could prime it
        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => '^1.0', 'hidden' => '1']);
        self::assertSame(['1.2.0', '1.0.0'], json_decode((string) $this->client->getResponse()->getContent(), true)['versions']);
        self::assertStringNotContainsString('s-maxage', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->loginUser($maintainer);
        $this->client->request('GET', '/packages/test/pkg/versions.json', ['constraint' => '^1.0']);
        self::assertSame(['1.2.0', '1.1.0', '1.0.0'], json_decode((string) $this->client->getResponse()->getContent(), true)['versions']);
        self::assertStringNotContainsString('s-maxage', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testVersionFilterUsesASeparateUrlForUsersWhoSeeHiddenVersions(): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);
        $this->store($maintainer, $package, ...array_map(static fn (int $minor): Version => self::createVersion($package, '1.'.$minor.'.0'), range(0, 5)));

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertSame('/packages/test/pkg/versions.json', $crawler->filter('.versions-filter input')->attr('data-url'));

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertSame('/packages/test/pkg/versions.json?hidden=1', $crawler->filter('.versions-filter input')->attr('data-url'));
    }

    public function testViewPackageVersionHiddenResponseIsNotSharedCached(): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);

        $hidden = self::createVersion($package, '1.0.0');
        $hidden->setSoftDeletedAt(new \DateTimeImmutable());
        $hidden->setDeletionReason(VersionDeletionReason::Hidden);

        $visibleVersion = self::createVersion($package, '1.1.0');

        $this->store($maintainer, $package, $hidden, $visibleVersion);

        // Hidden, served to authorized maintainer -> must NOT be shared-cacheable.
        $this->client->loginUser($maintainer);
        $this->client->request('GET', '/versions/'.$hidden->getId().'.json');
        self::assertResponseStatusCodeSame(200);
        $cacheControl = $this->client->getResponse()->headers->get('Cache-Control', '');
        self::assertStringNotContainsString('s-maxage', $cacheControl, 'Hidden version JSON must not advertise a shared-cache TTL');

        // Non soft deleted version, served to anonymous -> keeps shared cache. Confirms the
        // exemption above is Hidden-specific, not a blanket disable.
        $this->client->restart();
        $this->client->request('GET', '/versions/'.$visibleVersion->getId().'.json');
        self::assertResponseStatusCodeSame(200);
        $cacheControl = $this->client->getResponse()->headers->get('Cache-Control', '');
        self::assertStringContainsString('s-maxage=86400', $cacheControl);
    }

    /**
     * Admins can hide a version that is already soft-deleted as gone-from-upstream or
     * maintainer-pulled; admin-pulled and already-hidden rows must be recovered first.
     */
    #[TestWith([null, true, 200])]
    #[TestWith([VersionDeletionReason::AutoDeletedMissing, true, 200])]
    #[TestWith([VersionDeletionReason::DeletedByMaintainer, true, 200])]
    #[TestWith([VersionDeletionReason::DeletedByAdmin, false, 403])]
    #[TestWith([VersionDeletionReason::Hidden, false, 403])]
    public function testAdminHideVersionAllowedTransitions(?VersionDeletionReason $reason, bool $buttonShown, int $expectedStatus): void
    {
        $removedAt = new \DateTimeImmutable('2024-01-02 03:04:05');

        $maintainer = self::createUser('owner', 'owner@example.org');
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);

        $target = self::createVersion($package, '1.0.0');
        if ($reason !== null) {
            $target->setSoftDeletedAt($removedAt);
            $target->setDeletionReason($reason);
        }
        // A never-deleted version always renders a hide form, giving us a valid CSRF token even in
        // the cases where the target row must not offer one.
        $live = self::createVersion($package, '1.1.0');

        $this->store($maintainer, $admin, $package, $target, $live);
        $targetId = $target->getId();

        $this->loginWithAdvancedAccountProtection($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        self::assertSame(
            $buttonShown ? 1 : 0,
            $crawler->filter('li.version[data-version-id="1.0.0"] .hide-version')->count(),
            'hide button visibility for reason '.($reason?->value ?? 'none')
        );

        $token = $crawler->filter('li.version[data-version-id="1.1.0"] .hide-version input[name="_token"]')->attr('value');
        $this->client->request('POST', '/versions/'.$targetId.'/admin-hide', ['_token' => $token, 'reason' => 'spam']);
        self::assertResponseStatusCodeSame($expectedStatus);

        $em = self::getEM();
        $em->clear();
        $reloaded = $em->getRepository(Version::class)->find($targetId);
        self::assertNotNull($reloaded);

        if ($expectedStatus !== 200) {
            self::assertSame($reason, $reloaded->getDeletionReason(), 'rejected request must not change the reason');

            return;
        }

        self::assertSame(VersionDeletionReason::Hidden, $reloaded->getDeletionReason());
        self::assertSame('spam', $reloaded->getDeletionReasonText());
        self::assertNotNull($reloaded->getSoftDeletedAt());

        if ($reason !== null) {
            self::assertGreaterThan(
                $removedAt,
                $reloaded->getSoftDeletedAt(),
                'hiding an already soft-deleted version restamps it with the time of the hide'
            );
        }
    }

    public function testVersionActionsRejectAnInvalidCsrfToken(): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);
        $version = self::createVersion($package, '1.0.0');
        $this->store($maintainer, $package, $version);
        $versionId = $version->getId();

        $this->client->loginUser($maintainer);
        $this->client->request('DELETE', '/versions/'.$versionId, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('DELETE', '/versions/'.$versionId);
        self::assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        self::assertFalse(self::getEM()->getRepository(Version::class)->find($versionId)->isSoftDeleted());
    }

    public function testAdminHideVersionDeniedForMaintainer(): void
    {
        $maintainer = self::createUser('owner', 'owner@example.org');
        $package = self::createPackage('test/pkg', 'https://example.com/test/pkg', maintainers: [$maintainer]);
        $version = self::createVersion($package, '1.0.0');
        $version->setSoftDeletedAt(new \DateTimeImmutable());
        $version->setDeletionReason(VersionDeletionReason::AutoDeletedMissing);
        $this->store($maintainer, $package, $version);
        $versionId = $version->getId();

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.hide-version'), 'maintainers are never offered the hide action');

        $this->client->request('POST', '/versions/'.$versionId.'/admin-hide', ['_token' => 'x', 'reason' => 'spam']);
        self::assertResponseStatusCodeSame(403);

        self::getEM()->clear();
        self::assertSame(
            VersionDeletionReason::AutoDeletedMissing,
            self::getEM()->getRepository(Version::class)->find($versionId)->getDeletionReason()
        );
    }

    public function testUpdateHistoryDeniedWithoutUpdatePackagesRole(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $other = self::createUser('other', 'other@example.org', apiToken: 'api-token-2', safeApiToken: 'safe-api-token-2', githubId: '23456');
        $package = self::createPackage('test/pkg', 'https://example.org/pkg', maintainers: [$maintainer]);
        $this->store($maintainer, $other, $package);

        // anonymous is bounced to the login form
        $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseRedirects('http://localhost/login/');

        // a maintainer of the package is not enough: the PackageActions::Update voter grants them the
        // View Log toast, but the full history is staff-only
        $this->client->loginUser($maintainer);
        $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($other);
        $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseStatusCodeSame(403);
    }

    public function testUpdateHistoryListsOnlyThisPackagesUpdateJobs(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $otherPackage = self::createPackage('test/other', 'https://example.org/other');
        $this->store($admin, $package, $otherPackage);

        $older = $this->createUpdateJob($package, 'aaaa0000', '2026-08-01 10:00:00', ['status' => Job::STATUS_COMPLETED, 'message' => 'OLDER JOB MESSAGE']);
        $newer = $this->createUpdateJob($package, 'bbbb0000', '2026-08-02 10:00:00', ['status' => Job::STATUS_FAILED, 'message' => 'NEWER JOB MESSAGE']);
        $foreignPackageJob = $this->createUpdateJob($otherPackage, 'cccc0000', '2026-08-03 10:00:00', ['status' => Job::STATUS_COMPLETED, 'message' => 'OTHER PACKAGE MESSAGE']);

        // packageId is overloaded across job types - it holds a *user* id for githubuser:migrate - so a
        // job carrying this package's id under another type must not leak into the listing
        $foreignTypeJob = new Job('dddd0000', 'githubuser:migrate', ['id' => $package->getId(), 'old_scope' => 'a', 'new_scope' => 'b']);
        $foreignTypeJob->setPackageId($package->getId());
        $foreignTypeJob->setCreatedAt(new \DateTimeImmutable('2026-08-04 10:00:00'));
        $foreignTypeJob->complete(['status' => Job::STATUS_COMPLETED, 'message' => 'FOREIGN TYPE MESSAGE']);

        $this->store($older, $newer, $foreignPackageJob, $foreignTypeJob);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseIsSuccessful();

        $rows = $crawler->filter('tr[data-bs-toggle="collapse"]');
        self::assertCount(2, $rows);
        // the whole summary row is the trigger, not just a cell in it
        self::assertSame('#update-job-bbbb0000', $rows->first()->attr('data-bs-target'));
        self::assertCount(1, $crawler->filter('#update-job-bbbb0000'));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('OTHER PACKAGE MESSAGE', $html);
        self::assertStringNotContainsString('FOREIGN TYPE MESSAGE', $html);
        self::assertLessThan(
            strpos($html, 'OLDER JOB MESSAGE'),
            strpos($html, 'NEWER JOB MESSAGE'),
            'jobs should be listed newest first'
        );
    }

    public function testUpdateHistoryRendersLogAndEscapesResultJson(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($admin, $package);

        $job = $this->createUpdateJob($package, 'aaaa0000', '2026-08-01 10:00:00', [
            'status' => Job::STATUS_ERRORED,
            'message' => 'Update of test/pkg failed',
            'details' => '<pre>ok <span style="color:green;">done</span></pre>',
            'exceptionMsg' => '<script>alert(1)</script>',
        ]);
        $this->store($job);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();

        // the sanitized log HTML is rendered as HTML, not escaped
        self::assertStringContainsString('<span style="color:green;">done</span>', $html);
        // ..and only once, i.e. details is excluded from the result JSON block rather than duplicated
        self::assertSame(1, substr_count($html, 'color:green'));

        // the payload block is pretty printed, and autoescaped (hence &quot; rather than ")
        self::assertStringContainsString('&quot;force_dump&quot;: false', $html);

        // the JSON blocks are autoescaped, so an exception message cannot inject markup
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testUpdateHistoryHandlesQueuedJobWithNoResult(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($admin, $package);

        // no result at all, as for any job that has not completed yet
        $job = $this->createUpdateJob($package, 'aaaa0000', '2026-08-01 10:00:00');
        $this->store($job);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('tr[data-bs-toggle="collapse"]'));

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('No log output recorded for this job.', $html);
        self::assertStringContainsString('No result recorded yet.', $html);
    }

    public function testUpdateHistoryEmptyState(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $this->store($admin, $package);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg/update-history');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('.alert-info'));
        self::assertCount(0, $crawler->filter('tr[data-bs-toggle="collapse"]'));
    }

    public function testPackagePageShowsUpdateHistoryLinkOnlyToStaff(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $maintainer = self::createUser('maintainer', 'maintainer@example.org', apiToken: 'api-token-2', safeApiToken: 'safe-api-token-2', githubId: '23456');
        $package = self::createPackage('test/pkg', 'https://example.org/pkg', maintainers: [$maintainer]);
        $package->setUpdatedAt(new \DateTimeImmutable());
        $package->setCrawledAt(new \DateTimeImmutable());
        $version = self::createVersion($package, '1.0.0');
        $this->store($admin, $maintainer, $package, $version);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href$="/update-history"]'));

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href$="/update-history"]'));

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[href$="/update-history"]')->count());
    }

    public function testPackageStatsPageStillRendersForStaff(): void
    {
        // stats.html.twig includes version_list.html.twig without package/showUpdated, so the new link
        // must stay behind the showUpdated guard
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_UPDATE_PACKAGES']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());
        $version = self::createVersion($package, '1.0.0');
        $this->store($admin, $package, $version);

        $this->client->loginUser($admin);
        $this->client->request('GET', '/packages/test/pkg/stats');
        self::assertResponseIsSuccessful();
    }

    public function testPackagePageRendersEveryVersionWithItsDeletionState(): void
    {
        // the list is built from VersionListItem rather than full Version entities, so the
        // soft-delete state has to survive that projection - a partial load that silently
        // dropped it would render deleted versions as live ones
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());

        $versions = [];
        for ($i = 0; $i < 25; $i++) {
            $versions[] = self::createVersion($package, '1.0.'.$i);
        }
        $pulled = self::createVersion($package, '2.0.0');
        $pulled->setSoftDeletedAt(new \DateTimeImmutable('2026-02-03 04:05:06'));
        $pulled->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        $versions[] = $pulled;

        $this->store($package, ...$versions);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        $rendered = $crawler->filter('ul.versions li.version')->each(static fn ($li): string => (string) $li->attr('data-version-id'));
        self::assertCount(26, $rendered, 'every version must ship in the initial HTML, the list is only clipped by CSS');
        self::assertSame('2.0.0', $rendered[0]);
        self::assertContains('1.0.24', $rendered);
        self::assertContains('1.0.0', $rendered);

        self::assertCount(1, $crawler->filter('ul.versions li.version-soft-deleted'));
        self::assertSame(
            'Deleted by maintainer on 2026-02-03 04:05:06 UTC',
            $crawler->filter('ul.versions li.version-soft-deleted .deletion-alert')->attr('title')
        );
    }

    public function testPackagePageMalwareBannerForLiveFlaggedVersion(): void
    {
        $crawler = $this->requestPackagePageWithFlaggedVersion(null);

        self::assertCount(1, $crawler->filter('.alert-danger .bi-fire'));
        self::assertCount(0, $crawler->filter('.deleted-malware-notice'));
        self::assertCount(1, $crawler->filter('ul.versions .malware-alert'));
    }

    #[TestWith([VersionDeletionReason::DeletedByMaintainer])]
    #[TestWith([VersionDeletionReason::AutoDeletedMissing])]
    public function testPackagePageShowsSofterNoticeForRecentlyDeletedFlaggedVersions(VersionDeletionReason $reason): void
    {
        $deletedAt = new \DateTimeImmutable('-1 day');
        $crawler = $this->requestPackagePageWithFlaggedVersion($deletedAt, $reason);

        self::assertCount(0, $crawler->filter('.alert-danger .bi-fire'));
        $notice = $crawler->filter('.alert-warning.deleted-malware-notice');
        self::assertCount(1, $notice);
        self::assertStringContainsString('flagged as malware by Aikido', $notice->text());
        self::assertStringContainsString('will be removed on '.$deletedAt->modify('+7 days')->format('M j, Y'), $notice->text());
        self::assertCount(1, $crawler->filter('ul.versions .malware-alert'));
    }

    #[TestWith([VersionDeletionReason::DeletedByMaintainer])]
    #[TestWith([VersionDeletionReason::AutoDeletedMissing])]
    public function testPackagePageDropsMalwareNoticeAWeekAfterLastFlaggedVersionDeletion(VersionDeletionReason $reason): void
    {
        $crawler = $this->requestPackagePageWithFlaggedVersion(new \DateTimeImmutable('-8 days'), $reason);

        self::assertCount(0, $crawler->filter('.alert-danger .bi-fire'));
        self::assertCount(0, $crawler->filter('.deleted-malware-notice'));
        // the flag stays visible on the version itself for reference
        self::assertCount(1, $crawler->filter('ul.versions .malware-alert'));
    }

    public function testPackagePageKeepsMalwareNoticeWhileLatestStableIsDeletedFlaggedVersion(): void
    {
        // dev and pre-release versions above the flagged one do not supersede it
        $crawler = $this->requestPackagePageWithFlaggedVersion(new \DateTimeImmutable('-8 days'), cleanVersions: ['1.0.0', '1.1.0-beta1', 'dev-main']);

        self::assertCount(0, $crawler->filter('.alert-danger .bi-fire'));
        $notice = $crawler->filter('.alert-warning.deleted-malware-notice');
        self::assertCount(1, $notice);
        self::assertStringContainsString('flagged as malware by Aikido', $notice->text());
        self::assertStringNotContainsString('will be removed on', $notice->text());
        self::assertStringContainsString('until a newer stable version is released', $notice->text());
    }

    public function testPackagePageMalwareNoticeExpiresOnceANewerStableExists(): void
    {
        $deletedAt = new \DateTimeImmutable('-1 day');
        $crawler = $this->requestPackagePageWithFlaggedVersion($deletedAt, cleanVersions: ['1.0.0', '1.0.2']);

        $notice = $crawler->filter('.alert-warning.deleted-malware-notice');
        self::assertCount(1, $notice);
        self::assertStringContainsString('will be removed on '.$deletedAt->modify('+7 days')->format('M j, Y'), $notice->text());
    }

    public function testPackagePageMalwareBannerOnlyNamesSourcesFlaggingLiveVersions(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());
        $live = self::createVersion($package, '1.0.0');
        $deleted = self::createVersion($package, '1.0.1');
        $deleted->setSoftDeletedAt(new \DateTimeImmutable('-1 day'));
        $deleted->setDeletionReason(VersionDeletionReason::DeletedByMaintainer);
        $liveEntry = FilterListEntry::fromRemote(new RemoteFilterListEntry('test/pkg', '1.0.0', FilterLists::MALWARE, 'https://example.com/test/pkg', 'malware', FilterSources::AIKIDO));
        $deletedEntry = FilterListEntry::fromRemote(new RemoteFilterListEntry('test/pkg', '1.0.1', FilterLists::MALWARE, 'https://example.com/test/pkg', 'malware', FilterSources::PACKAGIST));

        $this->store($package, $live, $deleted, $liveEntry, $deletedEntry);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        $banner = $crawler->filter('.alert-danger:has(.bi-fire)');
        self::assertCount(1, $banner);
        self::assertStringContainsString('flagged as malware by Aikido!', $banner->text());
        self::assertStringNotContainsString('Packagist.org', $banner->text());
        self::assertCount(0, $crawler->filter('.deleted-malware-notice'));
        self::assertCount(2, $crawler->filter('ul.versions .malware-alert'));
    }

    /**
     * @param list<string> $cleanVersions
     */
    private function requestPackagePageWithFlaggedVersion(?\DateTimeImmutable $deletedAt, VersionDeletionReason $reason = VersionDeletionReason::DeletedByMaintainer, array $cleanVersions = ['1.0.0', '1.0.2']): Crawler
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());
        $clean = array_map(static fn (string $v): Version => self::createVersion($package, $v), $cleanVersions);
        $flagged = self::createVersion($package, '1.0.1');
        if (null !== $deletedAt) {
            $flagged->setSoftDeletedAt($deletedAt);
            $flagged->setDeletionReason($reason);
        }
        $entry = FilterListEntry::fromRemote(new RemoteFilterListEntry('test/pkg', '1.0.1', FilterLists::MALWARE, 'https://example.com/test/pkg', 'malware', FilterSources::AIKIDO));

        $this->store($package, ...$clean, ...[$flagged, $entry]);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    public function testPackagePageHidesHiddenVersionsFromNonStaff(): void
    {
        $admin = self::createUser('admin', 'admin@example.org', roles: ['ROLE_ADMIN']);
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());

        $visible = self::createVersion($package, '1.0.0');
        $hidden = self::createVersion($package, '1.1.0');
        $hidden->setSoftDeletedAt(new \DateTimeImmutable());
        $hidden->setDeletionReason(VersionDeletionReason::Hidden);

        $this->store($admin, $package, $visible, $hidden);

        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['1.0.0'],
            $crawler->filter('ul.versions li.version')->each(static fn ($li): string => (string) $li->attr('data-version-id'))
        );

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/packages/test/pkg');
        self::assertResponseIsSuccessful();
        self::assertSame(
            ['1.1.0', '1.0.0'],
            $crawler->filter('ul.versions li.version')->each(static fn ($li): string => (string) $li->attr('data-version-id'))
        );
    }

    public function testStatsJsonDoesNotExposeReleaseChart(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());
        $version = self::createVersion($package, '1.0.0');
        $this->store($package, $version);

        $this->client->request('GET', '/packages/test/pkg/stats.json');
        self::assertResponseIsSuccessful();

        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['downloads', 'versions', 'average', 'date'], array_keys($data));
        self::assertSame(['1.0.0'], $data['versions']);
    }

    public function testStatsPageReleaseChartIgnoresSoftDeletedDevAndPreStatsVersions(): void
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());

        $counted = self::createVersion($package, '1.0.0');
        $counted->setReleasedAt(new \DateTimeImmutable('2024-03-10'));
        $alsoCounted = self::createVersion($package, '1.0.1');
        $alsoCounted->setReleasedAt(new \DateTimeImmutable('2024-03-20'));
        $softDeleted = self::createVersion($package, '1.1.0');
        $softDeleted->setReleasedAt(new \DateTimeImmutable('2024-04-05'));
        $softDeleted->setSoftDeletedAt(new \DateTimeImmutable());
        $preStats = self::createVersion($package, '0.9.0');
        $preStats->setReleasedAt(new \DateTimeImmutable('2005-01-01'));
        $dev = self::createVersion($package, 'dev-main', releasedAt: new \DateTimeImmutable('2024-05-01'));

        $this->store($package, $counted, $alsoCounted, $softDeleted, $preStats, $dev);

        $this->client->request('GET', '/packages/test/pkg/stats');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'initReleaseStats(\'.js-release-stats\', {"2024-03":2},',
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testMajorVersionStatsSumsEveryVersionInTheSeries(): void
    {
        $this->createPackageWithDownloads();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json');

        self::assertSame(['2026-01-01', '2026-01-02'], $data['labels']);
        // 1.0.0 + 1.1.0 on the first day, 1.0.0 alone on the second; 1.9.x-dev must not be counted
        self::assertSame([15, 1], $data['values']['1']);
        self::assertSame([0, 7], $data['values']['2']);
        // 3.0.0 has a download row with empty data, so its series is still drawn, as zeroes
        self::assertSame([0, 0], $data['values']['3']);
        // 1.9.x-dev normalizes to 1.9.9999999.9999999-dev, so only development = 0 excludes it.
        // Keys are ints because json_decode casts numeric object keys.
        self::assertSame([1, 2, 3], array_keys($data['values']));
    }

    public function testSingleMajorVersionStatsSeriesByMinorAndSkipsVersionsWithoutDownloads(): void
    {
        $this->createPackageWithDownloads();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/1.json');

        self::assertSame(['2026-01-01', '2026-01-02'], $data['labels']);
        self::assertSame([10, 1], $data['values']['1.0']);
        self::assertSame([5, 0], $data['values']['1.1']);
        // 1.2.0 exists but has no download row, so it is not a series at all
        self::assertSame(['1.0', '1.1'], array_keys($data['values']));
    }

    public function testVersionStatsStillReturnsASingleSeries(): void
    {
        $this->createPackageWithDownloads();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/1.0.0.json');

        self::assertSame([10, 1], $data['values']['1.0.0']);
    }

    public function testPackageStatsReadsThePackageLevelDownloadRow(): void
    {
        $this->createPackageWithDownloads();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/all.json');

        self::assertSame(['2026-01-01', '2026-01-02'], $data['labels']);
        // the package row is stored independently of the version rows, so it is not their sum
        self::assertSame([20, 3], $data['values']['test/pkg']);
    }

    public function testMajorVersionStatsAveragesOverMultiDayBuckets(): void
    {
        $this->createPackageWithDownloads();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json', 'weekly');

        // both days fall in one weekly bucket, so each series is ceil(sum / 2), not the sum
        self::assertSame(['2026-01-01'], $data['labels']);
        self::assertSame([8], $data['values']['1']);
        self::assertSame([4], $data['values']['2']);
        self::assertSame([0], $data['values']['3']);
    }

    public function testMajorVersionStatsSkipsRowsWhoseDataIsNotAnArray(): void
    {
        $package = $this->createPackageWithDownloads();

        // a corrupt or NULL blob decodes to something that is not an array, which must not 500
        $this->setRawDownloadData($this->findVersion($package, '2.0.0')->getId(), Download::TYPE_VERSION, 'null');

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json');

        // the series is still drawn, just without any downloads in it
        self::assertSame([0, 0], $data['values']['2']);
    }

    public function testMajorVersionStatsIgnoresDownloadRowsPointingAtAnotherPackagesVersion(): void
    {
        $package = $this->createPackageWithDownloads();

        $other = self::createPackage('other/pkg', 'https://example.org/other');
        $other->setCrawledAt(new \DateTimeImmutable());
        $otherVersion = self::createVersion($other, '9.0.0');
        $this->store($other, $otherVersion);
        $this->store($this->createDownload($other, $otherVersion->getId(), Download::TYPE_VERSION, ['20260101' => 500]));

        // download.package_id is only written when the row is created, so it can end up pointing at
        // the wrong package; package_version is what decides whose chart a version appears in
        $this->getEM()->getConnection()->executeStatement(
            'UPDATE download SET package_id = :package WHERE id = :id AND type = :type',
            ['package' => $package->getId(), 'id' => $otherVersion->getId(), 'type' => Download::TYPE_VERSION]
        );

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json');

        self::assertArrayNotHasKey('9', $data['values']);
        self::assertSame([15, 1], $data['values']['1']);
    }

    public function testMajorVersionStatsKeepsVersionsWhoseDownloadRowHasNoPackageId(): void
    {
        $package = $this->createPackageWithDownloads();

        // package_version owns the relation, so a download row that never got a package_id (or got
        // a stale one) must still be counted rather than silently dropped from the chart
        $this->getEM()->getConnection()->executeStatement(
            'UPDATE download SET package_id = NULL WHERE id = :id AND type = :type',
            ['id' => $this->findVersion($package, '2.0.0')->getId(), 'type' => Download::TYPE_VERSION]
        );

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json');

        self::assertSame([0, 7], $data['values']['2']);
    }

    public function testMajorVersionStatsSkipsMalformedDataEntries(): void
    {
        $package = $this->createPackageWithDownloads();

        // an array value would otherwise count as 1 download, and a non-Ymd key would be stored and
        // then never read; the valid entry alongside them proves only the bad ones are dropped
        $this->setRawDownloadData(
            $this->findVersion($package, '2.0.0')->getId(),
            Download::TYPE_VERSION,
            '{"20260101": [1, 2], "foo": 500, "20260102": 9}'
        );
        $this->setRawDownloadData(
            $this->findVersion($package, '1.1.0')->getId(),
            Download::TYPE_VERSION,
            '{"20260101": "abc"}'
        );

        $data = $this->requestStatsJson('/packages/test/pkg/stats/major/all.json');

        self::assertSame([0, 9], $data['values']['2']);
        // 1.1.0 contributes nothing now, so the "1" series is just 1.0.0
        self::assertSame([10, 1], $data['values']['1']);
    }

    public function testVersionAndPackageStatsSurviveAMalformedDataEntry(): void
    {
        $package = $this->createPackageWithDownloads();

        // these two routes read the hydrated entity rather than the repository, so they need the
        // guard in the sum loop to avoid an "int + array" TypeError
        $this->setRawDownloadData(
            $this->findVersion($package, '2.0.0')->getId(),
            Download::TYPE_VERSION,
            '{"20260101": [1, 2], "20260102": 9}'
        );
        $this->setRawDownloadData($package->getId(), Download::TYPE_PACKAGE, '{"20260101": [1, 2], "20260102": 3}');
        // these routes load the entity, so the identity map has to go before they see the raw write
        $this->getEM()->clear();

        $data = $this->requestStatsJson('/packages/test/pkg/stats/2.0.0.json');
        self::assertSame([0, 9], $data['values']['2.0.0']);

        $data = $this->requestStatsJson('/packages/test/pkg/stats/all.json');
        self::assertSame([0, 3], $data['values']['test/pkg']);
    }

    public function testMajorVersionStatsValuesAreAlwaysAJsonObject(): void
    {
        $package = $this->createPackageWithDownloads();
        $zero = self::createVersion($package, '0.9.0');
        $this->store($zero);
        $this->store($this->createDownload($package, $zero->getId(), Download::TYPE_VERSION, ['20260101' => 4]));

        $this->client->request('GET', '/packages/test/pkg/stats/major/all.json?from=2026-01-01&to=2026-01-02&average=daily');
        self::assertResponseIsSuccessful();

        // series named 0, 1, ... are int keys in PHP, so without the cast json_encode emits a list
        self::assertStringContainsString('"values":{"0":', (string) $this->client->getResponse()->getContent());
    }

    private function findVersion(Package $package, string $version): Version
    {
        $found = $this->getEM()->getRepository(Version::class)->findOneBy(['package' => $package, 'version' => $version]);
        self::assertInstanceOf(Version::class, $found);

        return $found;
    }

    /**
     * Writes the json column directly, as the entity's array type cannot express a corrupt blob.
     */
    private function setRawDownloadData(int $id, int $type, string $json): void
    {
        $this->getEM()->getConnection()->executeStatement(
            'UPDATE download SET data = :data WHERE id = :id AND type = :type',
            ['data' => $json, 'id' => $id, 'type' => $type]
        );
    }

    private function createPackageWithDownloads(): Package
    {
        $package = self::createPackage('test/pkg', 'https://example.org/pkg');
        $package->setCrawledAt(new \DateTimeImmutable());

        $versions = [];
        foreach (['1.0.0', '1.1.0', '1.2.0', '2.0.0', '3.0.0', '1.9.x-dev'] as $version) {
            $versions[$version] = self::createVersion($package, $version);
        }

        $this->store($package, ...array_values($versions));

        $downloads = [
            '1.0.0' => ['20260101' => 10, '20260102' => 1],
            '1.1.0' => ['20260101' => 5],
            '2.0.0' => ['20260102' => 7],
            // would swamp the "1" series if development versions were not filtered out
            '1.9.x-dev' => ['20260101' => 1000],
            // a row that exists but carries no data at all
            '3.0.0' => [],
            // 1.2.0 deliberately gets no download row
        ];

        // deliberately not the sum of the version rows, so that mixing the two up is visible
        $rows = [$this->createDownload($package, $package->getId(), Download::TYPE_PACKAGE, ['20260101' => 20, '20260102' => 3])];
        foreach ($downloads as $version => $data) {
            $rows[] = $this->createDownload($package, $versions[$version]->getId(), Download::TYPE_VERSION, $data);
        }
        $this->store($rows);

        return $package;
    }

    /**
     * @param array<numeric-string, int> $data
     */
    private function createDownload(Package $package, int $id, int $type, array $data): Download
    {
        $download = new Download();
        $download->setId($id);
        $download->setType($type);
        $download->setPackage($package);
        $download->setData($data);
        $download->setLastUpdated(new \DateTimeImmutable());
        $download->computeSum();

        return $download;
    }

    /**
     * The date range is pinned so createDatePoints() yields exactly one Ymd key per label for the
     * daily average, which keeps the expected values plain sums.
     *
     * @return array{labels: list<string>, values: array<string, list<int>>, average: string}
     */
    private function requestStatsJson(string $path, string $average = 'daily'): array
    {
        $this->client->request('GET', $path.'?from=2026-01-01&to=2026-01-02&average='.$average);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function createUpdateJob(Package $package, string $id, string $createdAt, array $result = []): Job
    {
        $job = new Job($id, 'package:updates', [
            'id' => $package->getId(),
            'update_source_dist_url' => false,
            'delete_before' => false,
            'force_dump' => false,
            'source' => 'test',
        ]);
        $job->setPackageId($package->getId());
        $job->setCreatedAt(new \DateTimeImmutable($createdAt));
        if ($result !== []) {
            $job->complete($result);
        }

        return $job;
    }

    /**
     * /packages/list.json is streamed, so $client->getResponse()->getContent() returns false and the
     * body is only reachable via getInternalResponse(), which HttpKernelBrowser captures with ob_start().
     */
    private function requestListJson(string $query, string $method = 'GET'): string
    {
        $this->client->request($method, '/packages/list.json?'.$query);

        self::assertInstanceOf(StreamedJsonResponse::class, $this->client->getResponse());
        self::assertResponseIsSuccessful();

        return (string) $this->client->getInternalResponse()->getContent();
    }

    public function testListJsonWithFieldsStreamsByteIdenticalJson(): void
    {
        $withReplacement = self::createPackage('listvendor/abandoned', 'https://example.org/abandoned');
        $withReplacement->setType('library');
        $withReplacement->setAbandoned(true);
        $withReplacement->setReplacementPackage('other/pkg');
        $active = self::createPackage('listvendor/active', 'https://example.org/active');
        $active->setType('library');
        $this->store($withReplacement, $active);

        $body = $this->requestListJson('vendor=listvendor&fields[]=type&fields[]=abandoned');

        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringContainsString('s-maxage=300', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('X-Accel-Expires', '300');

        // StreamedJsonResponse defaults to the same encoding options as JsonResponse, so streaming
        // must not change a single byte of the payload - including the escaped slashes in names
        self::assertSame(
            json_encode(['packages' => [
                'listvendor/abandoned' => ['type' => 'library', 'abandoned' => 'other/pkg'],
                'listvendor/active' => ['type' => 'library', 'abandoned' => false],
            ]], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
            $body,
        );
        self::assertStringContainsString('listvendor/abandoned', $body);
    }

    public function testListJsonWithFieldsAndNoMatchesEmitsEmptyArray(): void
    {
        self::assertSame('{"packages":[]}', $this->requestListJson('vendor=nosuchvendor&fields[]=type'));
    }

    public function testListJsonEmitsPackageNamesAsJsonArray(): void
    {
        $packages = [];
        foreach (['listvendor/aaa', 'listvendor/abb', 'listvendor/bbb'] as $name) {
            $package = self::createPackage($name, 'https://example.org/'.$name);
            $package->setType('library');
            $packages[] = $package;
        }
        $this->store(...$packages);

        $body = $this->requestListJson('vendor=listvendor');

        self::assertSame(
            json_encode(['packageNames' => ['listvendor/aaa', 'listvendor/abb', 'listvendor/bbb']], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
            $body,
        );
    }

    public function testListJsonFilterEmitsJsonArrayNotObject(): void
    {
        $packages = [];
        foreach (['listvendor/aaa', 'listvendor/abb', 'listvendor/bbb'] as $name) {
            $package = self::createPackage($name, 'https://example.org/'.$name);
            $package->setType('library');
            $packages[] = $package;
        }
        $this->store(...$packages);

        // asserted on the raw string: a stray `yield $key => $name` would emit an object whose
        // json_decode() looks identical to the array's, so decoding here would hide the regression
        self::assertSame(
            json_encode(['packageNames' => ['listvendor/abb', 'listvendor/bbb']], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
            $this->requestListJson('vendor=listvendor&filter=listvendor/*bb'),
        );
    }

    public function testListJsonHeadRequestSkipsTheStreamEntirely(): void
    {
        $package = self::createPackage('listvendor/aaa', 'https://example.org/aaa');
        $package->setType('library');
        $this->store($package);

        self::assertSame('', $this->requestListJson('vendor=listvendor&fields[]=type', 'HEAD'));
    }

    /**
     * The unfiltered listing is the one the CDN fans out to every edge, so it is served from the
     * prebuilt blob rather than read and sorted out of Redis per request.
     */
    public function testUnfilteredListJsonServesThePrebuiltBlobGzipped(): void
    {
        $cache = self::getService(PackageListCache::class);
        $names = ['listvendor/aaa', 'listvendor/bbb'];
        $cache->write($names, 1);

        try {
            $this->client->request('GET', '/packages/list.json', [], [], ['HTTP_ACCEPT_ENCODING' => 'gzip, deflate']);

            $response = $this->client->getResponse();
            self::assertInstanceOf(Response::class, $response);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/json');
            self::assertResponseHeaderSame('Content-Encoding', 'gzip');
            // without Vary the CDN could hand this body to a client that never asked for gzip.
            // getVary() parses every Vary line; headers->get() would only return the first.
            self::assertContains('Accept-Encoding', $response->getVary());
            self::assertContains('Origin', $response->getVary(), 'the CORS Vary must survive');
            self::assertStringContainsString('s-maxage=300', (string) $response->headers->get('Cache-Control'));
            self::assertResponseHeaderSame('X-Accel-Expires', '300');

            $body = (string) $response->getContent();
            self::assertSame((string) \strlen($body), $response->headers->get('Content-Length'));
            self::assertSame(
                json_encode(['packageNames' => $names], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
                gzdecode($body),
            );
        } finally {
            $cache->clear();
        }
    }

    public function testUnfilteredListJsonDecompressesForClientsThatRefuseGzip(): void
    {
        $cache = self::getService(PackageListCache::class);
        $names = ['listvendor/aaa', 'listvendor/bbb'];
        $cache->write($names, 1);

        try {
            // q=0 explicitly refuses gzip, so the body has to go out plain
            $this->client->request('GET', '/packages/list.json', [], [], ['HTTP_ACCEPT_ENCODING' => 'gzip;q=0']);

            self::assertResponseIsSuccessful();
            self::assertFalse($this->client->getResponse()->headers->has('Content-Encoding'));
            self::assertSame(
                json_encode(['packageNames' => $names], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
                (string) $this->client->getResponse()->getContent(),
            );
        } finally {
            $cache->clear();
        }
    }

    public function testUnfilteredListJsonFallsBackToTheLivePathWithoutABlob(): void
    {
        $cache = self::getService(PackageListCache::class);
        $cache->clear();

        $package = self::createPackage('listvendor/fallback', 'https://example.org/fallback');
        $this->store($package);
        self::getService(ProviderManager::class)->insertPackage($package);

        try {
            $body = $this->requestListJson('');

            $decoded = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertContains('listvendor/fallback', $decoded['packageNames']);
        } finally {
            $cache->clear();
        }
    }

    public function testFilteredListJsonIgnoresTheBlob(): void
    {
        $cache = self::getService(PackageListCache::class);
        // a blob that does not match the DB at all, to prove the filtered branches never read it
        $cache->write(['blob/only'], 1);

        try {
            $providerManager = self::getService(ProviderManager::class);
            $packages = [];
            foreach (['listvendor/aaa', 'listvendor/bbb'] as $name) {
                $package = self::createPackage($name, 'https://example.org/'.$name);
                $package->setType('library');
                $packages[] = $package;
            }
            $this->store(...$packages);
            // the filter-only branch reads set:packages rather than the DB, and store() does not
            // go through the insert path that populates it
            foreach ($packages as $package) {
                $providerManager->insertPackage($package);
            }

            self::assertSame(
                json_encode(['packageNames' => ['listvendor/aaa', 'listvendor/bbb']], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
                $this->requestListJson('vendor=listvendor'),
            );
            self::assertSame(
                json_encode(['packageNames' => ['listvendor/bbb']], JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES),
                $this->requestListJson('filter=listvendor/bbb'),
            );
        } finally {
            $cache->clear();
        }
    }

    public function testRepositoryAdvisoriesAreShownAsReportedByTheMaintainer(): void
    {
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1');
        $advisory = new SecurityAdvisory(new RemoteSecurityAdvisory(
            'GHSA-1234-1234-1234',
            'Forms accept anything',
            'acme/forms',
            '<1.0.1',
            'https://github.com/acme/forms/security/advisories/GHSA-1234-1234-1234',
            null,
            new \DateTimeImmutable('2026-12-01'),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME,
            null,
        ), GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($package, $advisory);

        $crawler = $this->client->request('GET', '/packages/acme/forms/advisories');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Maintainer (via GitHub)', $crawler->filter('.security-advisories, body')->last()->text());
        self::assertStringNotContainsString('GitHubRepository', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('a[href="https://github.com/acme/forms/security/advisories/GHSA-1234-1234-1234"]:contains("GHSA-1234-1234-1234")'));
    }

    public function testMaintainersCanFetchRepositoryAdvisories(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1', [$maintainer]);
        $this->store($maintainer, $package);

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/acme/forms');
        $form = $crawler->filter('form[action="/packages/acme/forms/advisories/fetch"]');
        self::assertCount(1, $form);
        $token = $form->filter('input[name="token"]')->attr('value');

        $this->client->request('POST', '/packages/acme/forms/advisories/fetch', ['token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countRepositoryAdvisoryJobs());

        // a second fetch while the first is queued reuses it
        foreach ([1, 2] as $attempt) {
            $this->client->request('POST', '/packages/acme/forms/advisories/fetch', ['token' => $token]);
            self::assertResponseRedirects('/packages/acme/forms');
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString('will be fetched shortly', $crawler->filter('.alert-success')->text());
        }

        $jobs = $this->getEM()->getRepository(Job::class)->findBy(['type' => 'security:repository-advisory']);
        self::assertCount(1, $jobs);
        self::assertSame($package->getId(), $jobs[0]->getPackageId());
    }

    public function testOnlyMaintainersCanFetchRepositoryAdvisories(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $other = self::createUser('other', 'other@example.org', githubId: '23456');
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1', [$maintainer]);
        $this->store($maintainer, $other, $package, self::createPackage('acme/token', 'https://github.com/acme/token', 'github.com/2', [$other]));

        $this->client->request('POST', '/packages/acme/forms/advisories/fetch', ['token' => 'x']);
        self::assertResponseRedirects('/login/');

        $this->client->loginUser($other);
        $crawler = $this->client->request('GET', '/packages/acme/forms');
        self::assertCount(0, $crawler->filter('form[action="/packages/acme/forms/advisories/fetch"]'));

        $token = $this->fetchAdvisoriesToken();
        $this->client->request('POST', '/packages/acme/forms/advisories/fetch', ['token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countRepositoryAdvisoryJobs());
    }

    #[TestWith(['https://example.com/acme/forms', null, false, 0, 'only be fetched for packages hosted on GitHub'], 'not on GitHub')]
    #[TestWith(['https://github.com/acme/forms', null, false, 1, 'update it first'], 'repository id unknown')]
    #[TestWith(['https://github.com/acme/forms', 'github.com/1', true, 0, 'frozen package'], 'frozen')]
    public function testRepositoryAdvisoriesAreOnlyFetchedForUnfrozenPackagesOfAKnownGitHubRepository(string $url, ?string $remoteId, bool $frozen, int $buttons, string $error): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('acme/forms', $url, $remoteId, [$maintainer]);
        if ($frozen) {
            $package->freeze(PackageFreezeReason::Temporary);
        }
        $this->store($maintainer, $package, self::createPackage('acme/token', 'https://github.com/acme/token', 'github.com/2', [$maintainer]));

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/acme/forms');
        self::assertCount($buttons, $crawler->filter('form[action="/packages/acme/forms/advisories/fetch"]'));

        $token = $this->fetchAdvisoriesToken();
        $this->client->request('POST', '/packages/acme/forms/advisories/fetch', ['token' => $token]);
        self::assertResponseRedirects('/packages/acme/forms');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString($error, $crawler->filter('.alert-error')->text());
        self::assertSame(0, $this->countRepositoryAdvisoryJobs());
    }

    private function fetchAdvisoriesToken(): string
    {
        $token = $this->client->request('GET', '/packages/acme/token')->filter('form[action="/packages/acme/token/advisories/fetch"] input[name="token"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    private function countRepositoryAdvisoryJobs(): int
    {
        return $this->getEM()->getRepository(Job::class)->count(['type' => 'security:repository-advisory']);
    }

    public function testBlockedAdvisoriesAreOnlyShownToMaintainersAndAdmins(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $other = self::createUser('other', 'other@example.org', githubId: '23456');
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', githubId: '34567', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', maintainers: [$maintainer]);
        $blocked = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-aaaa-aaaa-aaaa', '<=1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $published = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-bbbb-bbbb-bbbb', '<1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($maintainer, $other, $admin, $package, $blocked, $published);

        foreach ([null, $other] as $user) {
            if (null !== $user) {
                $this->client->loginUser($user);
            }
            $crawler = $this->client->request('GET', '/packages/acme/forms/advisories');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('li:contains("Title of GHSA-aaaa-aaaa-aaaa")'));
            self::assertCount(1, $crawler->filter('li:contains("Title of GHSA-bbbb-bbbb-bbbb")'));

            $this->client->request('GET', '/security-advisories/'.$blocked->getPackagistAdvisoryId());
            self::assertResponseStatusCodeSame(404);
        }

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/acme/forms/advisories');
        $alert = $crawler->filter('li:contains("Title of GHSA-aaaa-aaaa-aaaa") .advisory-blocked');
        self::assertCount(1, $alert);
        self::assertStringContainsString(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, $alert->text());
        self::assertCount(0, $crawler->filter('li:contains("Title of GHSA-bbbb-bbbb-bbbb") .advisory-blocked'));
        self::assertCount(0, $crawler->filter('form[action*="/admin/security-advisories/"]'));

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/security-advisories/'.$blocked->getPackagistAdvisoryId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.advisory-blocked'));
        self::assertCount(1, $crawler->filter('form[action$="/unblock"]'));
    }

    public function testBlockedAdvisoriesAreLeftOutOfAVersionsAdvisories(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', maintainers: [$maintainer]);
        $version = self::createVersion($package, '1.0.0');
        $blocked = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-aaaa-aaaa-aaaa', '<=1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $published = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-bbbb-bbbb-bbbb', '<1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($maintainer, $package, $version, $blocked, $published);

        $this->client->loginUser($maintainer);
        $crawler = $this->client->request('GET', '/packages/acme/forms/advisories?version='.$version->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('li:contains("Title of GHSA-aaaa-aaaa-aaaa")'));
        self::assertCount(1, $crawler->filter('li:contains("Title of GHSA-bbbb-bbbb-bbbb")'));
    }

    public function testAdminsCanBlockAndUnblockAdvisories(): void
    {
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms');
        $advisory = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-bbbb-bbbb-bbbb', '<1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($admin, $package, $advisory);
        $id = $advisory->getPackagistAdvisoryId();

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/security-advisories/'.$id);
        $token = $crawler->filter('form[action$="/block"] input[name="token"]')->attr('value');

        $this->client->request('POST', '/admin/security-advisories/'.$id.'/block', ['token' => 'invalid', 'reason' => 'Disputed']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/security-advisories/'.$id.'/block', ['token' => $token, 'reason' => ' ']);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/admin/security-advisories/'.$id.'/block', ['token' => $token, 'reason' => 'Disputed by the maintainers']);
        self::assertResponseRedirects('/security-advisories/'.$id);

        $em = $this->getEM();
        $em->clear();
        $stored = $em->getRepository(SecurityAdvisory::class)->findOneBy(['packagistAdvisoryId' => $id]);
        self::assertNotNull($stored);
        self::assertSame('Disputed by the maintainers', $stored->getBlockedReason());
        self::assertSame([], $em->getRepository(SecurityAdvisory::class)->getAdvisoryIdsAndVersions(['acme/forms']));

        $edits = $em->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::SecurityAdvisoryEdited]);
        self::assertCount(1, $edits);
        self::assertEquals(['from' => null, 'to' => 'Disputed by the maintainers'], $edits[0]->attributes['changes']['blockedReason']);
        self::assertSame(['id' => $admin->getId(), 'username' => 'advisoryadmin'], $edits[0]->attributes['actor']);

        $this->client->request('POST', '/admin/security-advisories/'.$id.'/unblock', ['token' => $token]);
        self::assertResponseRedirects('/security-advisories/'.$id);
        $em->clear();
        self::assertFalse($em->getRepository(SecurityAdvisory::class)->findOneBy(['packagistAdvisoryId' => $id])?->isBlocked());
        self::assertCount(2, $em->getRepository(AuditRecord::class)->findBy(['type' => AuditLogEventType::SecurityAdvisoryEdited]));
    }

    public function testOnlyAdvisoryAdminsCanBlockAdvisories(): void
    {
        $user = self::createUser('maintainer', 'maintainer@example.org');
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', maintainers: [$user]);
        $advisory = new SecurityAdvisory($this->fixedVersionAdvisory('GHSA-bbbb-bbbb-bbbb', '<1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->store($user, $package, $advisory);

        $this->client->loginUser($user);
        $this->client->request('POST', '/admin/security-advisories/'.$advisory->getPackagistAdvisoryId().'/block', ['token' => 'x', 'reason' => 'Nope']);
        self::assertResponseStatusCodeSame(403);
    }

    private function fixedVersionAdvisory(string $id, string $affectedVersions): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $id,
            'Title of '.$id,
            'acme/forms',
            $affectedVersions,
            'https://github.com/advisories/'.$id,
            null,
            new \DateTimeImmutable('2026-12-01'),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            null,
            fixedVersions: ['1.5.0'],
        );
    }
}
