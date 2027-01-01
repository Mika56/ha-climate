<?php

declare(strict_types=1);

namespace App\Domain\Decision;

use App\Domain\Climate\Temperature;

/**
 * Snapshot of the runtime facts known about a room. Every fact is optional.
 */
final readonly class RoomFacts
{
    public function __construct(
        public ?\DateTimeImmutable $houseEmptySince = null,
        public ?\DateTimeImmutable $roomVacantSince = null,
        public ?\DateTimeImmutable $openingOpenSince = null,
        public ?ActiveOverride $override = null,
        public ?VacationPeriod $vacation = null,
        public ?Temperature $currentTemperature = null,
        public ?float $heatingRatePerHour = null,
        public ?\DateTimeImmutable $occupiedAt = null,
        public bool $occupied = false,
        /** Name of the entity that keeps the room off at the moment (a stop signal), if any. */
        public ?string $stopSignal = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }

    public function withHouseEmptySince(?\DateTimeImmutable $houseEmptySince): self
    {
        return new self($houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $this->override, $this->vacation, $this->currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    /**
     * @param \DateTimeImmutable|null $occupiedAt when a visit in progress in the vacant room, if it goes on, will
     *                                            have lasted long enough to make the room occupied
     * @param bool                    $occupied   whether a signal says somebody is in the room: a room that is not
     *                                            vacant may also be one nothing is known about
     */
    public function withRoomVacantSince(?\DateTimeImmutable $roomVacantSince, ?\DateTimeImmutable $occupiedAt = null, bool $occupied = false): self
    {
        return new self($this->houseEmptySince, $roomVacantSince, $this->openingOpenSince, $this->override, $this->vacation, $this->currentTemperature, $this->heatingRatePerHour, $occupiedAt, $occupied, $this->stopSignal);
    }

    public function withOpeningOpenSince(?\DateTimeImmutable $openingOpenSince): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $openingOpenSince, $this->override, $this->vacation, $this->currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    public function withOverride(?ActiveOverride $override): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $override, $this->vacation, $this->currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    public function withVacation(?VacationPeriod $vacation): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $this->override, $vacation, $this->currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    public function withCurrentTemperature(?Temperature $currentTemperature): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $this->override, $this->vacation, $currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    /**
     * @param float|null $heatingRatePerHour learned speed of the room in the active mode, in °C per hour
     */
    public function withHeatingRatePerHour(?float $heatingRatePerHour): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $this->override, $this->vacation, $this->currentTemperature, $heatingRatePerHour, $this->occupiedAt, $this->occupied, $this->stopSignal);
    }

    /**
     * @param string|null $stopSignal name of the entity that keeps the room off
     */
    public function withStopSignal(?string $stopSignal): self
    {
        return new self($this->houseEmptySince, $this->roomVacantSince, $this->openingOpenSince, $this->override, $this->vacation, $this->currentTemperature, $this->heatingRatePerHour, $this->occupiedAt, $this->occupied, $stopSignal);
    }
}
