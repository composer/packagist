<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track the account owning the repository behind a package remote id';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package ADD remoteOwnerId VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE package DROP remoteOwnerId');
    }
}
