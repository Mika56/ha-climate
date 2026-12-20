<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Symfony\Component\Uid\Uuid;

/**
 * A preset can be explicitly off in a room: no temperature, the room is switched off while the preset applies.
 * Every preset without a temperature in a mode the devices of its room can run in becomes off, which is what
 * the room owner meant by leaving it empty (the engine could not evaluate such a room before).
 */
final class Version20261219200000 extends AbstractMigration
{
    private const string TABLE = 'CREATE TABLE room_preset_temperature (id BLOB NOT NULL, mode VARCHAR(8) NOT NULL, temperature DOUBLE PRECISION %s, room_id BLOB NOT NULL, preset_id BLOB NOT NULL, PRIMARY KEY (id), CONSTRAINT FK_68501E4554177093 FOREIGN KEY (room_id) REFERENCES room (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_68501E4580688E6F FOREIGN KEY (preset_id) REFERENCES preset (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)';

    public function getDescription(): string
    {
        return 'Let a preset be off in a room, and switch off the presets that had no temperature.';
    }

    public function up(Schema $schema): void
    {
        // Read before the table is rebuilt: the queued statements run after up() returns.
        $missing = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT room.id AS room_id, preset.id AS preset_id, modes.mode AS mode
            FROM room
            CROSS JOIN preset
            JOIN (SELECT 'heat' AS mode, 'heating' AS role UNION ALL SELECT 'cool', 'cooling') AS modes
            WHERE EXISTS (SELECT 1 FROM device WHERE device.room_id = room.id AND device.role IN (modes.role, 'reversible'))
              AND NOT EXISTS (
                SELECT 1 FROM room_preset_temperature AS existing
                WHERE existing.room_id = room.id AND existing.preset_id = preset.id AND existing.mode = modes.mode
              )
            SQL);

        $this->rebuild('DEFAULT NULL');

        // The ids are bound as strings, as the ORM's uuid type binds them: SQLite stores them as TEXT, and a BLOB
        // would never equal the TEXT id of its room or preset (the foreign keys would fail).
        foreach ($missing as $row) {
            $this->addSql(
                'INSERT INTO room_preset_temperature (id, mode, temperature, room_id, preset_id) VALUES (?, ?, NULL, ?, ?)',
                [Uuid::v7()->toBinary(), $row['mode'], $row['room_id'], $row['preset_id']],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // The old model has no "off": those presets are left without a temperature, as they were before.
        $this->addSql('DELETE FROM room_preset_temperature WHERE temperature IS NULL');
        $this->rebuild('NOT NULL');
    }

    /**
     * SQLite cannot change the nullability of a column: the table is copied into a new one.
     */
    private function rebuild(string $temperatureNullability): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__room_preset_temperature AS SELECT id, mode, temperature, room_id, preset_id FROM room_preset_temperature');
        $this->addSql('DROP TABLE room_preset_temperature');
        $this->addSql(\sprintf(self::TABLE, $temperatureNullability));
        $this->addSql('INSERT INTO room_preset_temperature (id, mode, temperature, room_id, preset_id) SELECT id, mode, temperature, room_id, preset_id FROM __temp__room_preset_temperature');
        $this->addSql('DROP TABLE __temp__room_preset_temperature');
        $this->addSql('CREATE UNIQUE INDEX uniq_room_preset_mode ON room_preset_temperature (room_id, preset_id, mode)');
        $this->addSql('CREATE INDEX IDX_68501E4554177093 ON room_preset_temperature (room_id)');
        $this->addSql('CREATE INDEX IDX_68501E4580688E6F ON room_preset_temperature (preset_id)');
    }
}
