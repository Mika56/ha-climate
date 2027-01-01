<?php

declare(strict_types=1);

namespace App\Application\Engine\Override;

use App\Application\Engine\Audit\AuditLogger;
use App\Application\Engine\EngineSnapshot;
use App\Application\Engine\Notification\NotificationService;
use App\Application\Engine\Notification\NotificationTexts;
use App\Domain\Decision\Decision;
use App\Domain\Decision\OverrideType;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Decision\RoomFacts;
use App\Domain\Room\BoostOnDeparture;
use App\Infrastructure\Persistence\Entity\RoomOverride;
use App\Infrastructure\Persistence\Enum\ActorType;
use App\Infrastructure\Persistence\Enum\NotificationType;
use App\Infrastructure\Persistence\Repository\RoomOverrideRepository;
use App\Infrastructure\Persistence\Repository\RoomRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Applies the room's {@see BoostOnDeparture} setting when everybody leaves the room during a boost.
 *
 * The departure counts once the vacancy delay has elapsed, like the vacancy rule. A boost started while the room
 * was already empty (to warm it up before coming) is not concerned: nobody left during it.
 *
 * Both methods are called by the evaluation of the room, which the vacancy rule makes happen at the right instant.
 */
final readonly class BoostDepartureHandler
{
    public function __construct(
        private RoomRepository $rooms,
        private RoomOverrideRepository $overrides,
        private NotificationService $notifications,
        private NotificationTexts $texts,
        private AuditLogger $audit,
    ) {
    }

    /**
     * Before the decision: ends the boost if the room is set so, and returns the facts without it.
     */
    public function endIfDeparted(RoomConfiguration $room, RoomFacts $facts, EngineSnapshot $snapshot): RoomFacts
    {
        $since = $facts->roomVacantSince;
        if (BoostOnDeparture::End !== $room->boostOnDeparture || null === $since) {
            return $facts;
        }

        $boost = $this->boostLeftBehind($room, $facts, $snapshot);
        if (null === $boost) {
            return $facts;
        }

        $this->overrides->clearRoom($boost->getRoom());
        $this->audit->log(ActorType::Automation, 'override', 'audit.override.boost_ended_vacant', ['since' => $since->setTimezone($snapshot->now->getTimezone())->format(\DATE_ATOM)], $room->id);

        return $facts->withOverride(null);
    }

    /**
     * After the decision: asks what to do with the boost if the room is set so, once per departure. A boost that
     * has no effect at the moment (open window, empty house...) is not asked about.
     */
    public function askIfDeparted(RoomConfiguration $room, RoomFacts $facts, Decision $decision, EngineSnapshot $snapshot): void
    {
        $since = $facts->roomVacantSince;
        if (BoostOnDeparture::Ask !== $room->boostOnDeparture || null === $since || 'reason.boost' !== $decision->reason->code) {
            return;
        }

        $boost = $this->boostLeftBehind($room, $facts, $snapshot);
        $endsAt = $boost?->getEndsAt();
        // Compared to the second, the precision of the database.
        if (null === $boost || null === $endsAt || ($boost->getDepartureAskedAt()?->getTimestamp() ?? 0) >= $since->getTimestamp()) {
            return;
        }

        // Remembered first, and whatever becomes of the notification: a failing destination is not retried forever.
        $boost->departureAsked($snapshot->now);
        $this->overrides->save($boost);

        $timeZone = $snapshot->now->getTimezone();
        $this->notifications->notify(
            NotificationType::BoostDeparture,
            ['room' => $room->name, 'since' => $since->setTimezone($timeZone)->format('H:i'), 'until' => $endsAt->setTimezone($timeZone)->format('H:i')],
            $room->id,
            fn (string $locale): array => [
                'tag' => 'ha_climate_boost_'.$room->id,
                'actions' => array_map(fn (BoostDepartureAnswer $answer): array => [
                    'action' => $answer->actionFor($boost->getId()),
                    'title' => $this->texts->action(NotificationType::BoostDeparture, $answer->value, $locale),
                ], BoostDepartureAnswer::cases()),
            ],
        );
    }

    private function boostLeftBehind(RoomConfiguration $room, RoomFacts $facts, EngineSnapshot $snapshot): ?RoomOverride
    {
        $since = $facts->roomVacantSince;
        if ($snapshot->configuration->paused
            || null === $since
            || OverrideType::Boost !== $facts->override?->type
            || $since->modify(\sprintf('+%d seconds', $room->vacancyDelay)) > $snapshot->now) {
            return null;
        }

        $entity = $this->rooms->find(Uuid::fromString((string) $room->id));
        $boost = null === $entity ? null : $this->overrides->findActiveForRoom($entity, $snapshot->now);

        return null === $boost || $boost->getStartedAt() > $since ? null : $boost;
    }
}
