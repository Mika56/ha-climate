<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A boost is a target temperature instead of a difference with the schedule.';
    }

    public function up(Schema $schema): void
    {
        // The target a running boost was worth depended on the schedule: the room goes back to it.
        $this->addSql("DELETE FROM room_override WHERE type = 'boost'");
        $this->addSql('ALTER TABLE room_override DROP COLUMN delta');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM room_override WHERE type = 'boost'");
        $this->addSql('ALTER TABLE room_override ADD COLUMN delta DOUBLE PRECISION DEFAULT NULL');
    }
}
