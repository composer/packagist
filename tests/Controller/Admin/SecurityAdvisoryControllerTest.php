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

namespace App\Tests\Controller\Admin;

use App\Entity\SecurityAdvisory;
use App\SecurityAdvisory\AdvisoryBlockReason;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\Tests\IntegrationTestCase;

class SecurityAdvisoryControllerTest extends IntegrationTestCase
{
    public function testListsOnlyBlockedAdvisories(): void
    {
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $automatic = $this->advisory('GHSA-aaaa-aaaa-aaaa', 'acme/forms', '<=1.5.0');
        $byAdmin = $this->advisory('GHSA-bbbb-bbbb-bbbb', 'acme/tables', '<1.5.0');
        $byAdmin->block('Disputed by the maintainers');
        $published = $this->advisory('GHSA-cccc-cccc-cccc', 'acme/forms', '<1.5.0');
        $this->store($admin, $automatic, $byAdmin, $published);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/security-advisories/');
        self::assertResponseIsSuccessful();
        self::assertSame($this->listedIds([$automatic->getPackagistAdvisoryId(), $byAdmin->getPackagistAdvisoryId()]), $this->listedIds($crawler->filter('tr[data-advisory]')->each(static fn ($row) => $row->attr('data-advisory'))));
        self::assertStringContainsString(AdvisoryBlockReason::AffectedVersionsIncludeFixedVersion->value, $crawler->filter('tr[data-advisory="'.$automatic->getPackagistAdvisoryId().'"]')->text());
        self::assertStringContainsString('Disputed by the maintainers', $crawler->filter('tr[data-advisory="'.$byAdmin->getPackagistAdvisoryId().'"]')->text());

        $crawler = $this->client->request('GET', '/admin/security-advisories/?origin=automatic');
        self::assertSame([$automatic->getPackagistAdvisoryId()], $crawler->filter('tr[data-advisory]')->each(static fn ($row) => $row->attr('data-advisory')));
        $crawler = $this->client->request('GET', '/admin/security-advisories/?origin=admin');
        self::assertSame([$byAdmin->getPackagistAdvisoryId()], $crawler->filter('tr[data-advisory]')->each(static fn ($row) => $row->attr('data-advisory')));
        $crawler = $this->client->request('GET', '/admin/security-advisories/?package=tables');
        self::assertSame([$byAdmin->getPackagistAdvisoryId()], $crawler->filter('tr[data-advisory]')->each(static fn ($row) => $row->attr('data-advisory')));
    }

    // js/search.js reads q, query, type and tags off any page's URL and shows package search results
    public function testFilterNamesDoNotCollideWithTheGlobalSearch(): void
    {
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $this->store($admin);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/security-advisories/');
        self::assertResponseIsSuccessful();

        $filters = $crawler->filter('form[action="/admin/security-advisories/"]');
        self::assertCount(1, $filters);
        foreach (['q', 'query', 'type', 'tags'] as $reserved) {
            self::assertCount(0, $filters->filter('[name="'.$reserved.'"]'), $reserved.' is read by js/search.js');
        }
        self::assertCount(1, $filters->filter('[name="package"]'));
    }

    public function testUnblockingFromTheListReturnsToIt(): void
    {
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $advisory = $this->advisory('GHSA-bbbb-bbbb-bbbb', 'acme/tables', '<1.5.0');
        $advisory->block('Disputed by the maintainers');
        $this->store($admin, $advisory);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/security-advisories/');
        $this->client->submit($crawler->filter('tr[data-advisory] form')->form());

        self::assertResponseRedirects('/admin/security-advisories/');
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('tr[data-advisory]'));
    }

    public function testBlockingAndUnblockingNeedAConfirmationOnAProtectedAccount(): void
    {
        $admin = self::createUser('advisoryadmin', 'advisoryadmin@example.org', roles: ['ROLE_ADMIN_SECURITY_ADVISORIES']);
        $blocked = $this->advisory('GHSA-bbbb-bbbb-bbbb', 'acme/tables', '<1.5.0');
        $blocked->block('Disputed by the maintainers');
        $published = $this->advisory('GHSA-cccc-cccc-cccc', 'acme/forms', '<1.5.0');
        $this->store($admin, $blocked, $published);
        $this->addHardwareKey($admin, 'Key');
        $admin->enableAdvancedAccountProtection(new \DateTimeImmutable());
        $this->store($admin);

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/security-advisories/');
        self::assertResponseIsSuccessful();
        $unblock = $crawler->filter('tr[data-advisory] form')->form();

        $this->client->submit($unblock);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->request('POST', '/admin/security-advisories/'.$published->getPackagistAdvisoryId().'/block', ['reason' => 'Disputed']);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/profile/security/confirm', (string) $this->client->getResponse()->headers->get('Location'));

        self::getEM()->clear();
        self::assertTrue($this->reloadAdvisory($blocked)->isBlocked());
        self::assertFalse($this->reloadAdvisory($published)->isBlocked());

        $this->proveRecentConfirmation($admin);
        $this->client->submit($unblock);
        self::assertResponseRedirects('/admin/security-advisories/');
        self::getEM()->clear();
        self::assertFalse($this->reloadAdvisory($blocked)->isBlocked());
    }

    public function testDeniedWithoutTheSecurityAdvisoryAdminRole(): void
    {
        $mod = self::createUser('pkgmod', 'pkgmod@example.org', roles: ['ROLE_DISABLE_PACKAGES']);
        $this->store($mod);

        $this->client->loginUser($mod);
        $this->client->request('GET', '/admin/security-advisories/');

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string|null> $ids
     *
     * @return list<string|null>
     */
    private function listedIds(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private function reloadAdvisory(SecurityAdvisory $advisory): SecurityAdvisory
    {
        $reloaded = self::getEM()->getRepository(SecurityAdvisory::class)->find($advisory->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function advisory(string $id, string $packageName, string $affectedVersions): SecurityAdvisory
    {
        return new SecurityAdvisory(new RemoteSecurityAdvisory(
            $id,
            'Title of '.$id,
            $packageName,
            $affectedVersions,
            'https://github.com/advisories/'.$id,
            null,
            new \DateTimeImmutable('2026-12-01'),
            SecurityAdvisory::PACKAGIST_ORG,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            null,
            fixedVersions: ['1.5.0'],
        ), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
    }
}
