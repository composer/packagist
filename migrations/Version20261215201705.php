<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215201705 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add maintainer_invitation table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE maintainer_invitation (id INT AUTO_INCREMENT NOT NULL, createdAt DATETIME NOT NULL, expiresAt DATETIME NOT NULL, maintainerIdsToRemove JSON NOT NULL, invitedByPackagistAdmin TINYINT NOT NULL, package_id INT NOT NULL, user_id INT NOT NULL, invited_by_id INT DEFAULT NULL, INDEX maintainer_invitation_user_idx (user_id, expiresAt), UNIQUE INDEX maintainer_invitation_package_user_uniq (package_id, user_id), INDEX IDX_5A551E0DF44CABFF (package_id), INDEX IDX_5A551E0DA76ED395 (user_id), INDEX IDX_5A551E0DA7B4A7E3 (invited_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_ai_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE maintainer_invitation ADD CONSTRAINT FK_5A551E0DF44CABFF FOREIGN KEY (package_id) REFERENCES package (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE maintainer_invitation ADD CONSTRAINT FK_5A551E0DA76ED395 FOREIGN KEY (user_id) REFERENCES fos_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE maintainer_invitation ADD CONSTRAINT FK_5A551E0DA7B4A7E3 FOREIGN KEY (invited_by_id) REFERENCES fos_user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE maintainer_invitation');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
