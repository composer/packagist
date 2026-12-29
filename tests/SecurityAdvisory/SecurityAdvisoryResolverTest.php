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
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\RemoteSecurityAdvisoryCollection;
use App\SecurityAdvisory\SecurityAdvisoryResolver;
use PHPUnit\Framework\TestCase;

class SecurityAdvisoryResolverTest extends TestCase
{
    private SecurityAdvisoryResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new SecurityAdvisoryResolver();
    }

    public function testResolveAddNewAdvisory(): void
    {
        [$new, $removed] = $this->resolver->resolve([], new RemoteSecurityAdvisoryCollection([$this->createRemoteAdvisory('test')]), 'test');

        $this->assertSame([], $removed);
        $this->assertCount(1, $new);
    }

    public function testResolveAddNewRemoveOldAdvisoryDifferentPackage(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', 'acme/other-package'), 'test');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$this->createRemoteAdvisory('test')]), 'test');

        $this->assertSame([$advisory], $removed);
        $this->assertCount(1, $new);
    }

    public function testResolveAddNewRemoveOldAdvisorySamePackage(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', 'acme/package', 'CVE-2022-1111'), 'test');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$this->createRemoteAdvisory('test', 'acme/package', 'CVE-2022-2222')]), 'test');

        $this->assertSame([$advisory], $removed);
        $this->assertCount(1, $new);
    }

    public function testResolveRemoveOldAdvisory(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test'), 'test');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([$advisory], $removed);
        $this->assertNull($advisory->mergedInto);
    }

    public function testResolveDontRemoveAdvisoryFromOtherSource(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('other'), 'other');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);

        $this->assertTrue($advisory->hasSources());
    }

    public function testResolveDontRemoveAdvisoryWithMultipleSources(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test'), 'test');
        $advisory->addSource('other-id', 'other', null);
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);

        $this->assertTrue($advisory->hasSources());
    }

    public function testResolveAddSourceToMatchingAdvisory(): void
    {
        $remoteAdvisory = $this->createRemoteAdvisory('test');
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('other'), 'other');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);

        $this->assertNotNull($advisory->getSourceRemoteId('test'));
        $this->assertNotNull($advisory->getSourceRemoteId('other'));
    }

    public function testResolveRemoteIdChangedSameCve(): void
    {
        $remoteAdvisory = $this->createRemoteAdvisory('test', cve: 'CVE-2024-9999999999');
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-9999999999'), 'test');
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);

        $this->assertSame($remoteAdvisory->id, $advisory->getSourceRemoteId('test'));
    }

    public function testResolveCveChangedToOneHeldByAnotherAdvisoryMergesIntoIt(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-1111', id: 'GHSA-1'), 'test');
        $holder = new SecurityAdvisory($this->createRemoteAdvisory('other', cve: 'CVE-2024-2222'), 'other');
        $remoteAdvisory = $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1');

        [$new, $removed] = $this->resolver->resolve([$advisory, $holder], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([$advisory], $removed);
        $this->assertSame($holder, $advisory->mergedInto);
        $this->assertSame('CVE-2024-1111', $advisory->getCve());
        $this->assertSame('GHSA-1', $holder->getSourceRemoteId('test'));
        $this->assertSame('CVE-2024-2222', $holder->getCve());
    }

    public function testResolveCveChangedToUnusedOneUpdatesInPlace(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-1111', id: 'GHSA-1'), 'test');
        $other = new SecurityAdvisory($this->createRemoteAdvisory('other', cve: 'CVE-2024-3333'), 'other');
        $remoteAdvisory = $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1');

        [$new, $removed] = $this->resolver->resolve([$advisory, $other], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);
        $this->assertSame('CVE-2024-2222', $advisory->getCve());
        $this->assertNull($other->getSourceRemoteId('test'));
    }

    public function testResolveCveChangedWhenHolderAlreadyHasSourceDropsDuplicate(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-1111', id: 'GHSA-1'), 'test');
        $holder = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-2'), 'test');
        $remoteAdvisories = [
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1'),
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-2'),
        ];

        [$new, $removed] = $this->resolver->resolve([$advisory, $holder], new RemoteSecurityAdvisoryCollection($remoteAdvisories), 'test');

        $this->assertSame([], $new);
        $this->assertSame([$advisory], $removed);
        $this->assertSame($holder, $advisory->mergedInto);
        $this->assertSame('GHSA-2', $holder->getSourceRemoteId('test'));
    }

    public function testResolveRemoteAdvisoriesSharingCveCreateOneAdvisory(): void
    {
        $remoteAdvisories = [
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1'),
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-2'),
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-3333', id: 'GHSA-3'),
        ];

        [$new, $removed] = $this->resolver->resolve([], new RemoteSecurityAdvisoryCollection($remoteAdvisories), 'test');

        $this->assertSame([], $removed);
        $this->assertSame(['CVE-2024-2222', 'CVE-2024-3333'], array_map(static fn (SecurityAdvisory $advisory): ?string => $advisory->getCve(), $new));
    }

    public function testResolveCveMovedToUnusedOneBlocksNewAdvisoryWithSameCve(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-1111', id: 'GHSA-1'), 'test');
        $remoteAdvisories = [
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1'),
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-2'),
        ];

        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection($remoteAdvisories), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);
        $this->assertSame('CVE-2024-2222', $advisory->getCve());
    }

    public function testResolveFuzzyMatchDoesNotTakeCveHeldByAnotherAdvisory(): void
    {
        $holder = new SecurityAdvisory($this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1'), 'test');
        $similar = new SecurityAdvisory($this->createRemoteAdvisory('test', id: 'GHSA-old'), 'test');
        $remoteAdvisories = [
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-1'),
            $this->createRemoteAdvisory('test', cve: 'CVE-2024-2222', id: 'GHSA-new'),
        ];

        [$new, $removed] = $this->resolver->resolve([$holder, $similar], new RemoteSecurityAdvisoryCollection($remoteAdvisories), 'test');

        $this->assertSame([], $new);
        $this->assertSame([$similar], $removed);
        $this->assertNull($similar->mergedInto);
        $this->assertNull($similar->getCve());
        $this->assertSame('GHSA-1', $holder->getSourceRemoteId('test'));
    }

    public function testResolveEmpty(): void
    {
        [$new, $removed] = $this->resolver->resolve([], new RemoteSecurityAdvisoryCollection([]), 'test');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);
    }

    public function testRemoveWithdrawnDeletesSingleSourceAdvisory(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test'), 'test');
        $remoteId = $advisory->getSourceRemoteId('test');
        $this->assertNotNull($remoteId);
        $collection = new RemoteSecurityAdvisoryCollection([], ['acme/package' => [$remoteId => true]]);

        [$remaining, $toRemove] = $this->resolver->removeWithdrawn([$advisory], $collection, 'test');

        $this->assertSame([], $remaining);
        $this->assertSame([$advisory], $toRemove);
        // The source is left attached so the caller can delete the whole entity graph at once.
        $this->assertTrue($advisory->hasSources());
    }

    public function testRemoveWithdrawnKeepsAdvisoryWithRemainingSource(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test'), 'test');
        $advisory->addSource('other-id', 'other', null);
        $remoteId = $advisory->getSourceRemoteId('test');
        $this->assertNotNull($remoteId);
        $collection = new RemoteSecurityAdvisoryCollection([], ['acme/package' => [$remoteId => true]]);

        [$remaining, $toRemove] = $this->resolver->removeWithdrawn([$advisory], $collection, 'test');

        $this->assertSame([$advisory], $remaining);
        $this->assertSame([], $toRemove);
        $this->assertNull($advisory->getSourceRemoteId('test'));
        $this->assertNotNull($advisory->getSourceRemoteId('other'));
    }

    public function testRemoveWithdrawnIgnoresUnknownRemoteId(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('test'), 'test');
        $collection = new RemoteSecurityAdvisoryCollection([], ['acme/package' => ['unknown-id' => true]]);

        [$remaining, $toRemove] = $this->resolver->removeWithdrawn([$advisory], $collection, 'test');

        $this->assertSame([$advisory], $remaining);
        $this->assertSame([], $toRemove);
        $this->assertTrue($advisory->hasSources());
    }

    public function testRemoveWithdrawnIgnoresOtherSource(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('other'), 'other');
        $remoteId = $advisory->getSourceRemoteId('other');
        $this->assertNotNull($remoteId);
        $collection = new RemoteSecurityAdvisoryCollection([], ['acme/package' => [$remoteId => true]]);

        [$remaining, $toRemove] = $this->resolver->removeWithdrawn([$advisory], $collection, 'test');

        $this->assertSame([$advisory], $remaining);
        $this->assertSame([], $toRemove);
        $this->assertTrue($advisory->hasSources());
    }

    public function testResolveLinksSharedGhsaDespiteDifferentData(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('github', aliases: ['GHSA-h58v-c6rf-g9f7'], id: 'GHSA-h58v-c6rf-g9f7'), 'github');
        $remoteAdvisory = new RemoteSecurityAdvisory('acme/package/2024-01-01.yaml', 'Totally different title', 'acme/package', '<2.0', 'https://example.com', 'CVE-2024-12345', new \DateTimeImmutable('2020-01-01'), null, [], 'fop', null, ['CVE-2024-12345', 'GHSA-h58v-c6rf-g9f7']);
        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'fop');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);
        $this->assertSame('acme/package/2024-01-01.yaml', $advisory->getSourceRemoteId('fop'));
        $this->assertSame(['CVE-2024-12345', 'GHSA-h58v-c6rf-g9f7'], $advisory->findSecurityAdvisorySource('fop')?->getAliases());
    }

    public function testResolveDoesNotLinkSharedGhsaOfOtherPackage(): void
    {
        $advisory = new SecurityAdvisory($this->createRemoteAdvisory('github', 'acme/other', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github');
        $remoteAdvisory = $this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']);

        [$new, $removed] = $this->resolver->resolve([$advisory], new RemoteSecurityAdvisoryCollection([$remoteAdvisory]), 'fop');

        $this->assertCount(1, $new);
        $this->assertNull($advisory->getSourceRemoteId('fop'));
    }

    public function testFindLinkedAdvisoriesMergesNewerIntoOlder(): void
    {
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github'), 1);
        $fopRemote = $this->createRemoteAdvisory('fop');
        $fop = $this->withId(new SecurityAdvisory($fopRemote, 'fop'), 2);

        // The FriendsOfPHP file now reports the GHSA id it did not have when it was stored
        $collection = new RemoteSecurityAdvisoryCollection([$this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7'], id: $fopRemote->id)]);
        [$remaining, $merges] = $this->link([$fop, $github], $collection, 'fop');

        $this->assertSame([$github], $remaining);
        $this->assertSame([[$github, $fop]], $merges);
    }

    public function testFindLinkedAdvisoriesKeepsOlderFriendsOfPhpAdvisory(): void
    {
        $fop = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 1);
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github'), 2);

        [$remaining, $merges] = $this->link([$github, $fop], new RemoteSecurityAdvisoryCollection([]), 'github');

        $this->assertSame([$fop], $remaining);
        $this->assertSame([[$fop, $github]], $merges);
    }

    public function testFindLinkedAdvisoriesUsesStoredCve(): void
    {
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', cve: 'CVE-2024-12345'), 'github'), 1);
        $fop = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', cve: 'CVE-2024-12345'), 'fop'), 2);

        [, $merges] = $this->link([$github, $fop], new RemoteSecurityAdvisoryCollection([]), 'github');

        $this->assertSame([[$github, $fop]], $merges);
    }

    public function testFindLinkedAdvisoriesIgnoresIdentifierDroppedByCurrentImport(): void
    {
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github'), 1);
        $fopRemote = $this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']);
        $fop = $this->withId(new SecurityAdvisory($fopRemote, 'fop'), 2);

        // A wrong GHSA id was removed from the FriendsOfPHP file again
        $collection = new RemoteSecurityAdvisoryCollection([$this->createRemoteAdvisory('fop', id: $fopRemote->id)]);
        [$remaining, $merges] = $this->link([$github, $fop], $collection, 'fop');

        $this->assertSame([$github, $fop], $remaining);
        $this->assertSame([], $merges);
    }

    public function testFindLinkedAdvisoriesDoesNotMergeAcrossPackages(): void
    {
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', 'acme/other', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github'), 1);
        $fop = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 2);

        [$remaining, $merges] = $this->link([$github, $fop], new RemoteSecurityAdvisoryCollection([]), 'fop');

        $this->assertCount(2, $remaining);
        $this->assertSame([], $merges);
    }

    public function testFindLinkedAdvisoriesDoesNotMergeAdvisoriesOfTheSameSource(): void
    {
        $first = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 1);
        $second = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 2);

        [$remaining, $merges] = $this->link([$first, $second], new RemoteSecurityAdvisoryCollection([]), 'fop');

        $this->assertSame([$first, $second], $remaining);
        $this->assertSame([], $merges);
    }

    public function testFindLinkedAdvisoriesWithoutSharedIdentifier(): void
    {
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', aliases: ['GHSA-h58v-c6rf-g9f7']), 'github'), 1);
        $fop = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-f7wm-x4gw-6m23']), 'fop'), 2);

        [$remaining, $merges] = $this->link([$github, $fop], new RemoteSecurityAdvisoryCollection([]), 'fop');

        $this->assertSame([$github, $fop], $remaining);
        $this->assertSame([], $merges);
    }

    public function testFindLinkedAdvisoriesMergesChainThroughThirdSource(): void
    {
        $first = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('one', aliases: ['GHSA-h58v-c6rf-g9f7']), 'one'), 1);
        $second = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('two', aliases: ['GHSA-f7wm-x4gw-6m23']), 'two'), 2);
        $bridge = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('three', aliases: ['GHSA-h58v-c6rf-g9f7', 'GHSA-f7wm-x4gw-6m23']), 'three'), 3);

        [$remaining, $merges] = $this->link([$first, $second, $bridge], new RemoteSecurityAdvisoryCollection([]), 'three');

        $this->assertSame([$first], $remaining);
        $this->assertSame([[$first, $bridge], [$first, $second]], $merges);
    }

    public function testFindLinkedAdvisoriesDoesNotMergeThroughSkippedAdvisory(): void
    {
        $first = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 1);
        $skipped = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('fop', cve: 'CVE-2024-1234', aliases: ['GHSA-h58v-c6rf-g9f7']), 'fop'), 2);
        $github = $this->withId(new SecurityAdvisory($this->createRemoteAdvisory('github', cve: 'CVE-2024-1234', aliases: ['GHSA-f7wm-x4gw-6m23']), 'github'), 3);

        [$remaining, $merges] = $this->link([$first, $skipped, $github], new RemoteSecurityAdvisoryCollection([]), 'github');

        $this->assertSame([$first, $skipped, $github], $remaining);
        $this->assertSame([], $merges);
    }

    /**
     * @param SecurityAdvisory[] $advisories
     *
     * @return array{SecurityAdvisory[], list<array{SecurityAdvisory, SecurityAdvisory}>}
     */
    private function link(array $advisories, RemoteSecurityAdvisoryCollection $collection, string $sourceName): array
    {
        $this->resolver->refreshImportedSources($advisories, $collection, $sourceName);

        return $this->resolver->findLinkedAdvisories($advisories);
    }

    private function withId(SecurityAdvisory $advisory, int $id): SecurityAdvisory
    {
        new \ReflectionProperty(SecurityAdvisory::class, 'id')->setValue($advisory, $id);

        return $advisory;
    }

    public function testSourceGainingACveHeldByAnotherAdvisoryIsMergedIntoIt(): void
    {
        $friendsOfPhp = new SecurityAdvisory($this->createRemoteAdvisory('friends', 'acme/package', 'CVE-2026-0001'), 'friends');
        $repositoryRemote = $this->createRemoteAdvisory('repository', 'acme/package');
        $repository = new SecurityAdvisory($repositoryRemote, 'repository');

        // the repository advisory now carries the CVE FriendsOfPHP already listed
        $updatedRemote = new RemoteSecurityAdvisory($repositoryRemote->id, $repositoryRemote->title, 'acme/package', '^1.0', $repositoryRemote->link, 'CVE-2026-0001', $repositoryRemote->date, null, [], 'repository', null);
        [$new, $removed] = $this->resolver->resolve([$friendsOfPhp, $repository], new RemoteSecurityAdvisoryCollection([$updatedRemote]), 'repository');

        $this->assertSame([], $new);
        $this->assertSame([$repository], $removed);
        $this->assertSame($repositoryRemote->id, $friendsOfPhp->getSourceRemoteId('repository'));
        $this->assertNull($repository->getCve(), 'the advisory to remove must not take the CVE as well');
    }

    public function testReleaseContestedSourcesDropsSourceWhoseCveAnotherAdvisoryHolds(): void
    {
        $holder = new SecurityAdvisory($this->createRemoteAdvisory('github', 'acme/package', 'CVE-2026-0001'), 'github');
        $previousRemote = $this->createRemoteAdvisory('friends');
        $previous = new SecurityAdvisory($previousRemote, 'friends');
        $previous->addSource('GHSA-0001', 'github', null);

        $updatedRemote = new RemoteSecurityAdvisory($previousRemote->id, $previousRemote->title, 'acme/package', '^1.0', $previousRemote->link, 'CVE-2026-0001', $previousRemote->date, null, [], 'friends', null);
        [$remaining, $toRemove] = $this->resolver->releaseContestedSources([$holder, $previous], new RemoteSecurityAdvisoryCollection([$updatedRemote]), 'friends');

        $this->assertSame([$holder, $previous], $remaining);
        $this->assertSame([], $toRemove);
        $this->assertNull($previous->getSourceRemoteId('friends'));
        $this->assertSame('github', $previous->getSource());
        $this->assertSame('GHSA-0001', $previous->getRemoteId());
    }

    public function testReleaseContestedSourcesRemovesAdvisoryLeftWithoutSources(): void
    {
        $holder = new SecurityAdvisory($this->createRemoteAdvisory('github', 'acme/package', 'CVE-2026-0001'), 'github');
        $previousRemote = $this->createRemoteAdvisory('friends');
        $previous = new SecurityAdvisory($previousRemote, 'friends');

        $updatedRemote = new RemoteSecurityAdvisory($previousRemote->id, $previousRemote->title, 'acme/package', '^1.0', $previousRemote->link, 'CVE-2026-0001', $previousRemote->date, null, [], 'friends', null);
        [$remaining, $toRemove] = $this->resolver->releaseContestedSources([$holder, $previous], new RemoteSecurityAdvisoryCollection([$updatedRemote]), 'friends');

        $this->assertSame([$holder], $remaining);
        $this->assertSame([$previous], $toRemove);
        $this->assertSame($holder, $previous->mergedInto);
    }

    public function testReleaseContestedSourcesKeepsSourcesWithoutConflict(): void
    {
        $holderRemote = $this->createRemoteAdvisory('friends', 'acme/package', 'CVE-2026-0001');
        $holder = new SecurityAdvisory($holderRemote, 'friends');
        $other = new SecurityAdvisory($this->createRemoteAdvisory('friends', 'acme/package', 'CVE-2026-0002'), 'friends');
        $elsewhere = new SecurityAdvisory($this->createRemoteAdvisory('friends', 'acme/other', 'CVE-2026-0003'), 'friends');

        // the CVE is the advisory's own, and the same CVE in another package is no conflict
        $otherRemote = new RemoteSecurityAdvisory((string) $other->getSourceRemoteId('friends'), 'Security Advisory', 'acme/package', '^1.0', 'https://example.org', 'CVE-2026-0002', new \DateTimeImmutable(), null, [], 'friends', null);
        $elsewhereRemote = new RemoteSecurityAdvisory((string) $elsewhere->getSourceRemoteId('friends'), 'Security Advisory', 'acme/other', '^1.0', 'https://example.org', 'CVE-2026-0001', new \DateTimeImmutable(), null, [], 'friends', null);
        $advisories = [$holder, $other, $elsewhere];
        [$remaining, $toRemove] = $this->resolver->releaseContestedSources($advisories, new RemoteSecurityAdvisoryCollection([$holderRemote, $otherRemote, $elsewhereRemote]), 'friends');

        $this->assertSame($advisories, $remaining);
        $this->assertSame([], $toRemove);
        foreach ($advisories as $advisory) {
            $this->assertNotNull($advisory->getSourceRemoteId('friends'));
        }
    }

    public function testCveHolderWinsWhenSeveralAdvisoriesMatchANewSource(): void
    {
        $friendsOfPhp = new SecurityAdvisory($this->createRemoteAdvisory('friends', 'acme/package', 'CVE-2026-0001'), 'friends');
        $repositoryRemote = new RemoteSecurityAdvisory('GHSA-aaaa-bbbb-cccc', 'Security Advisory', 'acme/package', '^1.0', 'https://example.org', null, new \DateTimeImmutable(), null, [], 'repository', null);
        $repository = new SecurityAdvisory($repositoryRemote, 'repository');

        // the global copy shares the repository's id and FriendsOfPHP's CVE: both score 0
        $globalRemote = new RemoteSecurityAdvisory($repositoryRemote->id, $repositoryRemote->title, 'acme/package', '^1.0', $repositoryRemote->link, 'CVE-2026-0001', $repositoryRemote->date, null, [], 'global', null);
        [$new, $removed] = $this->resolver->resolve([$repository, $friendsOfPhp], new RemoteSecurityAdvisoryCollection([$globalRemote]), 'global');

        $this->assertSame([], $new);
        $this->assertSame([], $removed);
        $this->assertSame($repositoryRemote->id, $friendsOfPhp->getSourceRemoteId('global'));
        $this->assertNull($repository->getSourceRemoteId('global'));
        $this->assertNull($repository->getCve());
    }

    /**
     * @param list<string> $aliases
     */
    private function createRemoteAdvisory(string $source, string $packageName = 'acme/package', ?string $cve = null, array $aliases = [], ?string $id = null): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $id ?? uniqid('id-'),
            'Security Advisory',
            $packageName,
            '^1.0',
            'https://example.org',
            $cve,
            new \DateTimeImmutable(),
            null,
            [],
            $source,
            null,
            $aliases,
        );
    }
}
