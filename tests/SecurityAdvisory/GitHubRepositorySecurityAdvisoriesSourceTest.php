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
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\Severity;
use App\Service\FallbackGitHubAuthProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class GitHubRepositorySecurityAdvisoriesSourceTest extends TestCase
{
    public function testParsesTheRepositoryAdvisories(): void
    {
        $client = new MockHttpClient(function (string $method, string $url) {
            $this->assertSame('GET', $method);
            $this->assertSame('https://api.github.com/repos/acme/monorepo/security-advisories?sort=updated&direction=desc&per_page=100', $url);

            return $this->jsonResponse([
                $this->advisory('GHSA-aaaa-aaaa-aaaa', 'CVE-2026-0001', [
                    ['composer', 'acme/forms', '>= 4.0.0, < 4.17.1'],
                    ['composer', 'acme/forms', '>= 5.0.0, < 5.12.1'],
                    ['composer', 'acme/actions', '< 5.12.1'],
                ]),
            ]);
        });

        $collection = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['acme/forms', 'acme/actions'], $collection->getPackageNames());

        $forms = $collection->getAdvisoriesForPackageName('acme/forms');
        $this->assertCount(1, $forms);
        $this->assertSame('GHSA-aaaa-aaaa-aaaa', $forms[0]->id);
        $this->assertSame('Advisory GHSA-aaaa-aaaa-aaaa', $forms[0]->title);
        $this->assertSame('>=4.0.0,<4.17.1|>=5.0.0,<5.12.1', $forms[0]->affectedVersions);
        $this->assertSame('https://github.com/acme/monorepo/security/advisories/GHSA-aaaa-aaaa-aaaa', $forms[0]->link);
        $this->assertSame('CVE-2026-0001', $forms[0]->cve);
        $this->assertSame('2026-11-28T21:47:45+00:00', $forms[0]->date->format(\DateTimeInterface::ATOM));
        $this->assertSame(SecurityAdvisory::PACKAGIST_ORG, $forms[0]->composerRepository);
        $this->assertSame('GitHub:123', $forms[0]->source);
        $this->assertSame(Severity::HIGH, $forms[0]->severity);

        $this->assertSame('<5.12.1', $collection->getAdvisoriesForPackageName('acme/actions')[0]->affectedVersions);
    }

    public function testOnlyKeepsComposerPackagesOfTheAllowedVendorsWithARange(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [
                ['composer', 'acme/forms', '< 1.0'],
                ['composer', 'victim/framework', '< 99.0'],
                ['npm', 'acme/forms', '< 2.0'],
                ['composer', 'acme/unknown-range', null],
            ]),
        ]));

        $collection = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['ACME'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['acme/forms'], $collection->getPackageNames());
        $this->assertSame('<1.0', $collection->getAdvisoriesForPackageName('acme/forms')[0]->affectedVersions);
    }

    public function testSkipsIgnoredCves(): void
    {
        $client = new MockHttpClient($this->jsonResponse([
            $this->advisory('GHSA-aaaa-aaaa-aaaa', 'CVE-2024-36611', [['composer', 'acme/forms', '< 1.0']]),
        ]));

        $collection = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme'])['advisories'] ?? null;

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

        $collection = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme'])['advisories'] ?? null;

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
        $this->assertNull($this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme']));
    }

    public function testAnUnexpectedResponseFailsTheFetch(): void
    {
        $client = new MockHttpClient($this->jsonResponse(['message' => 'Not Found']));

        $this->assertNull($this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme']));
    }

    public function testSkipsAdvisoriesWithAnInvalidDate(): void
    {
        $invalid = $this->advisory('GHSA-aaaa-aaaa-aaaa', null, [['composer', 'acme/forms', '< 1.0']]);
        $invalid['published_at'] = 'not-a-date';
        $client = new MockHttpClient($this->jsonResponse([
            $invalid,
            $this->advisory('GHSA-bbbb-bbbb-bbbb', null, [['composer', 'acme/forms', '< 2.0']]),
        ]));

        $collection = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme'])['advisories'] ?? null;

        $this->assertNotNull($collection);
        $this->assertSame(['GHSA-bbbb-bbbb-bbbb'], array_map(static fn ($advisory) => $advisory->id, $collection->getAdvisoriesForPackageName('acme/forms')));
    }

    public function testOnlyImportsPublishedAdvisoriesAndReportsTheLatestPublicChange(): void
    {
        $draft = $this->advisory('GHSA-dddd-dddd-dddd', null, [['composer', 'acme/forms', '< 3.0']], 'draft', '2026-12-03T00:00:00Z');
        $withdrawn = $this->advisory('GHSA-wwww-wwww-wwww', null, [['composer', 'acme/forms', '< 2.0']], 'withdrawn', '2026-12-02T00:00:00Z');
        $published = $this->advisory('GHSA-pppp-pppp-pppp', null, [['composer', 'acme/forms', '< 1.0']], 'published', '2026-12-01T00:00:00Z');
        $client = new MockHttpClient($this->jsonResponse([$draft, $withdrawn, $published]));

        $result = $this->createSource($client)->getAdvisories('acme/monorepo', 123, ['acme']);

        $this->assertNotNull($result);
        $this->assertSame(['GHSA-pppp-pppp-pppp'], array_map(static fn ($advisory) => $advisory->id, $result['advisories']->getAdvisoriesForPackageName('acme/forms')));
        // the same key the updater computes, so a withdrawal is noticed and the draft is not
        $this->assertSame('GHSA-wwww-wwww-wwww@2026-12-02T00:00:00Z', $result['changeKey']);
        $this->assertSame($result['changeKey'], GitHubRepositorySecurityAdvisoriesSource::getChangeKey([$draft, $withdrawn, $published]));
        $this->assertSame('', GitHubRepositorySecurityAdvisoriesSource::getChangeKey([$draft]));
        $this->assertSame('', GitHubRepositorySecurityAdvisoriesSource::getChangeKey([]));
    }

    public function testSourceNames(): void
    {
        $this->assertSame('GitHub:123', GitHubRepositorySecurityAdvisoriesSource::getSourceName(123));
        $this->assertSame(123, GitHubRepositorySecurityAdvisoriesSource::getRepositoryId('github.com/123'));
        $this->assertNull(GitHubRepositorySecurityAdvisoriesSource::getRepositoryId('gitlab.com/123'));
        $this->assertNull(GitHubRepositorySecurityAdvisoriesSource::getRepositoryId(null));
        $this->assertTrue(GitHubRepositorySecurityAdvisoriesSource::isRepositorySource('GitHub:123'));
        $this->assertFalse(GitHubRepositorySecurityAdvisoriesSource::isRepositorySource('GitHub'));
        $this->assertFalse(GitHubRepositorySecurityAdvisoriesSource::isRepositorySource('FriendsOfPHP/security-advisories'));
    }

    private function createSource(MockHttpClient $client): GitHubRepositorySecurityAdvisoriesSource
    {
        $providerManager = $this->createStub(ProviderManager::class);
        $providerManager->method('packageExists')->willReturn(true);

        return new GitHubRepositorySecurityAdvisoriesSource($client, new NullLogger(), $providerManager, $this->createStub(FallbackGitHubAuthProvider::class));
    }

    /**
     * @param list<array{string, string, string|null}> $vulnerabilities ecosystem, package name, vulnerable range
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
            'vulnerabilities' => array_map(static fn (array $vulnerability) => [
                'package' => ['ecosystem' => $vulnerability[0], 'name' => $vulnerability[1]],
                'vulnerable_version_range' => $vulnerability[2],
                'patched_versions' => null,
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
