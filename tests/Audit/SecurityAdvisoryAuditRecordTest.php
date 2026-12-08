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

namespace App\Tests\Audit;

use App\Entity\SecurityAdvisory;
use App\Log\AuditLogEventType;
use App\SecurityAdvisory\GitHubSecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\Tests\Fixtures\Fixtures;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class SecurityAdvisoryAuditRecordTest extends KernelTestCase
{
    use Fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        static::getContainer()->get(Connection::class)->beginTransaction();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(Connection::class)->rollBack();

        parent::tearDown();
    }

    public function testSecurityAdvisoryChangesGetRecorded(): void
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();

        // The advisory targets a package that is available on Packagist so the audit record can be linked to it.
        $package = self::createPackage('acme/package', 'https://example.org/acme/package.git');
        $em->persist($package);
        $em->flush();

        // Created
        $advisory = new SecurityAdvisory($this->remoteAdvisory('GHSA-aaaa-bbbb-cccc'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $em->persist($advisory);
        $em->flush();

        self::assertSame(1, $this->auditCount(AuditLogEventType::SecurityAdvisoryCreated));
        $attributes = $this->latestAttributes(AuditLogEventType::SecurityAdvisoryCreated);
        self::assertSame('acme/package', $attributes['name']);
        self::assertSame('GHSA-aaaa-bbbb-cccc', $attributes['remoteId']);
        self::assertSame('automation', $attributes['actor']);
        self::assertSame($package->getId(), $this->latestPackageId(AuditLogEventType::SecurityAdvisoryCreated));

        // Edited
        $advisory->updateAdvisory($this->remoteAdvisory('GHSA-aaaa-bbbb-cccc', '^2.0'));
        $em->flush();

        self::assertSame(1, $this->auditCount(AuditLogEventType::SecurityAdvisoryEdited));
        $attributes = $this->latestAttributes(AuditLogEventType::SecurityAdvisoryEdited);
        self::assertArrayHasKey('affectedVersions', $attributes['changes']);
        self::assertSame('^1.0', $attributes['changes']['affectedVersions']['from']);
        self::assertSame('^2.0', $attributes['changes']['affectedVersions']['to']);
        self::assertArrayNotHasKey('updatedAt', $attributes['changes'], 'The bookkeeping timestamp should be excluded from the recorded changes');

        // Withdrawn: deleting the advisory records a withdrawal in the transparency log.
        $em->remove($advisory);
        $em->flush();

        self::assertSame(1, $this->auditCount(AuditLogEventType::SecurityAdvisoryWithdrawn));
    }

    public function testMergedAdvisoryRemovalRecordsMergeInsteadOfWithdrawal(): void
    {
        $em = static::getContainer()->get(ManagerRegistry::class)->getManager();

        $survivor = new SecurityAdvisory($this->remoteAdvisory('GHSA-aaaa-bbbb-cccc'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $merged = new SecurityAdvisory($this->remoteAdvisory('GHSA-dddd-eeee-ffff', cve: 'CVE-2024-54321'), GitHubSecurityAdvisoriesSource::SOURCE_NAME);
        $em->persist($survivor);
        $em->persist($merged);
        $em->flush();

        $merged->mergedInto = $survivor;
        $em->remove($merged);
        $em->flush();

        self::assertSame(0, $this->auditCount(AuditLogEventType::SecurityAdvisoryWithdrawn));
        self::assertSame(1, $this->auditCount(AuditLogEventType::SecurityAdvisoryMerged));
        $attributes = $this->latestAttributes(AuditLogEventType::SecurityAdvisoryMerged);
        self::assertSame($merged->getPackagistAdvisoryId(), $attributes['advisoryId']);
        self::assertSame($survivor->getPackagistAdvisoryId(), $attributes['mergedInto']);
    }

    private function auditCount(AuditLogEventType $type): int
    {
        $connection = static::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        return (int) $connection->fetchOne('SELECT COUNT(*) FROM audit_log WHERE type = ?', [$type->value]);
    }

    /**
     * @return array<string, mixed>
     */
    private function latestAttributes(AuditLogEventType $type): array
    {
        $connection = static::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        $attributes = $connection->fetchOne('SELECT attributes FROM audit_log WHERE type = ? ORDER BY datetime DESC, id DESC LIMIT 1', [$type->value]);

        return json_decode((string) $attributes, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function latestPackageId(AuditLogEventType $type): ?int
    {
        $connection = static::getContainer()->get(Connection::class);
        \assert($connection instanceof Connection);

        $packageId = $connection->fetchOne('SELECT packageId FROM audit_log WHERE type = ? ORDER BY datetime DESC, id DESC LIMIT 1', [$type->value]);

        return $packageId === false || $packageId === null ? null : (int) $packageId;
    }

    private function remoteAdvisory(string $remoteId, string $affectedVersions = '^1.0', string $cve = 'CVE-2024-12345'): RemoteSecurityAdvisory
    {
        return new RemoteSecurityAdvisory(
            $remoteId,
            'Advisory title',
            'acme/package',
            $affectedVersions,
            'https://example.org/'.$remoteId,
            $cve,
            new \DateTimeImmutable('2024-01-01 00:00:00'),
            null,
            [],
            GitHubSecurityAdvisoriesSource::SOURCE_NAME,
            null,
        );
    }
}
