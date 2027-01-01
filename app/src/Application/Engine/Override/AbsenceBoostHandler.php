<?php

declare(strict_types=1);

namespace App\Application\Engine\Override;

use App\Application\Engine\EngineSnapshot;
use App\Application\Engine\Facts\HouseEmptyContributor;
use App\Domain\Decision\ActiveOverride;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Decision\RoomFacts;
use App\Infrastructure\Persistence\Repository\RoomOverrideRepository;
use App\Infrastructure\Persistence\Repository\RoomRepository;
use Symfony\Component\Uid\Uuid;

/**
 * A boost asked for during an absence beats the empty house until somebody is home. From then on it is a boost
 * like any other, so that it does not keep heating the house if everybody leaves again. During a vacation somebody
 * may be home all along (a house sitter): the boost keeps its privilege.
 */
final readonly class AbsenceBoostHandler
{
    public function __construct(
        private RoomRepository $rooms,
        private RoomOverrideRepository $overrides,
    ) {
    }

    /**
     * Called by the evaluation of the room, before the decision; returns the facts to decide on.
     */
    public function settle(RoomConfiguration $room, RoomFacts $facts, EngineSnapshot $snapshot): RoomFacts
    {
        $boost = $facts->override;
        $configuration = $snapshot->configuration;
        if (null === $boost?->target || !$boost->overridesAbsence
            || true === $configuration->vacation?->isActiveAt($snapshot->now)
            || !HouseEmptyContributor::someoneHome($configuration->trackedPersons, $snapshot->states)) {
            return $facts;
        }

        $entity = $this->rooms->find(Uuid::fromString((string) $room->id));
        $stored = null === $entity ? null : $this->overrides->findActiveForRoom($entity, $snapshot->now);
        if (null !== $stored) {
            $stored->absenceEnded();
            $this->overrides->save($stored);
        }

        return $facts->withOverride(ActiveOverride::boost($boost->target, $boost->endsAt, $boost->untilNextSlot));
    }
}
