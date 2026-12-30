<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212164547 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the GitHub monorepo publishing advisories for a split package';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package ADD advisoryMonorepoName VARCHAR(255) DEFAULT NULL, ADD advisoryMonorepoId BIGINT DEFAULT NULL, ADD monorepoAdvisoriesChangeKey VARCHAR(100) DEFAULT NULL');
        $this->addSql('CREATE INDEX advisory_monorepo_idx ON package (advisoryMonorepoId)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX advisory_monorepo_idx ON package');
        $this->addSql('ALTER TABLE package DROP advisoryMonorepoName, DROP advisoryMonorepoId, DROP monorepoAdvisoriesChangeKey');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
