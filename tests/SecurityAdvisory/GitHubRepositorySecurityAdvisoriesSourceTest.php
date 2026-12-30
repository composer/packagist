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

namespace App\Tests\SecurityAdvisory;

use App\Entity\SecurityAdvisory;
use App\Model\ProviderManager;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\Severity;
use App\Service\FallbackGitHubAuthProvider;
use App\Tests\Fixtures\Fixtures;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GitHubRepositorySecurityAdvisoriesSourceTest extends TestCase
{
    use Fixtures;

    public function testOnlyExplicitGitHubRepositoryRootsCanDelegateAdvisories(): void
    {
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1');
        $client = new MockHttpClient([]);
        $source = $this->createSource($client);
        foreach (['https://github.com/Acme/Forms.git', 'https://github.com/acme/other/tree/main', 'https://github.com.example.org/acme/other', 'https://gitlab.com/acme/other'] as $url) {
            $package->setAdvisoryMonorepo('acme/previous', 42);
            $source->updateAdvisoryMonorepo($package, $url);
            self::assertNull($package->advisoryMonorepoId);
        }
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testFailedMonorepoChangeRevokesTheOldAssociationAndRetries(): void
    {
        $package = self::createPackage('acme/forms', 'https://github.com/acme/forms', 'github.com/1');
        $package->setAdvisoryMonorepo('acme/previous', 42);
        $package->monorepoAdvisoriesChangeKey = 'previous';
        $source = $this->createSource(new MockHttpClient([new MockResponse('', ['http_code' => 503]), $this->jsonResponse(['id' => 43])]));
        $source->updateAdvisoryMonorepo($package, 'https://github.com/acme/framework');
        self::assertNull($package->advisoryMonorepoId);
        self::assertNull($package->monorepoAdvisoriesChangeKey);
        $source->updateAdvisoryMonorepo($package, 'https://github.com/acme/framework');
        self::assertSame(43, $package->advisoryMonorepoId);
    }

    public function testParsesTheRepositoryAdvisories(): void
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.github.com/repositories/123/security-advisories?sort=updated&direction=desc&per_page=100', $url);

            return $this->jsonResponse([
                $this->advisory('GHSA-aaaa-aaaa-aaaa', 'CVE-2026-0001', [
                    ['composer', ' Acme/Forms ', '>= 4.0.0, < 4.17.1'],
                    ['composer', 'acme/forms', '>= 5.0.0, < 5.12.1'],
                    ['composer', 'acme/actions', '< 5.12.1'],
                    ['composer', 'acme/tables', '>= 3.0.0-RC1', '3.7.0'],
                ]),
            ]);
        });

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['acme/forms', 'acme/actions', 'acme/tables'], $collection->getPackageNames());

        $forms = $collection->getAdvisoriesForPackageName('acme/forms');
        $this->assertCount(1, $forms);
        $this->assertSame('GHSA-aaaa-aaaa-aaaa', $forms[0]->id);
        $this->assertSame('Advisory GHSA-aaaa-aaaa-aaaa', $forms[0]->title);
        $this->assertSame('>=4.0.0,<4.17.1|>=5.0.0,<5.12.1', $forms[0]->affectedVersions);
        $this->assertSame('https://github.com/acme/monorepo/security/advisories/GHSA-aaaa-aaaa-aaaa', $forms[0]->link);
        $this->assertSame('CVE-2026-0001', $forms[0]->cve);
        $this->assertSame('2026-11-28T21:47:45+00:00', $forms[0]->date->format(\DateTimeInterface::ATOM));
        $this->assertSame(SecurityAdvisory::PACKAGIST_ORG, $forms[0]->composerRepository);
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $forms[0]->source);
        $this->assertSame(Severity::HIGH, $forms[0]->severity);

        $this->assertSame('<5.12.1', $collection->getAdvisoriesForPackageName('acme/actions')[0]->affectedVersions);
        $this->assertSame('>=3.0.0-RC1,<3.7.0', $collection->getAdvisoriesForPackageName('acme/tables')[0]->affectedVersions);
    }

    /**
     * @param list<array{string, string|null}> $ranges
     */
    #[DataProviderExternal(GitHubSecurityAdvisoriesSourceTest::class, 'provideAdvisoryRanges')]
    public function testEachAdvisoryRangeUsesItsOwnPatchedVersion(array $ranges, string $expected, ?AdvisoryBlockReason $blockReason = null): void
    {
        $vulnerabilities = array_map(static fn (array $range): array => ['composer', 'acme/forms', $range[0], $range[1]], $ranges);
        // another package of the same advisory is capped on its own
        $vulnerabilities[] = ['composer', 'acme/actions', '>= 4.0', '4.2.1'];
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, $vulnerabilities),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertCount(1, $collection->getAdvisoriesForPackageName('acme/forms'));
        $this->assertSame($expected, $collection->getAdvisoriesForPackageName('acme/forms')[0]->affectedVersions);
        $this->assertSame($blockReason, $collection->getAdvisoriesForPackageName('acme/forms')[0]->getBlockReason());
        $this->assertSame('>=4.0,<4.2.1', $collection->getAdvisoriesForPackageName('acme/actions')[0]->affectedVersions);
    }

    public function testSplitsAnOpenEndedRangeBySeveralPatchedVersions(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/forms', '>= 4.9.0', '5.3.50, 5.7.12'],
                ['composer', 'acme/actions', '>= 4.9.0', '5.3.50, 5.7.12'],
                ['composer', 'acme/actions', '>= 3.0, < 3.9.2', '3.9.2'],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame('>=4.9.0,<5.3.50|>=5.4.0-dev,<5.7.12', $collection->getAdvisoriesForPackageName('acme/forms')[0]->affectedVersions);
        $this->assertSame('>=4.9.0,<5.3.50|>=5.4.0-dev,<5.7.12|>=3.0,<3.9.2', $collection->getAdvisoriesForPackageName('acme/actions')[0]->affectedVersions);
        $this->assertSame(['5.3.50', '5.7.12'], $collection->getAdvisoriesForPackageName('acme/forms')[0]->fixedVersions);
        $this->assertSame(['5.3.50', '5.7.12', '3.9.2'], $collection->getAdvisoriesForPackageName('acme/actions')[0]->fixedVersions);
        $this->assertNull($collection->getAdvisoriesForPackageName('acme/actions')[0]->getBlockReason());
    }

    public function testBlankPatchedVersionsAreNotFixedVersions(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/forms', '<= 2.0', ''],
                ['composer', 'acme/forms', '>= 3.0, < 3.1', ' , '],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame([], $collection->getAdvisoriesForPackageName('acme/forms')[0]->fixedVersions);
        $this->assertNull($collection->getAdvisoriesForPackageName('acme/forms')[0]->getBlockReason());
    }

    public function testKeepsTheSpaceBetweenTwoBoundsOfARange(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/forms', '>= 6.6.0.0 <=6.6.10.2', '6.6.10.3'],
                ['composer', 'acme/forms', '<=6.5.8.17', '6.5.8.18'],
            ]),
            $this->advisory('GHSA-bbbb-bbbb-bbbb', null, [
                ['composer', 'acme/actions', '>= 8.0.0 and < 8.1.1', '8.1.1'],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame('>=6.6.0.0 <=6.6.10.2|<=6.5.8.17', $collection->getAdvisoriesForPackageName('acme/forms')[0]->affectedVersions);
        $this->assertSame('>=8.0.0 <8.1.1', $collection->getAdvisoriesForPackageName('acme/actions')[0]->affectedVersions);
    }

    public function testHyphenRangesPerBranchMatchOnlyTheirBranches(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/core', '12.0.0-12.4.40, 13.0.0-13.4.22, 14.0.0', '12.4.41, 13.4.23, 14.0.1'],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $range = $collection->getAdvisoriesForPackageName('acme/core')[0]->affectedVersions;
        $this->assertSame('12.0.0 - 12.4.40|13.0.0 - 13.4.22|14.0.0', $range);

        $constraint = new VersionParser()->parseConstraints($range);
        foreach (['12.0.0', '12.4.40', '13.2.0', '14.0.0'] as $affected) {
            $this->assertTrue($constraint->matches(new Constraint('==', new VersionParser()->normalize($affected))), $affected.' should be affected');
        }
        foreach (['11.5.0', '12.4.41', '13.4.23', '14.0.1', '15.0.0'] as $fixed) {
            $this->assertFalse($constraint->matches(new Constraint('==', new VersionParser()->normalize($fixed))), $fixed.' should not be affected');
        }
    }

    public function testOnlyKeepsComposerPackagesOfTheAllowedVendorsWithARange(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/forms', '< 1.0'],
                ['composer', 'victim/framework', '< 99.0'],
                ['composer', ' Split/Forms ', '< 1.0'],
                ['composer', 'split/other', '< 1.0'],
                ['npm', 'acme/forms', '< 2.0'],
                ['composer', 'acme/unknown-range', null],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['ACME'], ['split/forms'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['acme/forms', 'split/forms'], $collection->getPackageNames());
        $this->assertSame('<1.0', $collection->getAdvisoriesForPackageName('acme/forms')[0]->affectedVersions);
    }

    public function testReportsTheGhsaAndCveAsAliases(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', 'CVE-2026-0001', [['composer', 'acme/forms', '< 1.0']]),
            $this->advisory('GHSA-bbbb-bbbb-bbbb', 'CVE-2026-0001', [['composer', 'acme/forms', '< 1.0']]),
            $this->advisory('GHSA-cccc-cccc-cccc', null, [['composer', 'acme/forms', '< 2.0']]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $forms = $collection->getAdvisoriesForPackageName('acme/forms');
        $this->assertCount(2, $forms);
        // a second advisory for the same CVE is kept as an alias of the first
        $this->assertSame('GHSA-aaaa-aaaa-aaaa', $forms[0]->id);
        $this->assertSame(['GHSA-aaaa-aaaa-aaaa', 'CVE-2026-0001', 'GHSA-bbbb-bbbb-bbbb'], $forms[0]->aliases);
        $this->assertSame('GHSA-cccc-cccc-cccc', $forms[1]->id);
        $this->assertSame(['GHSA-cccc-cccc-cccc'], $forms[1]->aliases);
    }

    public function testSkipsIgnoredCves(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', 'CVE-2024-36611', [['composer', 'acme/forms', '< 1.0']]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame([], $collection->getPackageNames());
    }

    public function testFollowsPagination(): void
    {
        $next = 'https://api.github.com/repositories/123/security-advisories?state=published&per_page=100&after=abc';
        $client = new MockHttpClient([
            $this->jsonResponse([$this->advisory('GHSA-aaaa-aaaa-aaaa', null, [['composer', 'acme/forms', '< 1.0']])], ['link' => '<'.$next.'>; rel="next"']),
            $this->jsonResponse([$this->advisory('GHSA-bbbb-bbbb-bbbb', null, [['composer', 'acme/forms', '< 2.0']])]),
        ]);

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(2, $client->getRequestsCount());
        $this->assertSame(['GHSA-aaaa-aaaa-aaaa', 'GHSA-bbbb-bbbb-bbbb'], array_map(static fn ($advisory) => $advisory->id, $collection->getAdvisoriesForPackageName('acme/forms')));
    }

    public function testAFailedPageFailsTheWholeFetch(): void
    {
        $next = 'https://api.github.com/repositories/123/security-advisories?after=abc';
        $client = new MockHttpClient([
            $this->jsonResponse([$this->advisory('GHSA-aaaa-aaaa-aaaa', null, [['composer', 'acme/forms', '< 1.0']])], ['link' => '<'.$next.'>; rel="next"']),
            new MockResponse('', ['http_code' => 502]),
        ]);

        // a partial list would remove the advisories of the missing pages
        $this->assertNull($this->createSource($client)->getAdvisories(123, ['acme']));
    }

    public function testAnUnexpectedResponseFailsTheFetch(): void
    {
        $client = new MockHttpClient($this->jsonResponse(['message' => 'Not Found']));

        $this->assertNull($this->createSource($client)->getAdvisories(123, ['acme']));
    }

    public function testSkipsAdvisoriesWithAnInvalidDate(): void
    {
        $invalid = $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [['composer', 'acme/forms', '< 1.0']]);
        $invalid['published_at'] = 'not-a-date';
        $client = new MockHttpClient($this->jsonResponse([
            $invalid,
            $this->advisory('GHSA-bbbb-bbbb-bbbb', null, [['composer', 'acme/forms', '< 2.0']]),
        ]));

        $collection = $this->createSource($client)->getAdvisories(123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['GHSA-bbbb-bbbb-bbbb'], array_map(static fn ($advisory) => $advisory->id, $collection->getAdvisoriesForPackageName('acme/forms')));
    }

    public function testOnlyImportsPublishedAdvisoriesAndReportsTheLatestPublicChange(): void
    {
        $draft = $this->advisory('GHSA-dddd-dddd-dddd', null, [['composer', 'acme/forms', '< 3.0']], 'draft', '2026-12-03T00:00:00Z');
        $withdrawn = $this->advisory('GHSA-wwww-wwww-wwww', null, [['composer', 'acme/forms', '< 2.0']], 'withdrawn', '2026-12-02T00:00:00Z');
        $published = $this->advisory('GHSA-pppp-pppp-pppp', null, [['composer', 'acme/forms', '< 1.0']], 'published', '2026-12-01T00:00:00Z');
        $client = new MockHttpClient($this->jsonResponse([$draft, $withdrawn, $published]));

        $result = $this->createSource($client)->getAdvisories(123, ['acme']);

        $this->assertNotNull($result);
        $this->assertSame(['GHSA-pppp-pppp-pppp'], array_map(static fn ($advisory) => $advisory->id, $result['advisories']->getAdvisoriesForPackageName('acme/forms')));
        // the same key the updater computes, so a withdrawal is noticed and the draft is not
        $this->assertSame('v6:GHSA-wwww-wwww-wwww@2026-12-02T00:00:00Z', $result['changeKey']);
        $this->assertSame($result['changeKey'], GitHubRepositorySecurityAdvisoriesSource::getChangeKey([$draft, $withdrawn, $published]));
        // every listed id is covered by the result, so the withdrawn one is removed and the draft has nothing to remove
        $this->assertSame(['GHSA-dddd-dddd-dddd', 'GHSA-wwww-wwww-wwww', 'GHSA-pppp-pppp-pppp'], $result['listedIds']);
        $this->assertSame('', GitHubRepositorySecurityAdvisoriesSource::getChangeKey([$draft]));
        $this->assertSame('', GitHubRepositorySecurityAdvisoriesSource::getChangeKey([]));
    }

    public function testTheCheckAndTheFetchAgreeWhenDraftsAreListedFirst(): void
    {
        $listing = [];
        for ($i = 0; $i < 25; ++$i) {
            $listing[] = $this->advisory(\sprintf('GHSA-dddd-dddd-%04d', $i), null, [['composer', 'acme/forms', '< 3.0']], 'draft', '2026-12-03T00:00:00Z');
        }
        $listing[] = $this->advisory('GHSA-pppp-pppp-pppp', null, [['composer', 'acme/forms', '< 1.0']]);

        $client = new MockHttpClient(function (string $method, string $url) use ($listing): MockResponse {
            $this->assertSame('https://api.github.com/repositories/123/security-advisories?sort=updated&direction=desc&per_page=20', $url);

            return $this->jsonResponse(\array_slice($listing, 0, 20));
        });
        $checkedKey = $this->createSource($client)->fetchChangeKey(123);

        $result = $this->createSource(new MockHttpClient($this->jsonResponse($listing)))->getAdvisories(123, ['acme']);

        $this->assertNotNull($result);
        $this->assertSame($checkedKey, $result['changeKey']);
        $this->assertCount(1, $result['advisories']->getAdvisoriesForPackageName('acme/forms'));
    }

    public function testAFailedCheckReturnsNull(): void
    {
        $this->assertNull($this->createSource(new MockHttpClient(new MockResponse('', ['http_code' => 500])))->fetchChangeKey(123));
        $this->assertNull($this->createSource(new MockHttpClient($this->jsonResponse(['message' => 'Not Found'])))->fetchChangeKey(123));
        $this->assertSame('', $this->createSource(new MockHttpClient($this->jsonResponse([])))->fetchChangeKey(123));
    }

    public function testRepositoryIds(): void
    {
        $this->assertSame(123, GitHubRepositorySecurityAdvisoriesSource::getRepositoryId('github.com/123'));
        $this->assertNull(GitHubRepositorySecurityAdvisoriesSource::getRepositoryId('gitlab.com/123'));
        $this->assertNull(GitHubRepositorySecurityAdvisoriesSource::getRepositoryId(null));
    }

    private function createSource(MockHttpClient $client): GitHubRepositorySecurityAdvisoriesSource
    {
        $providerManager = $this->createStub(ProviderManager::class);
        $providerManager->method('packageExists')->willReturn(true);

        return new GitHubRepositorySecurityAdvisoriesSource($client, new NullLogger(), $providerManager, $this->createStub(FallbackGitHubAuthProvider::class));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string|null, 3?: string}> $vulnerabilities ecosystem, package name, vulnerable range, patched versions
     *
     * @return array<string, mixed>
     */
    private function advisory(string $ghsaId, ?string $cve, array $vulnerabilities, string $state = 'published', string $updatedAt = '2026-11-29T10:00:00Z'): array
    {
        return [
            'ghsa_id' => $ghsaId,
            'cve_id' => $cve,
            'html_url' => 'https://github.com/acme/monorepo/security/advisories/'.$ghsaId,
            'summary' => 'Advisory '.$ghsaId,
            'severity' => 'high',
            'state' => $state,
            'updated_at' => $updatedAt,
            'published_at' => '2026-11-28T21:47:45Z',
            'withdrawn_at' => null,
            'vulnerabilities' => array_map(static fn (array $vulnerability): array => [
                'package' => ['ecosystem' => $vulnerability[0], 'name' => $vulnerability[1]],
                'vulnerable_version_range' => $vulnerability[2],
                'patched_versions' => $vulnerability[3] ?? null,
            ], $vulnerabilities),
        ];
    }

    /**
     * @param array<mixed>          $body
     * @param array<string, string> $headers
     */
    private function jsonResponse(array $body, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($body, \JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json'] + $headers]);
    }
}
