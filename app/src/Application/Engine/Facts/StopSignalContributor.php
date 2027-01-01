<?php

declare(strict_types=1);

namespace App\Application\Engine\Facts;

use App\Application\Engine\EngineSnapshot;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Decision\RoomFacts;
use App\Domain\Room\PresenceVacancy;

/**
 * The first active stop signal of the room, by name. Like a presence signal, one whose entity is missing,
 * unavailable or unknown is ignored.
 */
final readonly class StopSignalContributor implements RoomFactContributorInterface
{
    public function contribute(RoomConfiguration $room, RoomFacts $facts, EngineSnapshot $snapshot): RoomFacts
    {
        foreach ($room->stopSignals as $signal) {
            $state = $snapshot->states->get($signal->entityId);
            if (null !== $state && !\in_array($state->state, PresenceVacancy::UNUSABLE_STATES, true) && $signal->isActive($state->state)) {
                return $facts->withStopSignal($state->name());
            }
        }

        return $facts->withStopSignal(null);
    }
}
