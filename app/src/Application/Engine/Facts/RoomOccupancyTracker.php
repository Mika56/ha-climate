<?php

declare(strict_types=1);

namespace App\Application\Engine\Facts;

use App\Application\Engine\Configuration\EngineConfiguration;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Room\RoomId;

/**
 * Ignores the short visits to a vacant room, for the rooms that have a minimum presence.
 *
 * Once a room has been vacant longer than its vacancy delay, a presence only counts after it has lasted, without
 * interruption, for the minimum presence. Until then the room is still vacant since the same instant, and a visit
 * that ends earlier leaves no trace. Before the vacancy delay has elapsed any presence counts at once, so that
 * the brief detections of somebody sitting still keep the room occupied.
 *
 * The state is in memory only: after a restart, a room somebody is in is occupied at once.
 */
final class RoomOccupancyTracker
{
    /** @var array<string, \DateTimeImmutable> since when each room is vacant, short visits left out */
    private array $vacantSince = [];

    /** @var array<string, \DateTimeImmutable> when the visit in progress in each vacant room started */
    private array $visitSince = [];

    /**
     * @param \DateTimeImmutable|null $vacantSince since when no signal of the room is active, null while one is
     *
     * @return array{\DateTimeImmutable|null, \DateTimeImmutable|null} since when the room counts as vacant (null
     *                                                                 when occupied), and when the visit in
     *                                                                 progress, if any, will make it occupied
     */
    public function observe(RoomConfiguration $room, ?\DateTimeImmutable $vacantSince, \DateTimeImmutable $now): array
    {
        $key = (string) $room->id;
        if (0 === $room->minimumPresence) {
            $this->forget($room->id);

            return [$vacantSince, null];
        }

        $known = $this->vacantSince[$key] ?? null;
        if (null !== $vacantSince) {
            $visit = $this->visitSince[$key] ?? null;
            unset($this->visitSince[$key]);
            // A visit long enough counts even if it ended before the engine could look at the room again.
            $wasOccupied = null !== $visit && $vacantSince >= self::after($visit, $room->minimumPresence);

            return [$this->vacantSince[$key] = null === $known || $wasOccupied ? $vacantSince : $known, null];
        }

        if (null === $known) {
            return [null, null];
        }

        $visit = $this->visitSince[$key] ??= $now;
        $occupiedAt = self::after($visit, $room->minimumPresence);
        if ($visit < self::after($known, $room->vacancyDelay) || $occupiedAt <= $now) {
            $this->forget($room->id);

            return [null, null];
        }

        return [$known, $occupiedAt];
    }

    /**
     * Forgets the rooms that are no longer configured.
     */
    public function retain(EngineConfiguration $configuration): void
    {
        $keys = array_fill_keys(array_map(strval(...), $configuration->roomIds()), true);
        $this->vacantSince = array_intersect_key($this->vacantSince, $keys);
        $this->visitSince = array_intersect_key($this->visitSince, $keys);
    }

    private function forget(RoomId $room): void
    {
        unset($this->vacantSince[(string) $room], $this->visitSince[(string) $room]);
    }

    private static function after(\DateTimeImmutable $instant, int $seconds): \DateTimeImmutable
    {
        return $instant->modify(\sprintf('+%d seconds', $seconds));
    }
}
