<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216091008 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the id of withdrawn and merged security advisories';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE security_advisory_withdrawal (withdrawnAt DATETIME NOT NULL, packagistAdvisoryId VARCHAR(255) NOT NULL, packageName VARCHAR(255) NOT NULL, title VARCHAR(255) NOT NULL, cve VARCHAR(255) DEFAULT NULL, mergedInto VARCHAR(255) DEFAULT NULL, INDEX cve_idx (cve), PRIMARY KEY (packagistAdvisoryId)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_ai_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE security_advisory_withdrawal');
    }
}
