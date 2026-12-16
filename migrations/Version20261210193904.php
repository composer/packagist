<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210193904 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add a blocked reason to security advisories, set while they must not be published';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE security_advisory ADD blockedReason VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE security_advisory DROP blockedReason');
    }
}
