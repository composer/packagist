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

use App\Entity\Package;
use App\Entity\SecurityAdvisory;
use App\Model\ProviderManager;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\Severity;
use Composer\IO\BufferIO;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * @author Yanick Witschi <yanick.witschi@terminal42.ch>
 */
class GitHubSecurityAdvisoriesSourceTest extends TestCase
{
    private ProviderManager&Stub $providerManager;
    private ManagerRegistry&Stub $doctrine;

    protected function setUp(): void
    {
        $this->providerManager = $this->createStub(ProviderManager::class);
        $this->doctrine = $this->createStub(ManagerRegistry::class);
    }

    public function testWithoutPagination(): void
    {
        $responseFactory = function (string $method, string $url, array $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.github.com/graphql', $url);
            $this->assertSame('{"query":"query{securityVulnerabilities(ecosystem:COMPOSER,first:100){nodes{advisory{summary,permalink,publishedAt,withdrawnAt,severity,identifiers{type,value},references{url}},vulnerableVersionRange,firstPatchedVersion{identifier},package{name}},pageInfo{hasNextPage,endCursor}}}"}', $options['body']);

            return new MockResponse(json_encode($this->getGraphQLResultFirstPage(false)), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);
        };
        $client = new MockHttpClient($responseFactory);

        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $package = $this->getPackage();
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);
        $this->assertSame(1, $client->getRequestsCount());

        $advisories = $advisoryCollection->getAdvisoriesForPackageName($package->getName());
        $this->assertCount(2, $advisories);

        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->id);
        $this->assertSame('Cross site scripting in the system log', $advisories[0]->title);
        $this->assertSame('vendor/package', $advisories[0]->packageName);
        $this->assertSame('>=4.10.0,<4.11.5-stable|>=4.5.0,<4.9.16-stable', $advisories[0]->affectedVersions);
        $this->assertSame('https://github.com/advisories/GHSA-h58v-c6rf-g9f7', $advisories[0]->link);
        $this->assertSame('CVE-2021-35210', $advisories[0]->cve);
        $this->assertSame('2021-07-01T17:00:04+0000', $advisories[0]->date->format(\DateTimeInterface::ISO8601));
        $this->assertNull($advisories[0]->composerRepository);
        $this->assertSame(Severity::MEDIUM, $advisories[0]->severity);
        $this->assertSame(['GHSA-h58v-c6rf-g9f7', 'CVE-2021-35210'], $advisories[0]->aliases);

        $this->assertSame('GHSA-f7wm-x4gw-6m23', $advisories[1]->id);
        $this->assertSame('Insert tag injection in forms', $advisories[1]->title);
        $this->assertSame('vendor/package', $advisories[1]->packageName);
        $this->assertSame('=4.10.0', $advisories[1]->affectedVersions);
        $this->assertSame('https://github.com/advisories/GHSA-f7wm-x4gw-6m23', $advisories[1]->link);
        $this->assertSame('CVE-2020-25768', $advisories[1]->cve);
        $this->assertSame('2020-09-24T16:23:54+0000', $advisories[1]->date->format(\DateTimeInterface::ISO8601));
        $this->assertNull($advisories[1]->composerRepository);
        $this->assertSame(Severity::MEDIUM, $advisories[1]->severity);
    }

    public function testOpenEndedRangeIsCappedByThePatchedVersion(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['data' => ['securityVulnerabilities' => [
            'nodes' => [
                $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', '>= 3.0.0-RC1', 'CVE-2026-0001', 'Open ended', '2026-12-01T10:00:00Z', patchedVersion: '3.7.0'),
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]));

        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisories = $source->getAdvisories(new BufferIO())?->getAdvisoriesForPackageName('vendor/package');

        $this->assertNotNull($advisories);
        $this->assertSame('>=3.0.0-RC1,<3.7.0-stable', $advisories[0]->affectedVersions);
    }

    /**
     * @param list<array{string, string|null}> $ranges vulnerable range and patched version of each entry, all of one advisory and package
     */
    #[DataProvider('provideAdvisoryRanges')]
    public function testEachAdvisoryRangeUsesItsOwnPatchedVersion(array $ranges, string $expected, ?AdvisoryBlockReason $blockReason = null): void
    {
        $nodes = array_map(fn (array $range) => $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', $range[0], 'CVE-2026-0001', 'Several branches', '2026-12-01T10:00:00Z', patchedVersion: $range[1]), $ranges);
        // another package of the same advisory is capped on its own
        $nodes[] = $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/other', '>= 4.0', 'CVE-2026-0001', 'Several branches', '2026-12-01T10:00:00Z', patchedVersion: '4.2.1');
        $client = new MockHttpClient(new MockResponse(json_encode(['data' => ['securityVulnerabilities' => [
            'nodes' => $nodes,
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]));

        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $collection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($collection);
        $advisories = $collection->getAdvisoriesForPackageName('vendor/package');
        $this->assertCount(1, $advisories);
        $this->assertSame($expected, $advisories[0]->affectedVersions);
        $this->assertSame($blockReason, $advisories[0]->getBlockReason());
        $this->assertSame('>=4.0,<4.2.1-stable', $collection->getAdvisoriesForPackageName('vendor/other')[0]->affectedVersions);
    }

    public function testReportsTheNonBlankPatchedVersionsOfAllRanges(): void
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['data' => ['securityVulnerabilities' => [
            'nodes' => [
                $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', '<= 2.4.0', 'CVE-2026-0001', 'Broken', '2026-12-01T10:00:00Z', patchedVersion: '2.4.0'),
                $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', '>= 3.0, < 3.1', 'CVE-2026-0001', 'Broken', '2026-12-01T10:00:00Z'),
                $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', '>= 4.0, < 4.1', 'CVE-2026-0001', 'Broken', '2026-12-01T10:00:00Z', patchedVersion: ' '),
                $this->graphQlPackageNode('GHSA-aaaa-aaaa-aaaa', 'vendor/package', '>= 5.0', 'CVE-2026-0001', 'Broken', '2026-12-01T10:00:00Z', patchedVersion: '5.1.0'),
            ],
            'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
        ]]]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json']]));

        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisories = $source->getAdvisories(new BufferIO())?->getAdvisoriesForPackageName('vendor/package');

        $this->assertNotNull($advisories);
        $this->assertSame(['2.4.0', '5.1.0'], $advisories[0]->fixedVersions);
        $this->assertSame(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion, $advisories[0]->getBlockReason());
    }

    /**
     * Shared with GitHubRepositorySecurityAdvisoriesSourceTest, so both parsers combine ranges the same way.
     *
     * @return iterable<string, array{0: list<array{string, string|null}>, 1: string, 2?: AdvisoryBlockReason}>
     */
    public static function provideAdvisoryRanges(): iterable
    {
        yield 'open-ended and bounded' => [[['>= 4.0', '4.2.1'], ['>= 3.0, < 3.9.2', '3.9.2']], '>=4.0,<4.2.1-stable|>=3.0,<3.9.2-stable'];
        yield 'two open-ended' => [[['>= 4.0', '4.2.1'], ['>= 3.0', '3.9.2']], '>=4.0,<4.2.1-stable|>=3.0,<3.9.2-stable'];
        yield 'two open-ended, lowest first' => [[['>= 0.8.0', '0.9.7'], ['>= 1.0.0', '1.1.0']], '>=0.8.0,<0.9.7-stable|>=1.0.0,<1.1.0-stable'];
        yield 'three open-ended' => [[['>= 1.0', '1.4.2'], ['>= 2.0', '2.1.5'], ['>= 3.0', '3.0.1']], '>=1.0,<1.4.2-stable|>=2.0,<2.1.5-stable|>=3.0,<3.0.1-stable'];
        yield 'first unpatched stays open' => [[['>= 4.0', null], ['>= 3.0', '3.9.2']], '>=4.0|>=3.0,<3.9.2-stable'];
        yield 'last unpatched stays open' => [[['>= 3.0', '3.9.2'], ['>= 4.0', null]], '>=3.0,<3.9.2-stable|>=4.0'];
        // stays open, but then includes the 3.0.1 fix, so it gets blocked
        yield 'middle unpatched stays open' => [[['>= 1.0', '1.4.2'], ['>= 2.0', null], ['>= 3.0', '3.0.1']], '>=1.0,<1.4.2-stable|>=2.0|>=3.0,<3.0.1-stable', AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'blank patched version stays open' => [[['>= 3.0', '3.9.2'], ['>= 4.0', '']], '>=3.0,<3.9.2-stable|>=4.0'];
        yield 'all unpatched' => [[['>= 4.0', null], ['>= 3.0', null]], '>=4.0|>=3.0'];
        yield 'patched below its own lower bound stays open' => [[['>= 4.0', '3.9.2'], ['>= 3.0', '3.9.2']], '>=4.0|>=3.0,<3.9.2-stable'];
        // the patched version inside its own range means the source's data is broken
        yield 'bounded range ignores its patched version' => [[['>= 4.0', '4.2.1'], ['< 3.9.2', '3.5.0']], '>=4.0,<4.2.1-stable|<3.9.2-stable', AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion];
        yield 'exact version beside an open-ended range' => [[['>= 1.0', '1.5.3'], ['= 2.0.0', '2.0.1']], '>=1.0,<1.5.3-stable|=2.0.0'];
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function provideVersionRanges(): iterable
    {
        yield 'open ended' => ['>= 3.0.0-RC1', '3.7.0', '>=3.0.0-RC1,<3.7.0-stable'];
        yield 'strict open ended' => ['> 1.0', '1.0.1', '>1.0,<1.0.1-stable'];
        yield 'patched is trimmed' => ['>= 1.0', ' v1.2.0 ', '>=1.0,<v1.2.0-stable'];
        yield 'no patched version' => ['>= 1.0', null, '>=1.0'];
        yield 'empty patched version' => ['>= 1.0', '', '>=1.0'];
        yield 'blank patched versions' => ['>= 1.0', ' , ', '>=1.0'];
        yield 'already bounded' => ['>= 1.0, < 1.5', '1.5', '>=1.0,<1.5-stable'];
        yield 'upper bound only' => ['< 1.5', '1.5', '<1.5-stable'];
        yield 'exact version' => ['= 1.5', '1.6', '=1.5'];
        yield 'patched equal to lower bound' => ['>= 1.5', '1.5.0', '>=1.5'];
        yield 'patched below lower bound' => ['>= 2.0', '1.9', '>=2.0'];
        yield 'several patched versions' => ['>= 4.9.0', '5.3.50, 5.7.12', '>=4.9.0,<5.3.50-stable|>=5.4.0-dev,<5.7.12-stable'];
        yield 'several patched versions across majors' => ['>= 1.0', '1.2.0, 2.0.1', '>=1.0,<1.2.0-stable|>=1.3.0-dev,<2.0.1-stable'];
        yield 'three patched versions, unsorted' => ['>= 2.0', '4.1.3,2.5.1 , 3.0.2', '>=2.0,<2.5.1-stable|>=2.6.0-dev,<3.0.2-stable|>=3.1.0-dev,<4.1.3-stable'];
        yield 'several patched versions with strict lower bound' => ['> 1.0', 'v1.2.0, v1.4.1', '>1.0,<v1.2.0-stable|>=1.3.0-dev,<v1.4.1-stable'];
        yield 'several patched versions with empty pieces' => ['>= 1.0', '1.2.0,, 1.4.1,', '>=1.0,<1.2.0-stable|>=1.3.0-dev,<1.4.1-stable'];
        yield 'duplicate patched versions' => ['>= 1.0', '1.2.0, 1.2.0', '>=1.0,<1.2.0-stable'];
        yield 'several patched versions in one minor' => ['>= 1.0', '1.2.0, 1.2.5', '>=1.0'];
        yield 'one of several patched versions below lower bound' => ['>= 2.0', '1.9.3, 2.1.0', '>=2.0'];
        yield 'one of several patched versions invalid' => ['>= 1.0', '1.2.0, foo', '>=1.0'];
        yield 'single date patched version' => ['>= 20230101', '20240101', '>=20230101,<20240101-stable'];
        yield 'several date patched versions' => ['>= 1.0', '20240101, 20240301', '>=1.0'];
        yield 'several patched versions with a dev alias' => ['>= 1.0', '1.2.0, 1.x-dev', '>=1.0'];
        yield 'several patched versions with a pre-release' => ['>= 1.0', '1.2.0-RC1, 1.4.1', '>=1.0'];
        yield 'several patched versions on a bounded range' => ['>= 1.0, < 1.5', '1.2.0, 1.4.1', '>=1.0,<1.5-stable'];
        yield 'invalid lower bound' => ['>= foo', '1.0', '>=foo'];
        yield 'multiple ranges' => ['>=3.0.0,<3.4.0|>=4.0.0,<4.1.0', '3.4.0', '>=3.0.0,<3.4.0-stable|>=4.0.0,<4.1.0-stable'];
        yield 'multiple ranges ending open' => ['>=3.0.0,<3.4.0|>=4.0.0', '3.4.0', '>=3.0.0,<3.4.0-stable|>=4.0.0'];
        yield 'multiple ranges with ||' => ['>=3.0.0,<3.4.0 || >=4.0.0', '4.1.0', '>=3.0.0,<3.4.0-stable||>=4.0.0'];
        yield 'space separated and' => ['>=1.0 <1.5', '2.0', '>=1.0 <1.5-stable'];
        yield 'space separated and with spaced operators' => ['>= 6.6.0.0  <=6.6.10.2', null, '>=6.6.0.0 <=6.6.10.2'];
        yield 'space separated and per branch' => ['>= 9.0.0 <= 9.5.19 || >= 10.0.0 <= 10.4.5', null, '>=9.0.0 <=9.5.19||>=10.0.0 <=10.4.5'];
        yield 'and keyword' => ['>= 8.0.0 and < 8.1.1', null, '>=8.0.0 <8.1.1-stable'];
        yield 'and keyword is case insensitive' => ['>= 8.0.0 AND < 8.1.1', null, '>=8.0.0 <8.1.1-stable'];
        yield '&&' => ['>= 26.9.20260918 && < 26.10.20261012', null, '>=26.9.20260918 <26.10.20261012-stable'];
        yield '&& without spaces' => ['>=1.0&&<1.5', null, '>=1.0 <1.5-stable'];
        yield 'hyphen range' => ['1.0.0 - 1.4.2', null, '1.0.0 - 1.4.2'];
        yield 'hyphen range without spaces' => ['13.0.0-13.1.0', null, '13.0.0 - 13.1.0'];
        yield 'hyphen range with one space' => ['1.0.0 -1.4.2', null, '1.0.0 - 1.4.2'];
        yield 'hyphen ranges per branch' => ['10.0.0-10.4.54, 11.0.0-11.5.48, 14.0.0-14.0.1', null, '10.0.0 - 10.4.54|11.0.0 - 11.5.48|14.0.0 - 14.0.1'];
        yield 'hyphen ranges per branch ending with an exact version' => ['12.0.0-12.4.10, 13.0.0', null, '12.0.0 - 12.4.10|13.0.0'];
        yield 'space separated and per branch with commas' => ['>= 9.0.0 <= 9.5.19, >= 10.0.0 <= 10.4.5', null, '>=9.0.0 <=9.5.19|>=10.0.0 <=10.4.5'];
        yield 'ascending comma-separated branches' => ['<6.20.45,>=7,<7.30.7,>=8,<8.83.28', null, '<6.20.45-stable|>=7,<7.30.7-stable|>=8,<8.83.28-stable'];
        yield 'descending comma-separated branches' => ['>=8.0.0, <8.75.0, >=7.0.0, <7.30.6, <6.20.42', null, '<6.20.42-stable|>=7.0.0,<7.30.6-stable|>=8.0.0,<8.75.0-stable'];
        yield 'disjoint single bounds stay alternatives' => ['>=8.2, <8.1', null, '<8.1-stable|>=8.2'];
        yield 'comma-separated branches across majors' => ['>=1.0.0, <2.0.0, >=3.0.0, <3.1.5', null, '>=1.0.0,<2.0.0-stable|>=3.0.0,<3.1.5-stable'];
        yield 'comma-separated branches with a pre-release bound' => ['<1.4.2, >=2.0.0-beta1, <2.0.3', null, '<1.4.2-stable|>=2.0.0-beta1,<2.0.3-stable'];
        yield 'comma-separated branches upper bound first' => ['<8.75.0, >=8.0.0, <7.30.6, >=7.0.0', null, '>=7.0.0,<7.30.6-stable|>=8.0.0,<8.75.0-stable'];
        yield 'comma-separated branches out of order' => ['>=7.0, <7.30.6, <6.20.42, >=6.0', null, '>=6.0,<6.20.42-stable|>=7.0,<7.30.6-stable'];
        yield 'comma-separated branches with an open-ended last branch' => ['>=2.0, <2.5, >=3.0', null, '>=2.0,<2.5-stable|>=3.0'];
        yield 'comma-separated branches with an exclusion' => ['>=1.0, <1.5, !=1.2, >=2.0, <2.3', null, '>=1.0,<1.5-stable,!=1.2|>=2.0,<2.3-stable'];
        yield 'comma-separated branches with an exact version' => ['>=2.0, <2.3, 1.5.0, <1.0', null, '<1.0-stable|1.5.0|>=2.0,<2.3-stable'];
        yield 'comma-separated branches with an exact version below a leading upper bound' => ['<1.0, 0.5, >=2.0, <2.3', null, '<1.0-stable|0.5|>=2.0,<2.3-stable'];
        yield 'comma-separated branches leave exact versions out of exclusions' => ['>=2.0, <2.3, 1.5, !=1.5, !=2.1', null, '1.5|>=2.0,<2.3-stable,!=2.1'];
        yield 'comma-separated branches with a caret constraint stay alternatives' => ['>=2.0, <2.3, ^1.0, <1.0', null, '>=2.0|<2.3-stable|^1.0|<1.0-stable'];
        yield 'comma-separated branches with an equals constraint stay alternatives' => ['>=2.0, <2.3, =1.5, <1.0', null, '>=2.0|<2.3-stable|=1.5|<1.0-stable'];
        yield 'comma-separated bounds that form no branches stay alternatives' => ['>=3.0, >=2.0, <1.0', null, '>=3.0|>=2.0|<1.0-stable'];
        yield 'commas between single bounds stay and' => ['>= 1.0, < 1.5, != 1.2', null, '>=1.0,<1.5-stable,!=1.2'];
        yield 'commas with a single bound stay and' => ['1.0.0-1.4.2, != 1.2.0', null, '1.0.0 - 1.4.2,!=1.2.0'];
        yield 'hyphen ranges per branch after an upper bound' => ['<10.4.57, 11.0.0-11.5.50, 14.0.0-14.3.2', null, '<10.4.57-stable|11.0.0 - 11.5.50|14.0.0 - 14.3.2'];
        yield 'hyphen range then an open-ended branch' => ['1.0.0-1.4.2, >= 2.0.0', null, '1.0.0 - 1.4.2|>=2.0.0'];
        yield 'branches are split within each alternative' => ['1.0.0-1.4.2 || 2.0.0, 3.0.0', null, '1.0.0 - 1.4.2||2.0.0|3.0.0'];
        yield 'commas around an exclusion that still match stay and' => ['>= 1.0 != 1.2, 2.0.0', null, '>=1.0 !=1.2,2.0.0'];
        yield 'hyphen after an operator is left alone' => ['>=1.0.0-1.4.2', null, '>=1.0.0-1.4.2'];
        yield 'pre-release is not a hyphen range' => ['>= 3.0.0-RC1, < 3.7.0', null, '>=3.0.0-RC1,<3.7.0-stable'];
        yield 'numeric pre-release suffix is not a hyphen range' => ['1.0.0-1', null, '1.0.0-1'];
        yield 'hyphen range of pre-releases is left alone' => ['1.0.0-beta1-1.4.2', null, '1.0.0-beta1-1.4.2'];
        yield 'leading and trailing whitespace' => ["  >= 1.0,\t< 1.5\n", null, '>=1.0,<1.5-stable'];
        yield 'and inside a word is kept' => ['1.0.0-candidate', null, '1.0.0-candidate'];
        yield 'open ended with and keyword stays uncapped' => ['>= 1.0 and != 1.2', '1.5', '>=1.0 !=1.2'];
        yield 'not equal' => ['>=1.0,!=1.2', '1.5', '>=1.0,!=1.2'];
        yield 'reversed less than or equal' => ['=< 8.6.3', null, '<=8.6.3'];
        yield 'reversed operators in a range' => ['=>1.0, =<1.5', null, '>=1.0,<=1.5'];
        yield 'reversed operators with a space inside' => ['= > 1.0, = < 1.5', null, '>=1.0,<=1.5'];
        yield 'reversed greater than or equal is capped' => ['=> 1.0', '1.2', '>=1.0,<1.2-stable'];
        yield 'exact version is kept' => ['== 1.0', null, '==1.0'];
        yield 'spaced <' => ['< 1.5', null, '<1.5-stable'];
        yield 'spaced <=' => ['<= 1.5', null, '<=1.5'];
        yield 'spaced >' => ['> 1.0', null, '>1.0'];
        yield 'spaced >=' => ['>= 1.0', null, '>=1.0'];
        yield 'spaced =' => ['= 1.5', null, '=1.5'];
        yield 'spaced !=' => ['>= 1.0, != 1.2', null, '>=1.0,!=1.2'];
        yield 'spaced ~' => ['~ 1.2', null, '~1.2'];
        yield 'spaced ^' => ['^ 1.2', null, '^1.2'];
        yield 'spaced ^ after another bound' => ['>= 1.0 ^ 2.0', null, '>=1.0 ^2.0'];
        yield 'upper bound includes its pre-releases' => ['< 3.0.0', null, '<3.0.0-stable'];
        yield 'pre-releases below their release' => ['>= 3.10.0-beta, < 3.10.0', null, '>=3.10.0-beta,<3.10.0-stable'];
        yield 'pre-releases below their release, beside other branches' => ['>= 1.12.0-rc1, < 1.12.0 || >= 1.0, < 1.11.13', null, '>=1.12.0-rc1,<1.12.0-stable||>=1.0,<1.11.13-stable'];
        yield 'pre-releases below their release, space separated' => ['>= 2.4.8-beta1 < 2.4.8', null, '>=2.4.8-beta1 <2.4.8-stable'];
        yield 'upper bound with a v prefix' => ['> v4.7.0-beta1, < v4.7.0', null, '>v4.7.0-beta1,<v4.7.0-stable'];
        yield 'upper bound with a stability is left alone' => ['< 3.0.0-beta1', null, '<3.0.0-beta1'];
        yield 'inclusive upper bound is left alone' => ['>= 3.10.0-beta, <= 3.10.0', null, '>=3.10.0-beta,<=3.10.0'];
    }

    #[DataProvider('provideVersionRanges')]
    public function testNormalizeVersionRange(string $range, ?string $patchedVersion, string $expected): void
    {
        $this->assertSame($expected, GitHubSecurityAdvisoriesSource::normalizeVersionRange($range, $patchedVersion));
    }

    public function testWithPagination(): void
    {
        $this->providerManager
            ->method('packageExists')
            ->willReturnMap([
                ['vendor/package', true],
                ['vendor/other-package', false],
            ]);

        $counter = 0;
        $responseFactory = function (string $method, string $url, array $options) use (&$counter) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.github.com/graphql', $url);

            $counter++;
            switch ($counter) {
                case 1:
                    $this->assertSame('{"query":"query{securityVulnerabilities(ecosystem:COMPOSER,first:100){nodes{advisory{summary,permalink,publishedAt,withdrawnAt,severity,identifiers{type,value},references{url}},vulnerableVersionRange,firstPatchedVersion{identifier},package{name}},pageInfo{hasNextPage,endCursor}}}"}', $options['body']);

                    return new MockResponse(json_encode($this->getGraphQLResultFirstPage(true)), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);
                case 2:
                    $this->assertSame('{"query":"query{securityVulnerabilities(ecosystem:COMPOSER,first:100,after:\u0022Y3Vyc29yOnYyOpK5MjAyMC0wOS0yNFQxODoyMzo0MyswMjowMM0T9A==\u0022){nodes{advisory{summary,permalink,publishedAt,withdrawnAt,severity,identifiers{type,value},references{url}},vulnerableVersionRange,firstPatchedVersion{identifier},package{name}},pageInfo{hasNextPage,endCursor}}}"}', $options['body']);

                    return new MockResponse(json_encode($this->getGraphQLResultSecondPage()), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);
            }

            return new MockResponse(json_encode($this->getGraphQLResultFirstPage(false)), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);
        };

        $client = new MockHttpClient($responseFactory);
        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $package = $this->getPackage();
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);
        $this->assertSame(2, $client->getRequestsCount());

        $otherAdvisories = $advisoryCollection->getAdvisoriesForPackageName('vendor/other-package');
        $this->assertCount(1, $otherAdvisories);
        $this->assertSame('<5.11.0-stable', $otherAdvisories[0]->affectedVersions);

        $advisories = $advisoryCollection->getAdvisoriesForPackageName($package->getName());
        $this->assertCount(2, $advisories);

        $this->assertSame('GHSA-h58v-c6rf-g9f7', $advisories[0]->id);
        $this->assertSame('Cross site scripting in the system log', $advisories[0]->title);
        $this->assertSame('vendor/package', $advisories[0]->packageName);
        $this->assertSame('>=4.10.0,<4.11.5-stable|>=4.5.0,<4.9.16-stable', $advisories[0]->affectedVersions);
        $this->assertSame('https://github.com/advisories/GHSA-h58v-c6rf-g9f7', $advisories[0]->link);
        $this->assertSame('CVE-2021-35210', $advisories[0]->cve);
        $this->assertSame('2021-07-01T17:00:04+0000', $advisories[0]->date->format(\DateTimeInterface::ISO8601));
        $this->assertSame(SecurityAdvisory::PACKAGIST_ORG, $advisories[0]->composerRepository);
        $this->assertSame(Severity::MEDIUM, $advisories[0]->severity);

        $this->assertSame('GHSA-f7wm-x4gw-6m23', $advisories[1]->id);
        $this->assertSame('Insert tag injection in forms', $advisories[1]->title);
        $this->assertSame('vendor/package', $advisories[1]->packageName);
        $this->assertSame('=4.10.0|<4.11.0-stable', $advisories[1]->affectedVersions);
        $this->assertSame('https://github.com/advisories/GHSA-f7wm-x4gw-6m23', $advisories[1]->link);
        $this->assertSame('CVE-2020-25768', $advisories[1]->cve);
        $this->assertSame('2020-09-24T16:23:54+0000', $advisories[1]->date->format(\DateTimeInterface::ISO8601));
        $this->assertSame(SecurityAdvisory::PACKAGIST_ORG, $advisories[1]->composerRepository);
        $this->assertSame(Severity::MEDIUM, $advisories[1]->severity);
    }

    public function testDuplicateCvePerPackage(): void
    {
        $responseFactory = function (string $method, string $url, array $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.github.com/graphql', $url);
            $this->assertSame('{"query":"query{securityVulnerabilities(ecosystem:COMPOSER,first:100){nodes{advisory{summary,permalink,publishedAt,withdrawnAt,severity,identifiers{type,value},references{url}},vulnerableVersionRange,firstPatchedVersion{identifier},package{name}},pageInfo{hasNextPage,endCursor}}}"}', $options['body']);

            return new MockResponse(json_encode($this->getGraphQLResultPageWithMultipleCvePerPackage()), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);
        };
        $client = new MockHttpClient($responseFactory);

        $source = new GitHubSecurityAdvisoriesSource($client, new NullLogger(), $this->providerManager, [], $this->doctrine);
        $package = $this->getPackage();
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);
        $this->assertSame(1, $client->getRequestsCount());

        $advisories = $advisoryCollection->getAdvisoriesForPackageName($package->getName());
        $this->assertCount(1, $advisories);

        $this->assertSame('GHSA-h58v-c6rf-abcd', $advisories[0]->id);
        $this->assertSame(['GHSA-h58v-c6rf-abcd', 'CVE-2020-25768', 'GHSA-f7wm-x4gw-abcd'], $advisories[0]->aliases, 'The dropped advisory stays linkable');
        $this->assertSame('Insert tag injection', $advisories[0]->title);
        $this->assertSame('vendor/package', $advisories[0]->packageName);
        $this->assertSame('=4.10.0', $advisories[0]->affectedVersions);
        $this->assertSame('https://github.com/advisories/GHSA-h58v-c6rf-abcd', $advisories[0]->link);
        $this->assertSame('CVE-2020-25768', $advisories[0]->cve);
        $this->assertSame('2021-07-01T17:00:04+0000', $advisories[0]->date->format(\DateTimeInterface::ISO8601));
        $this->assertNull($advisories[0]->composerRepository);
        $this->assertSame(Severity::MEDIUM, $advisories[0]->severity);
    }

    public function testWithdrawnAdvisoryIsExcludedButRecorded(): void
    {
        $responseFactory = fn (string $method, string $url, array $options) => new MockResponse(json_encode([
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-live-aaaa-aaaa', 'vendor/package', '= 4.10.0', 'CVE-2021-35210', 'Live advisory', '2021-07-01T17:00:04Z'),
                        $this->graphQlPackageNode('GHSA-gone-bbbb-bbbb', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Withdrawn advisory', '2020-09-24T16:23:54Z', '2021-01-01T00:00:00Z'),
                    ],
                    'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'cursor'],
                ],
            ],
        ]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);

        $source = new GitHubSecurityAdvisoriesSource(new MockHttpClient($responseFactory), new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);

        $advisories = $advisoryCollection->getAdvisoriesForPackageName('vendor/package');
        $this->assertCount(1, $advisories);
        $this->assertSame('GHSA-live-aaaa-aaaa', $advisories[0]->id);

        $this->assertTrue($advisoryCollection->isWithdrawn('vendor/package', 'GHSA-gone-bbbb-bbbb'));
        $this->assertFalse($advisoryCollection->isWithdrawn('vendor/package', 'GHSA-live-aaaa-aaaa'));
    }

    public function testWithdrawnAdvisoryDoesNotSuppressLiveAdvisoryForSameCve(): void
    {
        // The withdrawn node is listed before the live node for the same CVE.
        $responseFactory = fn (string $method, string $url, array $options) => new MockResponse(json_encode([
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-gone-bbbb-bbbb', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Withdrawn advisory', '2020-09-24T16:23:54Z', '2021-01-01T00:00:00Z'),
                        $this->graphQlPackageNode('GHSA-live-cccc-cccc', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Live advisory', '2021-07-01T17:00:04Z'),
                    ],
                    'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'cursor'],
                ],
            ],
        ]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);

        $source = new GitHubSecurityAdvisoriesSource(new MockHttpClient($responseFactory), new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);

        $advisories = $advisoryCollection->getAdvisoriesForPackageName('vendor/package');
        $this->assertCount(1, $advisories);
        $this->assertSame('GHSA-live-cccc-cccc', $advisories[0]->id);
        $this->assertSame('CVE-2020-25768', $advisories[0]->cve);

        $this->assertTrue($advisoryCollection->isWithdrawn('vendor/package', 'GHSA-gone-bbbb-bbbb'));
    }

    public function testSameRemoteIdWithdrawnAndLiveIsTreatedAsLive(): void
    {
        // Same package + GHSA id appears both withdrawn and live; live wins, no removal flagged.
        $responseFactory = fn (string $method, string $url, array $options) => new MockResponse(json_encode([
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-dup-dddd-dddd', 'vendor/package', '< 4.9.0', 'CVE-2021-35210', 'Advisory', '2021-07-01T17:00:04Z', '2021-01-01T00:00:00Z'),
                        $this->graphQlPackageNode('GHSA-dup-dddd-dddd', 'vendor/package', '= 4.10.0', 'CVE-2021-35210', 'Advisory', '2021-07-01T17:00:04Z'),
                    ],
                    'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'cursor'],
                ],
            ],
        ]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);

        $source = new GitHubSecurityAdvisoriesSource(new MockHttpClient($responseFactory), new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);

        $advisories = $advisoryCollection->getAdvisoriesForPackageName('vendor/package');
        $this->assertCount(1, $advisories);
        $this->assertSame('GHSA-dup-dddd-dddd', $advisories[0]->id);

        $this->assertFalse($advisoryCollection->isWithdrawn('vendor/package', 'GHSA-dup-dddd-dddd'));
    }

    public function testWithdrawnAdvisoryWithoutGhsaIdIsIgnored(): void
    {
        $node = $this->graphQlPackageNode('GHSA-ignored', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Withdrawn advisory', '2020-09-24T16:23:54Z', '2021-01-01T00:00:00Z');
        // Drop the GHSA identifier, leaving only the CVE one.
        $node['advisory']['identifiers'] = [['type' => 'CVE', 'value' => 'CVE-2020-25768']];

        $responseFactory = static fn (string $method, string $url, array $options) => new MockResponse(json_encode([
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [$node],
                    'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'cursor'],
                ],
            ],
        ]), ['http_code' => 200, 'response_headers' => ['Content-Type' => 'application/json; charset=utf-8']]);

        $source = new GitHubSecurityAdvisoriesSource(new MockHttpClient($responseFactory), new NullLogger(), $this->providerManager, [], $this->doctrine);
        $advisoryCollection = $source->getAdvisories(new BufferIO());

        $this->assertNotNull($advisoryCollection);
        $this->assertSame([], $advisoryCollection->getAdvisoriesForPackageName('vendor/package'));
        $this->assertSame([], $advisoryCollection->getPackageNames());
    }

    private function getPackage(): Package
    {
        $package = new Package();
        $package->setName('vendor/package');

        return $package;
    }

    private function getGraphQLResultFirstPage(bool $hasNextPage): array
    {
        return [
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-h58v-c6rf-g9f7', 'vendor/package', '>= 4.10.0, < 4.11.5', 'CVE-2021-35210', 'Cross site scripting in the system log', '2021-07-01T17:00:04Z'),
                        $this->graphQlPackageNode('GHSA-h58v-c6rf-g9f7', 'vendor/package', '>= 4.5.0, < 4.9.16', 'CVE-2021-35210', 'Cross site scripting in the system log', '2021-07-01T17:00:04Z'),
                        $this->graphQlPackageNode('GHSA-f7wm-x4gw-6m23', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Insert tag injection in forms', '2020-09-24T16:23:54Z'),
                    ],
                    'pageInfo' => [
                        'hasNextPage' => $hasNextPage,
                        'endCursor' => 'Y3Vyc29yOnYyOpK5MjAyMC0wOS0yNFQxODoyMzo0MyswMjowMM0T9A==',
                    ],
                ],
            ],
        ];
    }

    private function getGraphQLResultSecondPage(): array
    {
        return [
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-f7wm-x4gw-6m23', 'vendor/package', '< 4.11.0', 'CVE-2020-25768', 'Insert tag injection in forms', '2020-09-24T16:23:54Z'),
                        $this->graphQlPackageNode('GHSA-f7wm-x4gw-6m23', 'vendor/other-package', '< 5.11.0', 'CVE-2020-25768', 'Insert tag injection in forms', '2020-09-24T16:23:54Z'),
                    ],
                    'pageInfo' => [
                        'hasNextPage' => false,
                        'endCursor' => 'Y3Vyc29yOnYyOpK5MjAxOS0xMi0xN1QyMDozNTozMSswMTowMM0LWQ==',
                    ],
                ],
            ],
        ];
    }

    private function getGraphQLResultPageWithMultipleCvePerPackage(): array
    {
        return [
            'data' => [
                'securityVulnerabilities' => [
                    'nodes' => [
                        $this->graphQlPackageNode('GHSA-h58v-c6rf-abcd', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Insert tag injection', '2021-07-01T17:00:04Z'),
                        $this->graphQlPackageNode('GHSA-f7wm-x4gw-abcd', 'vendor/package', '= 4.10.0', 'CVE-2020-25768', 'Insert tag injection in forms', '2020-09-24T16:23:54Z'),
                    ],
                    'pageInfo' => [
                        'hasNextPage' => false,
                        'endCursor' => 'Y3Vyc29yOnYyOpK5MjAxOS0xMi0xN1QyMDozNTozMSswMTowMM0LWQ==',
                    ],
                ],
            ],
        ];
    }

    private function graphQlPackageNode(string $advisoryId, string $packageName, string $range, string $cve, string $summary, string $publishedAt, ?string $withdrawnAt = null, ?string $patchedVersion = null): array
    {
        return [
            'advisory' => [
                'summary' => $summary,
                'permalink' => 'https://github.com/advisories/'.$advisoryId,
                'publishedAt' => $publishedAt,
                'withdrawnAt' => $withdrawnAt,
                'severity' => 'MODERATE',
                'identifiers' => [
                    ['type' => 'GHSA', 'value' => $advisoryId],
                    ['type' => 'CVE', 'value' => $cve],
                ],
                'references' => [],
            ],
            'vulnerableVersionRange' => $range,
            'firstPatchedVersion' => null === $patchedVersion ? null : ['identifier' => $patchedVersion],
            'package' => [
                'name' => $packageName,
            ],
        ];
    }
}
