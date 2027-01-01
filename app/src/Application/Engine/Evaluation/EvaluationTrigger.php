<?php

declare(strict_types=1);

namespace App\Application\Engine\Evaluation;

use App\Application\Engine\EngineSnapshot;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\HomeAssistant\EntityId;
use App\Domain\Schedule\AnchoredSlotStart;

/**
 * What made the engine evaluate a room, worded for the audit trail: the raw cause (`startup`, `schedule`,
 * `state:binary_sensor.x`...) turned into a trigger code, plus, for an entity change, the entity's name and the
 * state it took, read from the point of view of the room (a presence signal is active or not, an opening is
 * open or closed).
 *
 * Trigger codes: the cause itself for the engine's own causes; for an entity change, the part the entity plays
 * in the room: `presence`, `stop_signal`, `opening`, `temperature`, `device`, `person` (tracked person, i.e. the house
 * occupancy), `weather`, `anchor` (time anchor of a schedule slot) or `entity`.
 */
final readonly class EvaluationTrigger
{
    private const string STATE_PREFIX = 'state:';

    private const array OPEN_STATES = ['on', 'open'];

    private const array CLOSED_STATES = ['off', 'closed'];

    public function __construct(
        public string $cause,
        public string $code,
        public ?string $entity = null,
        public ?string $state = null,
        public ?float $value = null,
    ) {
    }

    /**
     * A trigger that is not an entity change (`startup`, `reload`, `schedule`...).
     */
    public static function of(string $cause): self
    {
        return new self($cause, $cause);
    }

    public static function describe(string $cause, RoomConfiguration $room, EngineSnapshot $snapshot): self
    {
        if (!str_starts_with($cause, self::STATE_PREFIX)) {
            return self::of($cause);
        }

        $entityId = substr($cause, \strlen(self::STATE_PREFIX));
        $current = $snapshot->states->get($entityId);
        $state = $current->state ?? 'unknown';
        $name = $current?->name() ?? $entityId;

        foreach ($room->presenceSignals as $signal) {
            if ((string) $signal->entityId === $entityId) {
                return new self($cause, 'presence', $name, $signal->isActive($state) ? 'on' : 'off');
            }
        }

        foreach ($room->stopSignals as $signal) {
            if ((string) $signal->entityId === $entityId) {
                return new self($cause, 'stop_signal', $name, $signal->isActive($state) ? 'on' : 'off');
            }
        }
        if (self::contains($room->openings, $entityId)) {
            return new self($cause, 'opening', $name, match (true) {
                \in_array($state, self::OPEN_STATES, true) => 'open',
                \in_array($state, self::CLOSED_STATES, true) => 'closed',
                default => $state,
            });
        }

        if (null !== $room->temperatureSensor && (string) $room->temperatureSensor === $entityId) {
            // A sensor that went unavailable is worded as any entity change: there is no temperature to show.
            return is_numeric($state) ? new self($cause, 'temperature', $name, $state, (float) $state) : new self($cause, 'entity', $name, $state);
        }

        foreach ($room->devices as $device) {
            if ((string) $device->entityId === $entityId) {
                return new self($cause, 'device', $name, $state);
            }
        }

        $configuration = $snapshot->configuration;
        if (self::contains($configuration->trackedPersons, $entityId)) {
            return new self($cause, 'person', $name, $state);
        }

        if (null !== $configuration->weatherEntity && (string) $configuration->weatherEntity === $entityId) {
            return new self($cause, 'weather', $name, $state);
        }

        foreach ([$room->heatingSchedule, $room->coolingSchedule] as $scheduleId) {
            foreach ($configuration->schedule($scheduleId)->slots ?? [] as $slot) {
                if ($slot->start instanceof AnchoredSlotStart && (string) $slot->start->anchor === $entityId) {
                    return new self($cause, 'anchor', $name, $state);
                }
            }
        }

        return new self($cause, 'entity', $name, $state);
    }

    /**
     * The audit parameters that word the trigger (`audit.explanation.trigger`).
     *
     * @return array<string, scalar>
     */
    public function params(): array
    {
        $params = ['trigger' => $this->code];
        if (null !== $this->entity) {
            $params['trigger_entity'] = $this->entity;
        }
        if (null !== $this->state) {
            $params['trigger_state'] = $this->state;
        }
        if (null !== $this->value) {
            $params['trigger_value'] = $this->value;
        }

        return $params;
    }

    /**
     * @param list<EntityId> $entities
     */
    private static function contains(array $entities, string $entityId): bool
    {
        foreach ($entities as $entity) {
            if ((string) $entity === $entityId) {
                return true;
            }
        }

        return false;
    }
}
