<?php

declare(strict_types=1);

namespace App\Domain\Room;

use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Temperature;
use App\Domain\Exception\InvalidValueException;
use App\Domain\Exception\PresetTemperatureNotFoundException;
use App\Domain\Preset\PresetKey;

/**
 * Immutable map (preset, heat|cool) => temperature for one room. A pair can also be explicitly off: the room
 * is switched off while that preset applies in that mode.
 */
final readonly class PresetTemperatures
{
    /**
     * @param array<string, Temperature|null> $temperatures indexed by "<preset>/<mode>", null when off
     */
    private function __construct(private array $temperatures)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function with(PresetKey $key, HvacMode $mode, Temperature $temperature): self
    {
        return $this->set($key, $mode, $temperature);
    }

    /**
     * The room is switched off while this preset applies in this mode.
     */
    public function withOff(PresetKey $key, HvacMode $mode): self
    {
        return $this->set($key, $mode, null);
    }

    public function has(PresetKey $key, HvacMode $mode): bool
    {
        return \array_key_exists(self::index($key, $mode), $this->temperatures);
    }

    public function isOff(PresetKey $key, HvacMode $mode): bool
    {
        return null === $this->for($key, $mode);
    }

    /**
     * @return Temperature|null the temperature of the preset, null when the room is off for it
     *
     * @throws PresetTemperatureNotFoundException when the pair is neither a temperature nor off
     */
    public function for(PresetKey $key, HvacMode $mode): ?Temperature
    {
        $index = self::index($key, $mode);
        if (!\array_key_exists($index, $this->temperatures)) {
            throw PresetTemperatureNotFoundException::forPreset($key, $mode);
        }

        return $this->temperatures[$index];
    }

    /**
     * The warmest temperature of the presets when heating, the coolest when cooling; null when they are all off.
     */
    public function mostDemanding(HvacMode $mode): ?Temperature
    {
        $most = null;
        foreach ($this->temperatures as $index => $temperature) {
            if (null === $temperature || !str_ends_with($index, '/'.$mode->value)) {
                continue;
            }
            if (null === $most || (HvacMode::Heat === $mode ? $temperature->isAbove($most) : $temperature->isBelow($most))) {
                $most = $temperature;
            }
        }

        return $most;
    }

    private function set(PresetKey $key, HvacMode $mode, ?Temperature $temperature): self
    {
        if (HvacMode::Off === $mode) {
            throw new InvalidValueException('Preset temperatures only exist for heat and cool modes.');
        }

        return new self([...$this->temperatures, self::index($key, $mode) => $temperature]);
    }

    private static function index(PresetKey $key, HvacMode $mode): string
    {
        return $key.'/'.$mode->value;
    }
}
