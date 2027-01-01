<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The signals that keep a room off, and the boosts asked for during an absence, which the empty house does not stop.
 */
final class Version20270101180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the stop signals of rooms and the boosts that override an absence.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE room ADD COLUMN stop_signals CLOB DEFAULT '[]' NOT NULL");
        $this->addSql('ALTER TABLE room_override ADD COLUMN overrides_absence BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room_override DROP COLUMN overrides_absence');
        $this->addSql('ALTER TABLE room DROP COLUMN stop_signals');
    }
}
