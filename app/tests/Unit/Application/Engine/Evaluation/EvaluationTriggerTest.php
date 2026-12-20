<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Engine\Evaluation;

use App\Application\Engine\Configuration\EngineConfiguration;
use App\Application\Engine\EngineSnapshot;
use App\Application\Engine\Evaluation\EvaluationTrigger;
use App\Application\Engine\State\StateStore;
use App\Application\Port\HomeAssistant\EntityState;
use App\Application\Port\HomeAssistant\StateContext;
use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Season;
use App\Domain\Decision\GlobalPolicy;
use App\Domain\HomeAssistant\EntityId;
use App\Domain\Schedule\AnchoredSlotStart;
use App\Domain\Schedule\ScheduleId;
use App\Domain\Schedule\ScheduleSlot;
use App\Domain\Schedule\Weekday;
use App\Domain\Schedule\WeeklySchedule;
use App\Tests\Unit\Domain\Support\Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(EvaluationTrigger::class)]
#[UsesClass(EngineSnapshot::class)]
#[UsesClass(EngineConfiguration::class)]
#[UsesClass(StateStore::class)]
#[UsesClass(EntityState::class)]
#[UsesClass(StateContext::class)]
#[UsesNamespace('App\Domain')]
final class EvaluationTriggerTest extends TestCase
{
    public function testAnEngineCauseIsItsOwnTrigger(): void
    {
        $trigger = EvaluationTrigger::describe('schedule', Fixtures::room(), self::snapshot([]));

        self::assertSame('schedule', $trigger->cause);
        self::assertSame(['trigger' => 'schedule'], $trigger->params());
    }

    /**
     * @param array<string, scalar> $expected
     */
    #[DataProvider('entityChanges')]
    public function testAnEntityChangeIsDescribedByThePartTheEntityPlaysInTheRoom(string $entityId, string $state, array $expected): void
    {
        $trigger = EvaluationTrigger::describe('state:'.$entityId, Fixtures::room(), self::snapshot([$entityId => $state]));

        self::assertSame('state:'.$entityId, $trigger->cause);
        self::assertSame($expected, $trigger->params());
    }

    /**
     * @return iterable<string, array{string, string, array<string, scalar>}>
     */
    public static function entityChanges(): iterable
    {
        yield 'presence detected' => ['binary_sensor.living_presence', 'on', ['trigger' => 'presence', 'trigger_entity' => 'Friendly binary_sensor.living_presence', 'trigger_state' => 'on']];
        yield 'presence gone' => ['binary_sensor.living_presence', 'off', ['trigger' => 'presence', 'trigger_entity' => 'Friendly binary_sensor.living_presence', 'trigger_state' => 'off']];
        yield 'window opened' => ['binary_sensor.living_window', 'on', ['trigger' => 'opening', 'trigger_entity' => 'Friendly binary_sensor.living_window', 'trigger_state' => 'open']];
        yield 'window closed' => ['binary_sensor.living_window', 'off', ['trigger' => 'opening', 'trigger_entity' => 'Friendly binary_sensor.living_window', 'trigger_state' => 'closed']];
        yield 'window unavailable' => ['binary_sensor.living_window', 'unavailable', ['trigger' => 'opening', 'trigger_entity' => 'Friendly binary_sensor.living_window', 'trigger_state' => 'unavailable']];
        yield 'temperature' => ['sensor.living_temperature', '19.5', ['trigger' => 'temperature', 'trigger_entity' => 'Friendly sensor.living_temperature', 'trigger_state' => '19.5', 'trigger_value' => 19.5]];
        yield 'temperature unavailable' => ['sensor.living_temperature', 'unavailable', ['trigger' => 'entity', 'trigger_entity' => 'Friendly sensor.living_temperature', 'trigger_state' => 'unavailable']];
        yield 'device' => ['climate.living', 'heat', ['trigger' => 'device', 'trigger_entity' => 'Friendly climate.living', 'trigger_state' => 'heat']];
        yield 'person' => ['person.alice', 'not_home', ['trigger' => 'person', 'trigger_entity' => 'Friendly person.alice', 'trigger_state' => 'not_home']];
        yield 'weather' => ['weather.home', 'sunny', ['trigger' => 'weather', 'trigger_entity' => 'Friendly weather.home', 'trigger_state' => 'sunny']];
        yield 'schedule anchor' => ['input_datetime.wake_up', '06:45:00', ['trigger' => 'anchor', 'trigger_entity' => 'Friendly input_datetime.wake_up', 'trigger_state' => '06:45:00']];
        yield 'other entity' => ['sensor.other', '3', ['trigger' => 'entity', 'trigger_entity' => 'Friendly sensor.other', 'trigger_state' => '3']];
    }

    public function testAnEntityWithoutNameOrStateIsShownByItsId(): void
    {
        $trigger = EvaluationTrigger::describe('state:sensor.gone', Fixtures::room(), self::snapshot([]));

        self::assertSame(['trigger' => 'entity', 'trigger_entity' => 'sensor.gone', 'trigger_state' => 'unknown'], $trigger->params());
    }

    /**
     * @param array<string, string> $states state by entity id; each entity gets a friendly name
     */
    private static function snapshot(array $states): EngineSnapshot
    {
        $store = new StateStore();
        $store->load(array_map(
            static fn (string $entityId, string $state): EntityState => new EntityState($entityId, $state, ['friendly_name' => 'Friendly '.$entityId], Fixtures::at('2026-10-26 08:00:00'), Fixtures::at('2026-10-26 08:00:00'), new StateContext('c')),
            array_keys($states),
            array_values($states),
        ));
        $schedule = new WeeklySchedule(new ScheduleId('heat-week'), 'Week', HvacMode::Heat, [
            new ScheduleSlot(Weekday::Monday, new AnchoredSlotStart(new EntityId('input_datetime.wake_up'), 0, 390), Fixtures::preset('comfort')),
        ]);

        return new EngineSnapshot(
            Fixtures::at('2026-10-26 08:00:00'),
            new EngineConfiguration([], ['heat-week' => $schedule], new GlobalPolicy(1800, Fixtures::preset('eco'), Fixtures::preset('away')), Season::Winter, [new EntityId('person.alice')], null, new EntityId('weather.home'), 90, 120),
            $store,
        );
    }
}
