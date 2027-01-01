<?php

declare(strict_types=1);

namespace App\Domain\Decision;

use App\Domain\Climate\Temperature;
use App\Domain\Climate\TemperatureDelta;
use App\Domain\Exception\InvalidValueException;

/**
 * A running boost (scheduled target plus a delta) or manual override (absolute target, or "off" when the
 * target is null), or a stop (the room is off until the end). It ends at a given instant, at the next schedule slot, or both (whichever comes first).
 *
 * Overrides are created with a concrete `endsAt` (an "until next slot" override is resolved to the start of
 * that slot when it is created, so that a restart cannot move it); `untilNextSlot` only remembers how it was
 * asked for. The rules read `endsAt` alone.
 *
 * A boost asked for while nobody was home, or during a vacation, `overridesAbsence`: it is there to warm the house
 * up before somebody comes back, so the empty house and the vacation do not apply while it runs.
 */
final readonly class ActiveOverride
{
    public function __construct(
        public OverrideType $type,
        public ?TemperatureDelta $delta,
        public ?Temperature $target,
        public ?\DateTimeImmutable $endsAt,
        public bool $untilNextSlot,
        public bool $overridesAbsence = false,
    ) {
        if (OverrideType::Boost === $type && (null === $delta || null !== $target)) {
            throw new InvalidValueException('A boost requires a delta and no absolute target.');
        }

        if (OverrideType::Manual === $type && null !== $delta) {
            throw new InvalidValueException('A manual override has no delta.');
        }

        if (OverrideType::Stop === $type && (null !== $delta || null !== $target)) {
            throw new InvalidValueException('A stop has neither a delta nor a target.');
        }

        if ($overridesAbsence && OverrideType::Boost !== $type) {
            throw new InvalidValueException('Only a boost can override an absence.');
        }
    }

    public static function boost(TemperatureDelta $delta, ?\DateTimeImmutable $endsAt = null, bool $untilNextSlot = false, bool $overridesAbsence = false): self
    {
        return new self(OverrideType::Boost, $delta, null, $endsAt, $untilNextSlot, $overridesAbsence);
    }

    public static function manual(Temperature $target, ?\DateTimeImmutable $endsAt = null, bool $untilNextSlot = false): self
    {
        return new self(OverrideType::Manual, null, $target, $endsAt, $untilNextSlot);
    }

    /**
     * A manual override that switches the room off.
     */
    public static function manualOff(?\DateTimeImmutable $endsAt = null, bool $untilNextSlot = false): self
    {
        return new self(OverrideType::Manual, null, null, $endsAt, $untilNextSlot);
    }

    /**
     * The room is off until $endsAt, whatever the other rules say.
     */
    public static function stop(\DateTimeImmutable $endsAt): self
    {
        return new self(OverrideType::Stop, null, null, $endsAt, false);
    }

    public function isManualOff(): bool
    {
        return OverrideType::Manual === $this->type && null === $this->target;
    }

    /**
     * Whether the override is over at $now (it ends exactly at `endsAt`).
     */
    public function hasEndedAt(\DateTimeImmutable $now): bool
    {
        return null !== $this->endsAt && $this->endsAt <= $now;
    }

    public function isBoostAt(\DateTimeImmutable $now): bool
    {
        return OverrideType::Boost === $this->type && !$this->hasEndedAt($now);
    }

    /**
     * Whether a boost that beats an empty house and a vacation is running at $now.
     */
    public function overridesAbsenceAt(\DateTimeImmutable $now): bool
    {
        return $this->overridesAbsence && $this->isBoostAt($now);
    }
}
