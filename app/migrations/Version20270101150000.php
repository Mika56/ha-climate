<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The language of a notification destination. The existing ones follow the global setting, as before.
 */
final class Version20270101150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the language of a notification destination.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification_target ADD COLUMN locale VARCHAR(12) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notification_target DROP COLUMN locale');
    }
}
