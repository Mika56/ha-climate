<?php

declare(strict_types=1);

namespace App\Application\Engine\Override;

use App\Application\Engine\Audit\AuditLogger;
use App\Application\Engine\EngineSnapshot;
use App\Application\Engine\EngineSnapshotFactory;
use App\Application\Engine\Facts\HouseEmptyContributor;
use App\Application\Engine\State\TimeAnchorResolver;
use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Temperature;
use App\Domain\Decision\OverrideType;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Room\RoomId;
use App\Domain\Schedule\MinuteOfDay;
use App\Infrastructure\Persistence\Entity\Room;
use App\Infrastructure\Persistence\Entity\RoomOverride;
use App\Infrastructure\Persistence\Enum\ActorType;
use App\Infrastructure\Persistence\Repository\RoomOverrideRepository;
use App\Infrastructure\Persistence\Repository\RoomRepository;
use Symfony\Component\Uid\Uuid;

/**
 * Creates and cancels the boost / stop / manual override of a room, and audits it. A room has at most one override:
 * a new one replaces the previous one. While HA Climate is paused nothing can be started nor cancelled.
 *
 * The end of an override is always resolved to a concrete instant here. "Until the next slot" becomes the
 * start of the next schedule slot as it is known now, so that restarting the engine, or the schedule
 * changing later, cannot move it. The caller re-evaluates the room afterwards (the evaluation also arms the
 * timer of the override's end).
 */
final readonly class OverrideManager
{
    public function __construct(
        private EngineSnapshotFactory $snapshots,
        private TimeAnchorResolver $anchors,
        private RoomRepository $rooms,
        private RoomOverrideRepository $overrides,
        private AuditLogger $audit,
    ) {
    }

    /**
     * Drives the room to $target in the active season's mode, whatever its schedule (slot that is off included), for $durationMinutes and/or until the next
     * schedule slot (whichever comes first when both are given).
     *
     * A boost asked for while nobody is home or during a vacation is there to prepare a return: it is marked so
     * that the absence does not stop it.
     *
     * @throws OverrideRejectedException
     */
    public function startBoost(RoomId $roomId, Temperature $target, ?int $durationMinutes, bool $untilNextSlot, string $actor): void
    {
        [$snapshot, $room, $entity, $mode] = $this->drivableRoom($roomId);
        $configuration = $snapshot->configuration;

        $endsAt = null;
        if (null !== $durationMinutes) {
            $endsAt = $snapshot->now->modify(\sprintf('+%d minutes', $durationMinutes));
        }
        if ($untilNextSlot) {
            $schedule = $configuration->scheduleFor($room, $mode);
            if (null === $schedule && null === $endsAt) {
                throw new OverrideRejectedException(OverrideRejectedException::NO_SCHEDULE, 'The room has no schedule to follow until its next slot.');
            }
            if (null !== $schedule) {
                $slotStart = $schedule->nextSlotAfter($snapshot->now, $this->anchors)->start;
                $endsAt = null === $endsAt || $slotStart < $endsAt ? $slotStart : $endsAt;
            }
        }
        if (null === $endsAt) {
            throw new OverrideRejectedException(OverrideRejectedException::NO_END, 'A boost needs a duration or the until-next-slot flag.');
        }

        $this->overrides->replaceForRoom(RoomOverride::boost($entity, $mode, $target->toFloat(), $snapshot->now, $endsAt, $untilNextSlot, $actor, self::isAbsence($snapshot)));
        $this->audit->log(ActorType::User, 'override', 'audit.override.boost_target', [
            'mode' => $mode->value,
            'target' => $target->toFloat(),
            'until' => $endsAt->format(\DATE_ATOM),
        ], $roomId, [
            'durationMinutes' => $durationMinutes,
            'untilNextSlot' => $untilNextSlot,
        ], $actor);
    }

    /**
     * Keeps the room off for $durationMinutes, or until the next time it is $untilMinuteOfDay (minute of the day,
     * in the time zone of Home Assistant).
     *
     * @throws OverrideRejectedException
     */
    public function startStop(RoomId $roomId, ?int $durationMinutes, ?int $untilMinuteOfDay, string $actor): void
    {
        [$snapshot, , $entity, $mode] = $this->drivableRoom($roomId);

        if (null !== $untilMinuteOfDay) {
            $at = MinuteOfDay::assert($untilMinuteOfDay);
            $endsAt = $snapshot->now->setTime(intdiv($at, 60), $at % 60);
            if ($endsAt <= $snapshot->now) {
                $endsAt = $snapshot->now->modify('+1 day')->setTime(intdiv($at, 60), $at % 60);
            }
        } elseif (null !== $durationMinutes) {
            $endsAt = $snapshot->now->modify(\sprintf('+%d minutes', $durationMinutes));
        } else {
            throw new OverrideRejectedException(OverrideRejectedException::NO_END, 'A stop needs a duration or a time.');
        }

        $this->overrides->replaceForRoom(RoomOverride::stop($entity, $mode, $snapshot->now, $endsAt, $actor));
        $this->audit->log(ActorType::User, 'override', 'audit.override.stop_started', ['until' => $endsAt->format(\DATE_ATOM)], $roomId, [], $actor);
    }

    /**
     * Pins the room on $target (or off when null) in $mode for $minutes from $startedAt. Used when somebody
     * changed a device by hand.
     *
     * @param positive-int $minutes
     *
     * @throws OverrideRejectedException
     */
    public function startManual(RoomId $roomId, HvacMode $mode, ?Temperature $target, \DateTimeImmutable $startedAt, int $minutes, ActorType $actorType, string $actor): void
    {
        $entity = $this->entity($roomId);
        if (null === $entity) {
            throw new OverrideRejectedException(OverrideRejectedException::ROOM_NOT_FOUND, 'The room does not exist.');
        }

        $startedAt = $startedAt->setTimezone($this->snapshots->create()->now->getTimezone());
        $endsAt = $startedAt->modify(\sprintf('+%d minutes', $minutes));
        $this->overrides->replaceForRoom(RoomOverride::manual($entity, $mode, $target?->toFloat(), $startedAt, $endsAt, $actor));

        $params = ['mode' => null === $target ? 'off' : $mode->value, 'until' => $endsAt->format(\DATE_ATOM)];
        if (null !== $target) {
            $params['target'] = $target->toFloat();
        }
        $this->audit->log($actorType, 'override', 'audit.override.manual_started', $params, $roomId, ['seasonMode' => $mode->value], $actor);
    }

    /**
     * Removes the boost, stop or manual override of the room.
     *
     * @throws OverrideRejectedException when the room does not exist or has no override in force
     */
    public function cancel(RoomId $roomId, string $actor): OverrideType
    {
        $entity = $this->entity($roomId);
        if (null === $entity) {
            throw new OverrideRejectedException(OverrideRejectedException::ROOM_NOT_FOUND, 'The room does not exist.');
        }

        $snapshot = $this->snapshots->create();
        if ($snapshot->configuration->paused) {
            throw new OverrideRejectedException(OverrideRejectedException::PAUSED, 'HA Climate is paused: nothing can be cancelled.');
        }

        $now = $snapshot->now;
        $removed = $this->overrides->clearRoom($entity);
        $active = null;
        foreach ($removed as $override) {
            if ($override->isActiveAt($now)) {
                $active = $override;
            }
        }
        if (null === $active) {
            throw new OverrideRejectedException(OverrideRejectedException::NO_ACTIVE_OVERRIDE, 'The room has no boost, stop or manual override in force.');
        }

        $this->audit->log(ActorType::User, 'override', 'audit.override.cancelled', ['type' => $active->getType()->value], $roomId, [], $actor);

        return $active->getType();
    }

    /**
     * The room, provided something can be asked of it now.
     *
     * @return array{EngineSnapshot, RoomConfiguration, Room, HvacMode}
     *
     * @throws OverrideRejectedException
     */
    private function drivableRoom(RoomId $roomId): array
    {
        $snapshot = $this->snapshots->create();
        $configuration = $snapshot->configuration;
        $room = $configuration->room($roomId);
        $entity = $this->entity($roomId);
        if (null === $room || null === $entity) {
            throw new OverrideRejectedException(OverrideRejectedException::ROOM_NOT_FOUND, 'The room does not exist.');
        }
        if ($configuration->paused) {
            throw new OverrideRejectedException(OverrideRejectedException::PAUSED, 'HA Climate is paused: the rooms cannot be driven.');
        }
        $mode = $configuration->season->activeHvacMode();
        if (!$room->hasDeviceFor($mode)) {
            throw new OverrideRejectedException(OverrideRejectedException::NO_ACTIVE_MODE, 'The room has nothing to drive in the current season.');
        }

        return [$snapshot, $room, $entity, $mode];
    }

    /**
     * Whether the household is away now: a vacation is running, or none of the tracked persons is home.
     */
    private static function isAbsence(EngineSnapshot $snapshot): bool
    {
        $configuration = $snapshot->configuration;

        return true === $configuration->vacation?->isActiveAt($snapshot->now)
            || null !== HouseEmptyContributor::emptySince($configuration->trackedPersons, $snapshot->states);
    }

    private function entity(RoomId $roomId): ?Room
    {
        try {
            return $this->rooms->find(Uuid::fromString((string) $roomId));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
