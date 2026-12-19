<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Entity;

use App\Domain\Climate\HvacMode;
use App\Infrastructure\Persistence\Support\Guard;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * The temperature of one (preset, mode) pair of a room; no temperature means the room is off for that pair.
 */
#[ORM\Entity]
#[ORM\Table(name: 'room_preset_temperature')]
#[ORM\UniqueConstraint(name: 'uniq_room_preset_mode', columns: ['room_id', 'preset_id', 'mode'])]
final class RoomPresetTemperature
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Room::class, inversedBy: 'presetTemperatures')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Room $room;

    #[ORM\ManyToOne(targetEntity: Preset::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Preset $preset;

    #[ORM\Column(type: 'string', length: 8, enumType: HvacMode::class)]
    private HvacMode $mode;

    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $temperature;

    /**
     * Built through {@see Room::setPresetTemperature()}.
     *
     * @internal
     */
    public function __construct(Room $room, Preset $preset, HvacMode $mode, ?float $temperature)
    {
        $this->id = Uuid::v7();
        $this->room = $room;
        $this->preset = $preset;
        $this->mode = Guard::activeMode($mode, 'mode');
        $this->temperature = $temperature;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRoom(): Room
    {
        return $this->room;
    }

    public function getPreset(): Preset
    {
        return $this->preset;
    }

    public function getMode(): HvacMode
    {
        return $this->mode;
    }

    /**
     * @return float|null null when the room is off for this preset and mode
     */
    public function getTemperature(): ?float
    {
        return $this->temperature;
    }

    public function isOff(): bool
    {
        return null === $this->temperature;
    }

    /**
     * @param float|null $temperature null to switch the room off for this preset and mode
     */
    public function changeTemperature(?float $temperature): void
    {
        $this->temperature = $temperature;
    }
}
