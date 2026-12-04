<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130130225 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the latest fetched change to the advisories of a package\'s GitHub repository';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package ADD repositoryAdvisoriesChangeKey VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package DROP repositoryAdvisoriesChangeKey');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
