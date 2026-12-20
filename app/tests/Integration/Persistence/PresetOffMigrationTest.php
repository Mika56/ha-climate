<?php

declare(strict_types=1);

namespace App\Tests\Integration\Persistence;

use App\Infrastructure\Persistence\Entity\RoomPresetTemperature;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The migration that lets a preset be off in a room, run against a scratch SQLite database on top of the previous
 * schema (the migrations are not autoloaded: they are loaded here by path).
 */
#[CoversClass(RoomPresetTemperature::class)]
final class PresetOffMigrationTest extends TestCase
{
    private const array BEFORE = [
        'Version20261024111536',
        'Version20261025090000',
        'Version20261027200000',
        'Version20261219100000',
    ];
    private const string OFF = 'Version20261219200000';

    private Connection $connection;

    protected function setUp(): void
    {
        foreach ([...self::BEFORE, self::OFF] as $version) {
            require_once \dirname(__DIR__, 3).'/migrations/'.$version.'.php';
        }

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        foreach (self::BEFORE as $version) {
            $this->migrate($version, 'up');
        }

        $this->insert('preset', ['id' => '01', 'preset_key' => 'comfort', 'label' => 'Comfort', 'color' => '#ff9800', 'position' => 0]);
        $this->insert('preset', ['id' => '02', 'preset_key' => 'night', 'label' => 'Night', 'color' => '#4a55a2', 'position' => 1]);
        $this->insertRoom('0a', 'Heated');
        $this->insertRoom('0b', 'Reversible');
        $this->insertRoom('0c', 'Without device');
        $this->insert('device', ['id' => 'd1', 'entity_id' => 'climate.heated', 'role' => 'heating', 'min_on_seconds' => 0, 'min_off_seconds' => 0, 'hysteresis' => 0.5, 'room_id' => '0a']);
        $this->insert('device', ['id' => 'd2', 'entity_id' => 'climate.reversible', 'role' => 'reversible', 'min_on_seconds' => 0, 'min_off_seconds' => 0, 'hysteresis' => 0.5, 'room_id' => '0b']);
        $this->insertTemperature('e1', '0a', '01', 'heat', 21.0);
        $this->insertTemperature('e2', '0b', '01', 'heat', 21.0);
        $this->insertTemperature('e3', '0b', '01', 'cool', 24.0);
        $this->insertTemperature('e4', '0b', '02', 'cool', 26.0);
    }

    public function testEveryPresetWithoutTemperatureInAModeOfTheDevicesBecomesOff(): void
    {
        $this->migrate(self::OFF, 'up');

        self::assertSame([
            'Heated comfort heat' => 21.0,
            'Heated night heat' => null,
            'Reversible comfort cool' => 24.0,
            'Reversible comfort heat' => 21.0,
            'Reversible night cool' => 26.0,
            'Reversible night heat' => null,
        ], $this->temperatures());
        self::assertSame(0, $this->notNull());
        self::assertSame(
            [['type' => 'text']],
            $this->connection->fetchAllAssociative('SELECT DISTINCT typeof(id) AS type FROM room_preset_temperature UNION SELECT DISTINCT typeof(room_id) FROM room_preset_temperature UNION SELECT DISTINCT typeof(preset_id) FROM room_preset_temperature'),
        );

        // The table keeps its constraints: one entry per (room, preset, mode), removed with the room.
        $this->connection->executeStatement('DELETE FROM room WHERE name = ?', ['Reversible']);
        self::assertCount(2, $this->temperatures());
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertTemperature('e9', '0a', '01', 'heat', 19.0);
    }

    public function testDownForgetsThePresetsThatAreOff(): void
    {
        $this->migrate(self::OFF, 'up');

        $this->migrate(self::OFF, 'down');

        self::assertSame([
            'Heated comfort heat' => 21.0,
            'Reversible comfort cool' => 24.0,
            'Reversible comfort heat' => 21.0,
            'Reversible night cool' => 26.0,
        ], $this->temperatures());
        self::assertSame(1, $this->notNull());
    }

    /**
     * @return array<string, float|null> "<room> <preset> <mode>" => temperature
     */
    private function temperatures(): array
    {
        $temperatures = [];
        foreach ($this->connection->fetchAllAssociative('SELECT room.name AS room, preset.preset_key AS preset, t.mode AS mode, t.temperature AS temperature FROM room_preset_temperature t JOIN room ON room.id = t.room_id JOIN preset ON preset.id = t.preset_id') as $row) {
            self::assertIsString($row['room']);
            self::assertIsString($row['preset']);
            self::assertIsString($row['mode']);
            $temperature = $row['temperature'];
            if (null !== $temperature) {
                self::assertIsNumeric($temperature);
                $temperature = (float) $temperature;
            }
            $temperatures[$row['room'].' '.$row['preset'].' '.$row['mode']] = $temperature;
        }
        ksort($temperatures);

        return $temperatures;
    }

    private function notNull(): int
    {
        foreach ($this->connection->fetchAllAssociative('PRAGMA table_info(room_preset_temperature)') as $column) {
            if ('temperature' === $column['name']) {
                self::assertIsNumeric($column['notnull']);

                return (int) $column['notnull'];
            }
        }

        self::fail('No temperature column.');
    }

    private function insertRoom(string $id, string $name): void
    {
        $this->insert('room', ['id' => $id, 'name' => $name, 'openings' => '[]', 'vacancy_delay_seconds' => 600, 'window_cut_delay_seconds' => 120, 'window_notify_delay_seconds' => 1800, 'preheat_enabled' => 0, 'preheat_max_minutes' => 120, 'position' => 0]);
    }

    private function insertTemperature(string $id, string $room, string $preset, string $mode, float $temperature): void
    {
        $this->insert('room_preset_temperature', ['id' => $id, 'room_id' => $room, 'preset_id' => $preset, 'mode' => $mode, 'temperature' => $temperature]);
    }

    /**
     * @param array<string, string|int|float> $values the ids (`id` and `*_id`) are hexadecimal, stored as the ORM's
     *                                                uuid type stores them: raw bytes bound as a string (TEXT in SQLite)
     */
    private function insert(string $table, array $values): void
    {
        $parameters = [];
        foreach ($values as $column => $value) {
            if ('id' === $column || ('entity_id' !== $column && str_ends_with($column, '_id'))) {
                $value = hex2bin(str_pad((string) $value, 32, '0', \STR_PAD_LEFT));
                self::assertIsString($value);
            }
            $parameters[] = $value;
        }
        $this->connection->executeStatement(
            \sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($values)), implode(', ', array_fill(0, \count($values), '?'))),
            $parameters,
        );
    }

    /**
     * @param 'up'|'down' $direction
     */
    private function migrate(string $version, string $direction): void
    {
        $class = 'DoctrineMigrations\\'.$version;
        self::assertTrue(class_exists($class));
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            /** @var list<mixed> $parameters */
            $parameters = $query->getParameters();
            /** @var list<ParameterType> $types */
            $types = $query->getTypes();
            $this->connection->executeStatement($query->getStatement(), $parameters, $types);
        }
    }
}
