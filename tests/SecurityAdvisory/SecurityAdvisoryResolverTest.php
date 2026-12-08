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
        $this->assertSame(['CVE-2024-2222', 'CVE-2024-3333'], array_map(static fn (SecurityAdvisory $advisory) => $advisory->getCve(), $new));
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

    private function createRemoteAdvisory(string $source, string $packageName = 'acme/package', ?string $cve = null, ?string $id = null): RemoteSecurityAdvisory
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
        );
    }
}
