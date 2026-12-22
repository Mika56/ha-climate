<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What happens to a boost when everybody leaves the room: it goes on (as before, the default), ends, or a
 * notification asks. The boost remembers when it was asked about, so a restart does not ask again.
 */
final class Version20261222110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add what a room does with a boost when everybody leaves.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE room ADD COLUMN boost_on_departure VARCHAR(8) DEFAULT 'keep' NOT NULL");
        $this->addSql('ALTER TABLE room_override ADD COLUMN departure_asked_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room_override DROP COLUMN departure_asked_at');
        $this->addSql('ALTER TABLE room DROP COLUMN boost_on_departure');
    }
}
