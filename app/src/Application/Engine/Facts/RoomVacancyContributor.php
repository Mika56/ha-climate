<?php

declare(strict_types=1);

namespace App\Application\Engine\Facts;

use App\Application\Engine\EngineSnapshot;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Decision\RoomFacts;
use App\Domain\Room\PresenceReading;
use App\Domain\Room\PresenceVacancy;

/**
 * Since when nobody is in the room, from its presence signals (see {@see PresenceVacancy}). Each signal counts
 * from the instant it became inactive, as remembered by the {@see PresenceActivityTracker}, not from the last
 * change of its entity, and the {@see RoomOccupancyTracker} leaves out the visits shorter than the minimum
 * presence of the room. A room without signal keeps the facts untouched; a room whose signals are all missing,
 * unavailable or unknown is not known to be vacant.
 */
final readonly class RoomVacancyContributor implements RoomFactContributorInterface
{
    public function __construct(private PresenceActivityTracker $tracker, private RoomOccupancyTracker $occupancy)
    {
    }

    public function contribute(RoomConfiguration $room, RoomFacts $facts, EngineSnapshot $snapshot): RoomFacts
    {
        if ([] === $room->presenceSignals) {
            return $facts;
        }

        $readings = [];
        foreach ($room->presenceSignals as $signal) {
            $state = $snapshot->states->get($signal->entityId);
            if (null === $state || \in_array($state->state, PresenceVacancy::UNUSABLE_STATES, true)) {
                continue;
            }
            $since = $this->tracker->observe($room->id, $signal, $state->state, $state->lastChanged);
            $readings[(string) $signal->entityId] = new PresenceReading($state->state, $since ?? $state->lastChanged);
        }

        if ([] === $readings) {
            return $facts->withRoomVacantSince(null);
        }

        [$vacantSince, $occupiedAt] = $this->occupancy->observe($room, PresenceVacancy::since($room->presenceSignals, $readings), $snapshot->now);

        return $facts->withRoomVacantSince($vacantSince, $occupiedAt, null === $vacantSince);
    }
}
