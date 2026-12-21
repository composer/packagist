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

namespace App\Tests\Entity;

use App\Entity\SecurityAdvisory;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\FriendsOfPhpSecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\Severity;
use PHPUnit\Framework\TestCase;

class SecurityAdvisoryTest extends TestCase
{
    public function testCalculateDifferenceScore(): void
    {
        $data = [
            'title' => 'Remote Code Execution',
            'link' => 'https://github.com/dedalozzo/pygmentize/issues/1',
            'cve' => null,
            'branches' => [
                '1.x' => [
                    'time' => 1494806400,
                    'versions' => ['<1.2'],
                ],
            ],
            'reference' => 'composer://3f/pygmentize',
        ];

        $remoteAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('3f/pygmentize/2017-05-15.yaml', $data);
        $updatedAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('3f/pygmentize/2017-05-15.yaml', $data);

        $advisory = new SecurityAdvisory($remoteAdvisory, 'source');

        $this->assertSame(0, $advisory->calculateDifferenceScore($updatedAdvisory));
    }

    public function testCalculateDifferenceScoreDoesNotMatchNullCves(): void
    {
        $data = [
            'title' => 'Remote Code Execution',
            'link' => 'https://example.org/advisory/one',
            'cve' => null,
            'branches' => [
                '1.x' => [
                    'time' => 1494806400,
                    'versions' => ['<1.2'],
                ],
            ],
            'reference' => 'composer://acme/security-package',
        ];

        $remoteAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('acme/security-package/2017-05-15.yaml', $data);

        $data['title'] = 'Cross-Site Request Forgery';
        $data['link'] = 'https://example.org/advisory/two';
        $data['branches']['1.x']['versions'] = ['>=2.0', '<2.1'];
        $unrelatedRemoteAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('acme/security-package/2026-08-25.yaml', $data);

        $advisory = new SecurityAdvisory($remoteAdvisory, FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $this->assertSame(5, $advisory->calculateDifferenceScore($unrelatedRemoteAdvisory));
    }

    public function testCalculateDifferenceScoreChangeNameAndCVE(): void
    {
        $remoteAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('league/flysystem/2021-06-24.yaml', [
            'title' => 'TOCTOU Race Condition enabling remote code execution',
            'link' => 'https://github.com/thephpleague/flysystem/security/advisories/GHSA-9f46-5r25-5wfm',
            'cve' => null,
            'branches' => [
                '1.x' => [
                    'time' => '2021-06-23 23:56:59',
                    'versions' => ['<1.1.4'],
                ],
                '2.x' => [
                    'time' => '2021-06-24 00:07:59',
                    'versions' => ['>=2.0.0', '<2.1.1'],
                ],
            ],
            'reference' => 'composer://league/flysystem',
        ]);

        $advisory = new SecurityAdvisory($remoteAdvisory, FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $updatedRemoteAdvisory = RemoteSecurityAdvisory::createFromFriendsOfPhp('league/flysystem/CVE-2021-32708.yaml', [
            'title' => 'TOCTOU Race Condition enabling remote code execution',
            'link' => 'https://github.com/thephpleague/flysystem/security/advisories/GHSA-9f46-5r25-5wfm',
            'cve' => 'CVE-2021-32708',
            'branches' => [
                '1.x' => [
                    'time' => '2021-06-23 23:56:59',
                    'versions' => ['<1.1.4'],
                ],
                '2.x' => [
                    'time' => '2021-06-24 00:07:59',
                    'versions' => ['>=2.0.0', '<2.1.1'],
                ],
            ],
            'reference' => 'composer://league/flysystem',
        ]);

        $this->assertSame(3, $advisory->calculateDifferenceScore($updatedRemoteAdvisory));
    }

    public function testCalculateDifferenceScoreCveXXXX(): void
    {
        $remoteAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('CVE-2022-xxxx: CSRF token missing in forms', 'https://symfony.com/cve-2022-xxxx', 'CVE-2022-xxxx');

        $advisory = new SecurityAdvisory($remoteAdvisory, FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $updatedRemoteAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('CVE-2022-99999999999: CSRF token missing in forms', 'https://symfony.com/cve-2022-99999999999', 'CVE-2022-99999999999');

        $this->assertSame(3, $advisory->calculateDifferenceScore($updatedRemoteAdvisory));
    }

    public function testStoreSeverity(): void
    {
        $friendsOfPhpRemoteAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('CVE-2022-xxxx: CSRF token missing in forms', 'https://symfony.com/cve-2022-xxxx', 'CVE-2022-xxxx');
        $gitHubRemoteAdvisor = $this->generateGitHubAdvisory(null);
        $advisory = new SecurityAdvisory($friendsOfPhpRemoteAdvisory, $friendsOfPhpRemoteAdvisory->source);

        $this->assertNull($advisory->getSeverity(), "FriendsOfPHP doesn't provide severity information");
        $advisory->addSource($gitHubRemoteAdvisor->id, GitHubSecurityAdvisoriesSource::SOURCE_NAME, null);
        $advisory->updateAdvisory($this->generateGitHubAdvisory(Severity::HIGH));
        $this->assertSame(Severity::HIGH, $advisory->getSeverity(), 'GitHub should update the advisory severity');
        $this->assertSame(Severity::HIGH, $advisory->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME)?->getSeverity(), 'GitHub should update the source data');

        $advisory->updateAdvisory($this->generateGitHubAdvisory(Severity::MEDIUM));
        $this->assertSame(Severity::MEDIUM, $advisory->getSeverity(), 'GitHub should update the advisory severity');
        $this->assertSame(Severity::MEDIUM, $advisory->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME)?->getSeverity(), 'GitHub should update the source data');

        $advisory->updateAdvisory($friendsOfPhpRemoteAdvisory);
        $this->assertSame(Severity::MEDIUM, $advisory->getSeverity(), "FriendsOfPHP shouldn't reset the severity information");

        $advisory->updateAdvisory($this->generateGitHubAdvisory(Severity::HIGH));
        $this->assertSame(Severity::HIGH, $advisory->getSeverity(), 'GitHub should update the advisory severity');
        $this->assertSame(Severity::HIGH, $advisory->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME)?->getSeverity(), 'GitHub should update the source data');
    }

    public function testCalculateDifferenceScoreSharedGhsa(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null, ['GHSA-h58v-c6rf-g9f7']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $fopAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('Completely different title', 'https://example.org', 'CVE-2022-24894', 'GHSA-h58v-c6rf-g9f7');

        $this->assertSame(0, $advisory->calculateDifferenceScore($fopAdvisory));
        $this->assertGreaterThan(3, $advisory->calculateDifferenceScore($this->generateFriendsOfPhpRemoteAdvisory('Completely different title', 'https://example.org', 'CVE-2022-24894')));
    }

    public function testCalculateDifferenceScoreSharedGhsaOtherPackage(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null, ['GHSA-h58v-c6rf-g9f7']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $remote = new RemoteSecurityAdvisory('GHSA-h58v-c6rf-g9f7', 'Tile', 'symfony/http-kernel', '', 'https://github.com/advisories/GHSA-h58v-c6rf-g9f7', null, new \DateTimeImmutable(), null, [], GitHubSecurityAdvisoriesSource::SOURCE_NAME, null, ['GHSA-h58v-c6rf-g9f7']);

        $this->assertGreaterThan(3, $advisory->calculateDifferenceScore($remote));
    }

    public function testGetIdentifiers(): void
    {
        $advisory = new SecurityAdvisory($this->generateFriendsOfPhpRemoteAdvisory('Title', 'https://example.org', 'CVE-2022-24894'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $advisory->addSource('GHSA-1234-1234-1234', GitHubSecurityAdvisoriesSource::SOURCE_NAME, null, ['GHSA-1234-1234-1234', 'CVE-2022-24894']);

        $this->assertSame(['CVE-2022-24894', 'GHSA-1234-1234-1234'], $advisory->getIdentifiers());
    }

    public function testAbsorbSourcesPromotesFriendsOfPhpSource(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(Severity::HIGH), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $fopRemote = $this->generateFriendsOfPhpRemoteAdvisory('FriendsOfPHP title', 'https://example.org', 'CVE-2022-24894');
        $other = new SecurityAdvisory($fopRemote, FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $advisory->absorbSources($other);

        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
        $this->assertSame($fopRemote->id, $advisory->getRemoteId());
        $this->assertSame('GHSA-1234-1234-1234', $advisory->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertSame(['CVE-2022-24894'], $advisory->findSecurityAdvisorySource(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME)?->getAliases());

        // The data of the new main source is taken over on its next update, as for any other added source
        $advisory->updateAdvisory($fopRemote);
        $this->assertSame('FriendsOfPHP title', $advisory->getTitle());
        $this->assertSame('CVE-2022-24894', $advisory->getCve());
        $this->assertSame(Severity::HIGH, $advisory->getSeverity());
    }

    public function testAbsorbSourcesBumpsUpdatedAt(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $updatedAt = new \ReflectionProperty(SecurityAdvisory::class, 'updatedAt');
        $updatedAt->setValue($advisory, new \DateTimeImmutable('2020-01-01'));

        $advisory->absorbSources(new SecurityAdvisory($this->generateFriendsOfPhpRemoteAdvisory('Title', 'https://example.org', 'CVE-2022-24894'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));

        $this->assertGreaterThan(new \DateTimeImmutable('2020-01-01'), $updatedAt->getValue($advisory));
    }

    public function testSourceChangesBumpUpdatedAt(): void
    {
        $remote = $this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234']);
        $advisory = new SecurityAdvisory($remote, GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $source = $advisory->findSecurityAdvisorySource(GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->assertNotNull($source);
        $old = new \DateTimeImmutable('2020-01-01');

        $this->setUpdatedAt($advisory, $old);
        $advisory->refreshSource($source, $remote);
        $advisory->updateAdvisory($remote);
        $this->assertEquals($old, $advisory->getUpdatedAt(), 'an unchanged source keeps updatedAt');

        $advisory->refreshSource($source, $this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234', 'CVE-2022-24894']));
        $this->assertGreaterThan($old, $advisory->getUpdatedAt());

        $this->setUpdatedAt($advisory, $old);
        $advisory->refreshSource($source, $this->generateGitHubAdvisory(null, ['CVE-2022-24894', 'GHSA-1234-1234-1234']));
        $this->assertEquals($old, $advisory->getUpdatedAt(), 'reordered aliases keep updatedAt');

        $this->setUpdatedAt($advisory, $old);
        $advisory->addSource('symfony/framework-bundle/CVE-2022-24894.yaml', FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, null);
        $this->assertGreaterThan($old, $advisory->getUpdatedAt());

        $this->setUpdatedAt($advisory, $old);
        $advisory->removeSource('Unknown');
        $this->assertEquals($old, $advisory->getUpdatedAt());
        $advisory->removeSource(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $this->assertGreaterThan($old, $advisory->getUpdatedAt());
    }

    public function testAbsorbSourcesKeepsFriendsOfPhpData(): void
    {
        $advisory = new SecurityAdvisory($this->generateFriendsOfPhpRemoteAdvisory('FriendsOfPHP title', 'https://example.org', 'CVE-2022-24894'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $other = new SecurityAdvisory($this->generateGitHubAdvisory(Severity::HIGH), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $advisory->absorbSources($other);

        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
        $this->assertSame('FriendsOfPHP title', $advisory->getTitle());
        $this->assertSame('GHSA-1234-1234-1234', $advisory->getSourceRemoteId(GitHubSecurityAdvisoriesSource::SOURCE_NAME));
    }

    public function testCalculateDifferenceScoreMatchesTheSameGhsaIdFromAnotherSource(): void
    {
        $repositoryAdvisory = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/framework-bundle');
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositoryAdvisory->source);

        // the global copy differs in link, date and CVE, which on their own would be too many differences
        $globalAdvisory = new RemoteSecurityAdvisory(
            'GHSA-1234-1234-1234',
            'Tile',
            'symfony/framework-bundle',
            '<1.0',
            'https://github.com/advisories/GHSA-1234-1234-1234',
            'CVE-2026-1234',
            new \DateTimeImmutable('2026-12-01'),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            null,
            ['GHSA-1234-1234-1234', 'CVE-2026-1234'],
        );
        $this->assertSame(0, $advisory->calculateDifferenceScore($globalAdvisory));

        $otherPackage = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/other');
        $this->assertGreaterThan(3, $advisory->calculateDifferenceScore($otherPackage));

        $otherGhsa = $this->generateRepositoryAdvisory('GHSA-9999-9999-9999', 'symfony/framework-bundle');
        $this->assertNotSame(0, $advisory->calculateDifferenceScore($otherGhsa));
    }

    public function testTheRepositorySourceTakesPrecedenceOverTheGlobalGitHubSource(): void
    {
        $repositoryAdvisory = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/framework-bundle');
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositoryAdvisory->source);
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());

        $advisory->addSource('GHSA-1234-1234-1234', GitHubSecurityAdvisoriesSource::SOURCE_NAME, null);
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());

        // once the repository drops it, the global source keeps the advisory alive
        $this->assertTrue($advisory->removeSource(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertTrue($advisory->hasSources());
        $this->assertSame(GitHubSecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
    }

    public function testFriendsOfPhpOverridesTheRepositorySource(): void
    {
        $repositoryAdvisory = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/framework-bundle');
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositoryAdvisory->source);
        $advisory->addSource($repositoryAdvisory->id, GitHubSecurityAdvisoriesSource::SOURCE_NAME, null);
        $friendsOfPhpAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('FriendsOfPHP title', 'https://example.org', 'CVE-2022-24894');

        $advisory->addSource($friendsOfPhpAdvisory->id, $friendsOfPhpAdvisory->source, null);
        $advisory->updateAdvisory($friendsOfPhpAdvisory);
        $advisory->updateAdvisory($repositoryAdvisory);

        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
        $this->assertSame($friendsOfPhpAdvisory->id, $advisory->getRemoteId());
        $this->assertSame($friendsOfPhpAdvisory->affectedVersions, $advisory->getAffectedVersions());

        $this->assertTrue($advisory->removeSource(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME));
        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
    }

    public function testTheGlobalGitHubSourceDoesNotTakeOverFromFriendsOfPhp(): void
    {
        $friendsOfPhpRemoteAdvisory = $this->generateFriendsOfPhpRemoteAdvisory('CVE-2022-xxxx: CSRF token missing in forms', 'https://symfony.com/cve-2022-xxxx', 'CVE-2022-xxxx');
        $advisory = new SecurityAdvisory($friendsOfPhpRemoteAdvisory, $friendsOfPhpRemoteAdvisory->source);

        $advisory->addSource('GHSA-1234-1234-1234', GitHubSecurityAdvisoriesSource::SOURCE_NAME, null);
        $this->assertSame(FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
    }

    public function testTheMainSourceClearsACveNoOtherSourceReports(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234', 'CVE-2026-1234'], 'CVE-2026-1234'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $advisory->updateAdvisory($this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234']));

        $this->assertNull($advisory->getCve());
    }

    public function testTheCveIsKeptWhileAnotherSourceReportsIt(): void
    {
        $repositoryAdvisory = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/framework-bundle');
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositoryAdvisory->source);
        $globalAdvisory = $this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234', 'CVE-2026-1234'], 'CVE-2026-1234');
        $advisory->addSource($globalAdvisory->id, $globalAdvisory->source, null, $globalAdvisory->aliases);
        $advisory->updateAdvisory($globalAdvisory);
        $this->assertSame('CVE-2026-1234', $advisory->getCve());

        // the maintainer's copy still has no CVE
        $advisory->updateAdvisory($repositoryAdvisory);

        $this->assertSame(GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME, $advisory->getSource());
        $this->assertSame('CVE-2026-1234', $advisory->getCve());
    }

    public function testTheCveIsClearedOnceEverySourceDropsIt(): void
    {
        $repositoryAdvisory = $this->generateRepositoryAdvisory('GHSA-1234-1234-1234', 'symfony/framework-bundle');
        $advisory = new SecurityAdvisory($repositoryAdvisory, $repositoryAdvisory->source);
        $globalAdvisory = $this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234', 'CVE-2026-1234'], 'CVE-2026-1234');
        $advisory->addSource($globalAdvisory->id, $globalAdvisory->source, null, $globalAdvisory->aliases);
        $advisory->updateAdvisory($globalAdvisory);

        // the global copy drops the CVE, which only the main source can clear
        $advisory->updateAdvisory($this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234']));
        $this->assertSame('CVE-2026-1234', $advisory->getCve());

        $advisory->updateAdvisory($repositoryAdvisory);

        $this->assertNull($advisory->getCve());
    }

    public function testAnAdvisoryWhoseAffectedVersionsIncludeAFixedVersionIsBlocked(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null)->withAffectedVersions('<=1.5.0')->withFixedVersions(['1.5.0']), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $this->assertTrue($advisory->isBlocked());
        $this->assertTrue($advisory->isAutomaticallyBlocked());
        $this->assertSame(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, $advisory->getBlockedReason());
        $this->assertSame('<=1.5.0', $advisory->getAffectedVersions());
    }

    public function testAnAdvisoryWithValidAffectedVersionsIsNotBlocked(): void
    {
        $advisory = new SecurityAdvisory($this->generateGitHubAdvisory(null)->withAffectedVersions('<=1.5.0'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $this->assertFalse($advisory->isBlocked());
        $this->assertNull($advisory->getBlockedReason());
    }

    public function testAnAutomaticBlockIsLiftedOnceTheSourceIsCorrected(): void
    {
        $remoteAdvisory = $this->generateGitHubAdvisory(null)->withAffectedVersions('<=1.5.0')->withFixedVersions(['1.5.0']);
        $advisory = new SecurityAdvisory($remoteAdvisory, GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $this->setUpdatedAt($advisory, new \DateTimeImmutable('2020-01-01'));

        $advisory->updateAdvisory($remoteAdvisory->withAffectedVersions('>=2.0,<1.0'));
        $this->assertSame(AdvisoryBlockReason::AffectedVersionsMatchNothing->value, $advisory->getBlockedReason());
        $this->assertSame('>=2.0,<1.0', $advisory->getAffectedVersions());

        $this->setUpdatedAt($advisory, new \DateTimeImmutable('2020-01-01'));
        $advisory->updateAdvisory($remoteAdvisory->withAffectedVersions('<1.5.0'));

        $this->assertFalse($advisory->isBlocked());
        $this->assertSame('<1.5.0', $advisory->getAffectedVersions());
        $this->assertGreaterThan(new \DateTimeImmutable('2020-01-01'), $advisory->getUpdatedAt());
    }

    public function testAPublishedAdvisoryIsBlockedWhenTheSourceBreaksIt(): void
    {
        $remoteAdvisory = $this->generateGitHubAdvisory(null)->withAffectedVersions('>=1.0,<1.5.0')->withFixedVersions(['1.5.0']);
        $advisory = new SecurityAdvisory($remoteAdvisory, GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $advisory->updateAdvisory($remoteAdvisory->withAffectedVersions('>=1.0'));

        $this->assertSame(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, $advisory->getBlockedReason());
        $this->assertSame('>=1.0', $advisory->getAffectedVersions());

        $updatedAt = new \DateTimeImmutable('2020-01-01');
        $this->setUpdatedAt($advisory, $updatedAt);
        $advisory->updateAdvisory($remoteAdvisory->withAffectedVersions('>=1.0'));
        $this->assertEquals($updatedAt, $advisory->getUpdatedAt());
    }

    public function testABlockAnAdminSetIsNotLiftedBySyncs(): void
    {
        $remoteAdvisory = $this->generateGitHubAdvisory(null)->withAffectedVersions('<1.5.0')->withFixedVersions(['1.5.0']);
        $advisory = new SecurityAdvisory($remoteAdvisory, GitHubSecurityAdvisoriesSource::SOURCE_NAME);

        $advisory->block('Disputed by the maintainers');
        $advisory->updateAdvisory($remoteAdvisory);
        $advisory->updateAdvisory($remoteAdvisory->withAffectedVersions('<=1.5.0'));

        $this->assertSame('Disputed by the maintainers', $advisory->getBlockedReason());
        $this->assertFalse($advisory->isAutomaticallyBlocked());

        $this->setUpdatedAt($advisory, new \DateTimeImmutable('2020-01-01'));
        $advisory->unblock();
        $this->assertFalse($advisory->isBlocked());
        $this->assertGreaterThan(new \DateTimeImmutable('2020-01-01'), $advisory->getUpdatedAt());
    }

    public function testBrokenAffectedVersionsOfASecondarySourceAreIgnored(): void
    {
        $advisory = new SecurityAdvisory($this->generateFriendsOfPhpRemoteAdvisory('Title', 'https://example.org', 'CVE-2026-1234', 'GHSA-1234-1234-1234'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);
        $globalAdvisory = $this->generateGitHubAdvisory(null, ['GHSA-1234-1234-1234'], 'CVE-2026-1234')->withAffectedVersions('*')->withFixedVersions(['6.0.4']);
        $advisory->addSource($globalAdvisory->id, $globalAdvisory->source, null, $globalAdvisory->aliases);

        $advisory->updateAdvisory($globalAdvisory);

        $this->assertFalse($advisory->isBlocked());
    }

    public function testFriendsOfPhpAdvisoriesAreCheckedToo(): void
    {
        $advisory = new SecurityAdvisory($this->generateFriendsOfPhpRemoteAdvisory('Title', 'https://example.org', 'CVE-2026-1234')->withAffectedVersions('<1.5.5e'), FriendsOfPhpSecurityAdvisoriesSource::SOURCE_NAME);

        $this->assertSame(AdvisoryBlockReason::InvalidAffectedVersions->value, $advisory->getBlockedReason());
    }

    private function setUpdatedAt(SecurityAdvisory $advisory, \DateTimeImmutable $updatedAt): void
    {
        new \ReflectionProperty(SecurityAdvisory::class, 'updatedAt')->setValue($advisory, $updatedAt);
    }

    private function generateRepositoryAdvisory(string $ghsaId, string $packageName): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $ghsaId,
            'Tile',
            $packageName,
            '<1.0',
            'https://github.com/symfony/symfony/security/advisories/'.$ghsaId,
            null,
            new \DateTimeImmutable('2026-11-28'),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME,
            null,
            [$ghsaId],
        );
    }

    /**
     * @param list<string> $aliases
     */
    private function generateGitHubAdvisory(?Severity $severity, array $aliases = [], ?string $cve = null): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            'GHSA-1234-1234-1234',
            'Tile',
            'symfony/framework-bundle',
            '',
            'https://github.com/advisories/GHSA-1234-1234-1234',
            $cve,
            new \DateTimeImmutable(),
            null,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            $severity,
            $aliases,
        );
    }

    private function generateFriendsOfPhpRemoteAdvisory(string $title, string $link, string $cve, ?string $ghsa = null): RemoteSecurityAdvisory
    {
        return RemoteSecurityAdvisory::createFromFriendsOfPhp(\sprintf('symfony/framework-bundle/%s.yaml', $cve), [
            'title' => $title,
            'link' => $link,
            'cve' => $cve,
            'ghsa' => $ghsa,
            'branches' => [
                '5.3.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=5.3.14', '<=5.3.14'],
                ],
                '5.4.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=5.4.3', '<=5.4.3'],
                ],
                '6.0.x' => [
                    'time' => '2022-01-29 12:00:00',
                    'versions' => ['>=6.0.3', '<=6.0.3'],
                ],
            ],
            'reference' => 'composer://symfony/framework-bundle',
        ]);
    }
}
