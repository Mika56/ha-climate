<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How long a presence must last before a vacant room reacts to it; 0 (as before, the default) reacts at once.
 */
final class Version20261222100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the minimum presence of rooms.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room ADD COLUMN minimum_presence_seconds INTEGER DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE room DROP COLUMN minimum_presence_seconds');
    }
}
