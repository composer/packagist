<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130130225 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track when the advisories of a package were last fetched from its GitHub repository';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package ADD advisoriesCheckedAt DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package DROP advisoriesCheckedAt');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
