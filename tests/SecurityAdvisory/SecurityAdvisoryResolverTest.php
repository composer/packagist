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

    private function createRemoteAdvisory(string $source, string $packageName = 'acme/package', ?string $cve = null): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            uniqid('id-'),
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
