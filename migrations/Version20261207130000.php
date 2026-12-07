<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add security_advisory_source.aliases and backfill it with the GHSA id of GitHub sources';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE security_advisory_source ADD aliases JSON DEFAULT NULL');
        // CVEs need no backfill as linking also reads security_advisory.cve
        $this->addSql('UPDATE security_advisory_source SET aliases = JSON_ARRAY(remoteId) WHERE source = \'GitHub\' AND aliases IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE security_advisory_source DROP aliases');
    }
}
