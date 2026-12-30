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

use App\Entity\AuditRecord;
use App\Entity\MaintainerInvitation;
use App\Entity\User;
use App\Log\AuditLogEventType;
use App\Service\IpGeolocator;
use App\Tests\IntegrationTestCase;
use App\Util\IpAddress;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class AdminAuditLogControllerTest extends IntegrationTestCase
{
    public function testViewOrganizationCreatedAuditLog(): void
    {
        $user = self::createUser('orgcreator', 'orgcreator@example.com', roles: ['ROLE_AUDITOR']);
        $organization = self::createOrganization('acme', 'ACME Corp');
        $this->store($user, $organization);

        $this->store(AuditRecord::organizationCreated($organization->id, $organization->slug, $organization->displayName, $user));

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/admin/audit-log');
        static::assertResponseIsSuccessful();

        $types = $crawler->filter('[data-test=log-type]')->each(static fn ($element): string => trim($element->text()));
        static::assertContains('Organization created', $types);

        $link = $crawler->filter('a[href="/organizations/acme"]');
        static::assertCount(1, $link);
        static::assertSame('ACME Corp', trim($link->text()));
    }

    /**
     * The display templates are shared with the public transparency log, which has no internal
     * moderation notes at all, so the note has to survive on this side.
     */
    public function testAuditLogShowsTheInternalModerationNote(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $package = self::createPackage('vendor1/deleted', 'https://github.com/vendor1/deleted');
        $this->store($auditor, $package);

        $this->store(AuditRecord::packageDeleted($package, $auditor, 'spam', 'reporter jane, ticket #42'));

        $this->client->loginUser($auditor);
        $crawler = $this->client->request('GET', '/admin/audit-log');
        static::assertResponseIsSuccessful();

        $details = $crawler->filter('td.audit-log-details')->text();
        static::assertStringContainsString('Reason: spam', $details);
        static::assertStringContainsString('Internal reason: reporter jane, ticket #42', $details);
        static::assertSame('Internal reason: reporter jane, ticket #42', $crawler->filter('td.audit-log-details span.admin-only')->first()->text());
        static::assertCount(1, $crawler->filter('[data-test=admin-only-legend]'));

        // the shared templates link to the transparency log's filters, which differ from this page's
        static::assertCount(0, $crawler->filter('[data-test="log-search-link"]'));
    }

    public function testAuditorCanLookUpAnIpOnDemand(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $this->store($auditor);
        $this->givenPasswordChangeFrom($auditor, '203.0.113.7');
        $ipinfo = $this->givenIpinfoResponse(['country_code' => 'DE', 'country' => 'Germany', 'asn' => 'AS64500', 'as_name' => 'Example Hosting']);

        $this->client->loginUser($auditor);
        $crawler = $this->client->request('GET', '/admin/audit-log');
        static::assertResponseIsSuccessful();

        // Both copies of the IP, the column and the one under the details on small screens
        $buttons = $crawler->filter('[data-ip-info-url]');
        static::assertSame(['/admin/ip-info/203.0.113.7', '/admin/ip-info/203.0.113.7'], $buttons->extract(['data-ip-info-url']));
        static::assertSame(0, $ipinfo->getRequestsCount(), 'Lookups only happen on demand');

        $this->client->request('GET', '/admin/ip-info/203.0.113.7');
        static::assertResponseIsSuccessful();
        static::assertSame(
            ['location' => ['countryCode' => 'DE', 'country' => 'Germany', 'asn' => 'AS64500', 'asName' => 'Example Hosting']],
            json_decode((string) $this->client->getResponse()->getContent(), true),
        );
    }

    public function testNoLookupButtonWithoutAnIpinfoToken(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $this->store($auditor);
        $this->givenPasswordChangeFrom($auditor, '203.0.113.7');

        $this->client->loginUser($auditor);
        $crawler = $this->client->request('GET', '/admin/audit-log');

        static::assertResponseIsSuccessful();
        static::assertSame('203.0.113.7', trim($crawler->filter('td.audit-log-ip')->text()));
        static::assertCount(0, $crawler->filter('[data-ip-info-url]'));
    }

    public function testIpLookupIsForAuditorsOnly(): void
    {
        $moderator = self::createUser('moderator', 'moderator@example.com', roles: ['ROLE_EDIT_PACKAGES']);
        $this->store($moderator);
        $ipinfo = $this->givenIpinfoResponse(['country_code' => 'DE', 'country' => 'Germany']);

        $this->client->loginUser($moderator);
        $this->client->request('GET', '/admin/ip-info/203.0.113.7');

        static::assertResponseStatusCodeSame(403);
        static::assertSame(0, $ipinfo->getRequestsCount());
    }

    public function testIpLookupRejectsWhatIsNotAnIp(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $this->store($auditor);
        $ipinfo = $this->givenIpinfoResponse(['country_code' => 'DE', 'country' => 'Germany']);

        $this->client->loginUser($auditor);
        $this->client->request('GET', '/admin/ip-info/1.2.3');

        static::assertResponseStatusCodeSame(404);
        static::assertSame(0, $ipinfo->getRequestsCount());
    }

    public function testIpLookupWithoutResult(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $this->store($auditor);
        $this->givenIpinfoResponse(['ip' => '10.0.0.1', 'bogon' => true]);

        $this->client->loginUser($auditor);
        $this->client->request('GET', '/admin/ip-info/10.0.0.1');

        static::assertResponseIsSuccessful();
        static::assertSame(['location' => null], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testFailedIpLookupIsReportedSoItCanBeRetried(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $this->store($auditor);
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 429]),
            new MockResponse((string) json_encode(['country_code' => 'DE', 'country' => 'Germany'])),
        ]);
        self::getContainer()->set(IpGeolocator::class, new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret'));

        $this->client->loginUser($auditor);
        $this->client->request('GET', '/admin/ip-info/203.0.113.7');
        static::assertResponseStatusCodeSame(503);

        $this->client->request('GET', '/admin/ip-info/203.0.113.7');
        static::assertResponseIsSuccessful();
        static::assertSame('Germany', json_decode((string) $this->client->getResponse()->getContent(), true)['location']['country'] ?? null);
    }

    private function givenPasswordChangeFrom(User $user, string $ip): void
    {
        $record = AuditRecord::passwordChanged($user, $user);
        self::getEM()->getRepository(AuditRecord::class)->insert($record);
        // insert() takes the IP from the current request, and a test has none.
        self::getService(Connection::class)->executeStatement(
            'UPDATE audit_log SET ip = ? WHERE id = ?',
            [IpAddress::stringToBinary($ip), $record->id->toBinary()],
        );
    }

    /**
     * @param array<string, string|bool> $body
     */
    private function givenIpinfoResponse(array $body): MockHttpClient
    {
        $client = new MockHttpClient(new MockResponse((string) json_encode($body)));
        self::getContainer()->set(IpGeolocator::class, new IpGeolocator($client, new ArrayAdapter(), new NullLogger(), 'secret'));

        return $client;
    }

    #[DataProvider('filterProvider')]
    public function testViewAuditLogs(array $filters, array $expected): void
    {
        $user = self::createUser('testuser', 'test@example.com', roles: ['ROLE_AUDITOR']);
        $package = self::createPackage('vendor1/package1', 'https://github.com/vendor1/package1', maintainers: [$user]);

        $this->store($user, $package);

        $auditRecord1 = AuditRecord::canonicalUrlChange($package, $user, 'https://github.com/vendor1/package1-new');
        $auditRecord = AuditRecord::packageDeleted($package, $user);

        $this->store($auditRecord1, $auditRecord);

        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/admin/audit-log?'.http_build_query($filters));
        static::assertResponseIsSuccessful();

        $rows = $crawler->filter('[data-test=log-type]');
        static::assertSame($expected, $rows->each(static fn ($element): string => trim($element->text())));
    }

    public function testViewAuditLogsFilteredByUsername(): void
    {
        $actor = self::createUser('actoruser', 'actor@example.com', roles: ['ROLE_AUDITOR']);
        $maintainer = self::createUser('naderman', 'nader@example.com');
        $package = self::createPackage('vendor1/package1', 'https://github.com/vendor1/package1', maintainers: [$actor]);

        $this->store($actor, $maintainer, $package);
        $this->store(AuditRecord::maintainerAdded($package, $maintainer, $actor));

        $this->client->loginUser($actor);

        // The link on /users/naderman/ hits this exact path; it used to time out scanning the JSON.
        // The search is case-insensitive and matches the record where naderman is the subject user.
        $crawler = $this->client->request('GET', '/admin/audit-log?'.http_build_query(['user' => 'NADERMAN']));
        static::assertResponseIsSuccessful();
        $rowTexts = $crawler->filter('[data-test=log-type]')->each(static fn ($element): string => trim($element->text()));
        static::assertContains('Maintainer added', $rowTexts);

        // A username with no records returns an empty, non-crashing result
        $crawler = $this->client->request('GET', '/admin/audit-log?'.http_build_query(['user' => 'nobody']));
        static::assertResponseIsSuccessful();
        static::assertCount(0, $crawler->filter('[data-test=log-type]'));
    }

    public function testAcceptedTransferIsShownAndFoundByTheInvitingUser(): void
    {
        $auditor = self::createUser('auditor', 'auditor@example.com', roles: ['ROLE_AUDITOR']);
        $anna = self::createUser('anna', 'anna@example.org');
        $ben = self::createUser('ben', 'ben@example.org');
        $package = self::createPackage('acme/billing', 'https://github.com/acme/billing', maintainers: [$anna]);
        $this->store($auditor, $anna, $ben, $package);
        $invitation = new MaintainerInvitation($package, $ben, $anna);
        $this->store(
            AuditRecord::maintainerInvited($package, $ben, $anna),
            AuditRecord::maintainerAdded($package, $ben, $ben, $invitation),
            AuditRecord::packageTransferred($package, $ben, [$anna], [$ben], $invitation),
        );

        $this->client->loginUser($auditor);
        $crawler = $this->client->request('GET', '/admin/audit-log?'.http_build_query(['actor' => 'anna']));
        static::assertResponseIsSuccessful();

        $details = [];
        foreach ($crawler->filter('[data-test=log-type]') as $i => $type) {
            $details[trim($type->textContent)] = $crawler->filter('td.audit-log-details')->eq($i)->text();
        }
        static::assertArrayHasKey('Maintainer invited', $details);
        static::assertStringNotContainsString('Invited by:', $details['Maintainer invited']);
        static::assertArrayHasKey('Maintainer added', $details);
        static::assertStringContainsString('Invited by: anna', $details['Maintainer added']);
        static::assertArrayHasKey('Package transferred', $details);
        static::assertStringContainsString('Invited by: anna', $details['Package transferred']);
    }

    public static function filterProvider(): iterable
    {
        yield [
            [],
            ['Package deleted', 'Canonical URL changed', 'Package created', 'User created'],
        ];

        yield [
            ['type' => [AuditLogEventType::CanonicalUrlChanged->value, AuditLogEventType::PackageDeleted->value]],
            ['Package deleted', 'Canonical URL changed'],
        ];
    }

    public function testPageIsDeniedWithoutTheAuditorRole(): void
    {
        $maintainer = self::createUser('plainuser', 'plain@example.com', roles: ['ROLE_USER']);
        $this->store($maintainer);

        $this->client->loginUser($maintainer);
        $this->client->request('GET', '/admin/audit-log');
        static::assertResponseStatusCodeSame(403);
    }

    public function testAdminOnlyDeletionReasonsAreShownToAuditors(): void
    {
        $maintainer = self::createUser('maintainer', 'maintainer@example.com', roles: ['ROLE_AUDITOR']);
        $package = self::createPackage('vendor1/package1', 'https://github.com/vendor1/package1', maintainers: [$maintainer]);

        $this->store($maintainer, $package);

        $auditRecord = AuditRecord::packageDeleted($package, $maintainer, 'PUBLIC-REASON-XYZ', 'INTERNAL-REASON-ABC');
        $this->store($auditRecord);

        // Reaching the page at all implies ROLE_AUDITOR, so both the public and the internal reason show.
        $this->client->loginUser($maintainer);
        $this->client->request('GET', '/admin/audit-log');
        static::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        static::assertStringContainsString('PUBLIC-REASON-XYZ', $body);
        static::assertStringContainsString('INTERNAL-REASON-ABC', $body);
    }

    public function testViewAuditLogsWithDateTimeFilter(): void
    {
        $user = self::createUser('testuser', 'test@example.com', roles: ['ROLE_AUDITOR']);
        $package = self::createPackage('vendor1/package1', 'https://github.com/vendor1/package1', maintainers: [$user]);

        $this->store($user, $package);

        $auditRecord1 = AuditRecord::canonicalUrlChange($package, $user, 'https://github.com/vendor1/package1-new');
        $auditRecord2 = AuditRecord::packageDeleted($package, $user);

        $this->store($auditRecord1, $auditRecord2);

        $this->client->loginUser($user);

        $now = new \DateTimeImmutable();
        $from = $now->modify('-1 hour')->format('Y-m-d\TH:i:s');
        $to = $now->modify('+1 hour')->format('Y-m-d\TH:i:s');

        $crawler = $this->client->request('GET', '/admin/audit-log?'.http_build_query([
            'datetime_from' => $from,
            'datetime_to' => $to,
        ]));
        static::assertResponseIsSuccessful();

        $rows = $crawler->filter('[data-test=log-type]');
        static::assertSame(4, $rows->count(), 'Should have 4 results within the time range');

        $timeRangeAlert = $crawler->filter('.audit-log-time-range');
        static::assertCount(1, $timeRangeAlert, 'Time range should be displayed');
    }
}
