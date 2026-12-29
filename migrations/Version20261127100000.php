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

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Users can change their email address on the profile page without confirming the new address.
 * So a confirmed registration does not mean that the current address is confirmed.
 * emailVerifiedAt records when the current address was confirmed. It is cleared each time the
 * address changes. The allowed email domains policy of an organization accepts only a confirmed
 * address.
 *
 * No backfill: for existing accounts we do not know if the current address is the confirmed one.
 * So these accounts start unconfirmed. Users can confirm their address from the profile page.
 */
final class Version20261127100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add fos_user.emailVerifiedAt, the time when the current email address was confirmed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fos_user ADD emailVerifiedAt DATETIME DEFAULT NULL, ALGORITHM=INSTANT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fos_user DROP emailVerifiedAt');
    }
}
