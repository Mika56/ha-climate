<?php

declare(strict_types=1);

namespace App\Application\Api\Input;

use App\Domain\Climate\HvacMode;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The temperatures of one preset in a room. In a mode the devices of the room can run in, the preset needs a
 * temperature or to be explicitly off (`heatOff` / `coolOff`, the room is then switched off while it applies).
 */
final readonly class PresetTemperatureRequest
{
    public function __construct(
        #[Assert\Regex(pattern: EntityIdPattern::PRESET_KEY)]
        public string $preset,
        #[Assert\Range(min: 5, max: 35)]
        public ?float $heat = null,
        #[Assert\Range(min: 5, max: 35)]
        public ?float $cool = null,
        public bool $heatOff = false,
        public bool $coolOff = false,
    ) {
    }

    public function temperature(HvacMode $mode): ?float
    {
        return HvacMode::Heat === $mode ? $this->heat : $this->cool;
    }

    public function isOff(HvacMode $mode): bool
    {
        return HvacMode::Heat === $mode ? $this->heatOff : $this->coolOff;
    }

    /**
     * Whether the request says something for this mode: a temperature or off.
     */
    public function isSet(HvacMode $mode): bool
    {
        return $this->isOff($mode) || null !== $this->temperature($mode);
    }
}
