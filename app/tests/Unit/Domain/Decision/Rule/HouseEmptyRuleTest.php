<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Decision\Rule;

use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Season;
use App\Domain\Decision\Decision;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomFacts;
use App\Domain\Decision\RoomRuleInterface;
use App\Domain\Decision\Rule\HouseEmptyRule;
use App\Domain\Decision\Rule\ScheduleRule;
use App\Domain\Decision\TargetResolver;
use App\Tests\Unit\Domain\Support\Contexts;
use App\Tests\Unit\Domain\Support\Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(HouseEmptyRule::class)]
#[UsesClass(ScheduleRule::class)]
#[UsesClass(TargetResolver::class)]
#[UsesNamespace('App\Domain')]
final class HouseEmptyRuleTest extends TestCase
{
    public function testSwitchesOffExactlyWhenTheDelayElapses(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));

        $decision = $this->resolve('2026-10-26 07:30:00', $facts);

        self::assertTrue($decision->isOff());
        self::assertSame('reason.house_empty', $decision->reason->code);
        self::assertSame(['since' => Fixtures::at('2026-10-26 07:00:00')->format(\DATE_ATOM)], $decision->reason->params);
    }

    public function testKeepsTheScheduleOneSecondBeforeAndAsksToComeBackAtTheDeadline(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));

        $decision = $this->resolve('2026-10-26 07:29:59', $facts);

        self::assertSame('reason.schedule', $decision->reason->code);
        self::assertSame(21.0, $decision->target?->toFloat());
        self::assertEquals(Fixtures::at('2026-10-26 07:30:00'), $decision->reevaluateAt);
    }

    public function testDoesNothingWhenSomeoneIsHome(): void
    {
        $decision = $this->resolve('2026-10-26 07:30:00', RoomFacts::none());

        self::assertSame('reason.schedule', $decision->reason->code);
        self::assertNull($decision->reevaluateAt);
    }

    public function testAZeroDelaySwitchesOffImmediately(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));

        $decision = (new TargetResolver([new HouseEmptyRule(), new ScheduleRule()]))
            ->resolve(Contexts::make('2026-10-26 07:00:00', facts: $facts, houseEmptyDelaySeconds: 0));

        self::assertSame('reason.house_empty', $decision->reason->code);
    }

    public function testWithTheAbsentPresetHeatsAtItsTemperatureOnceTheDelayElapses(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));

        $decision = $this->resolve('2026-10-26 07:30:00', $facts, offWhenHouseEmpty: false);

        self::assertSame(HvacMode::Heat, $decision->mode);
        self::assertSame(15.0, $decision->target?->toFloat());
        self::assertSame('reason.house_empty', $decision->reason->code);
        self::assertSame(['since' => Fixtures::at('2026-10-26 07:00:00')->format(\DATE_ATOM)], $decision->reason->params);
    }

    public function testWithTheAbsentPresetCoolsAtItsTemperatureInSummer(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));

        $decision = (new TargetResolver([new HouseEmptyRule(), new ScheduleRule()]))
            ->resolve(Contexts::make('2026-10-26 07:30:00', season: Season::Summer, facts: $facts, offWhenHouseEmpty: false));

        self::assertSame(HvacMode::Cool, $decision->mode);
        self::assertSame(30.0, $decision->target?->toFloat());
        self::assertSame('reason.house_empty', $decision->reason->code);
    }

    public function testWithTheAbsentPresetKeepsARoomThatIsAlreadyOff(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));
        $off = self::fixed(Decision::off(new Reason('reason.opening')));

        $decision = (new TargetResolver([new HouseEmptyRule(), $off]))
            ->resolve(Contexts::make('2026-10-26 07:30:00', facts: $facts, offWhenHouseEmpty: false));

        self::assertTrue($decision->isOff());
        self::assertSame('reason.opening', $decision->reason->code);
    }

    public function testWithTheAbsentPresetNeverRaisesAMoreEconomicalTarget(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));
        $cold = self::fixed(Decision::heat(Fixtures::temperature(12.0), new Reason('reason.override')));

        $decision = (new TargetResolver([new HouseEmptyRule(), $cold]))
            ->resolve(Contexts::make('2026-10-26 07:30:00', facts: $facts, offWhenHouseEmpty: false));

        self::assertSame(12.0, $decision->target?->toFloat());
        self::assertSame('reason.override', $decision->reason->code);
    }

    public function testWithTheAbsentPresetOffTheRoomIsSwitchedOff(): void
    {
        $facts = RoomFacts::none()->withHouseEmptySince(Fixtures::at('2026-10-26 07:00:00'));
        $room = Contexts::room(temperatures: Contexts::temperatures()->withOff(Fixtures::preset('away'), HvacMode::Heat));

        $decision = (new TargetResolver([new HouseEmptyRule(), new ScheduleRule()]))
            ->resolve(Contexts::make('2026-10-26 07:30:00', facts: $facts, room: $room, offWhenHouseEmpty: false));

        self::assertTrue($decision->isOff());
        self::assertSame('reason.house_empty', $decision->reason->code);
    }

    public function testPriority(): void
    {
        self::assertSame(700, HouseEmptyRule::priority());
    }

    private function resolve(string $now, RoomFacts $facts, bool $offWhenHouseEmpty = true): Decision
    {
        return (new TargetResolver([new HouseEmptyRule(), new ScheduleRule()]))
            ->resolve(Contexts::make($now, facts: $facts, offWhenHouseEmpty: $offWhenHouseEmpty));
    }

    private static function fixed(Decision $decision): RoomRuleInterface
    {
        return new readonly class($decision) implements RoomRuleInterface {
            public function __construct(private Decision $decision)
            {
            }

            public static function priority(): int
            {
                return 0;
            }

            public function apply(RoomEvaluationContext $context, callable $next): Decision
            {
                return $this->decision;
            }
        };
    }
}
