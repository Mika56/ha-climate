<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Decision\Rule;

use App\Domain\Climate\TemperatureDelta;
use App\Domain\Decision\ActiveOverride;
use App\Domain\Decision\Decision;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomFacts;
use App\Domain\Decision\Rule\OverrideRule;
use App\Domain\Decision\Rule\StopRule;
use App\Domain\Decision\TargetResolver;
use App\Tests\Unit\Domain\Support\Contexts;
use App\Tests\Unit\Domain\Support\Fixtures;
use App\Tests\Unit\Domain\Support\SpyRule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

#[CoversClass(StopRule::class)]
#[UsesNamespace('App\Domain')]
final class StopRuleTest extends TestCase
{
    public function testAStopKeepsTheRoomOffUntilItsEnd(): void
    {
        $facts = RoomFacts::none()->withOverride(ActiveOverride::stop(Fixtures::at('2026-10-26 12:00')));

        $decision = $this->resolve('2026-10-26 11:59:59', $facts);

        self::assertTrue($decision->isOff());
        self::assertSame('reason.stopped', $decision->reason->code);
        self::assertSame(['until' => '2026-10-26T12:00:00+01:00'], $decision->reason->params);
        self::assertEquals(Fixtures::at('2026-10-26 12:00'), $decision->reevaluateAt);
        self::assertSame('reason.next', $this->resolve('2026-10-26 12:00:00', $facts)->reason->code);
    }

    public function testAnActiveSignalBeatsABoost(): void
    {
        $facts = RoomFacts::none()
            ->withStopSignal('Fireplace')
            ->withOverride(ActiveOverride::boost(new TemperatureDelta(2.0), Fixtures::at('2026-10-26 12:00')));

        $decision = $this->resolve('2026-10-26 11:00', $facts);

        self::assertTrue($decision->isOff());
        self::assertSame('reason.stop_signal', $decision->reason->code);
        self::assertSame(['entity' => 'Fireplace'], $decision->reason->params);
    }

    public function testWithoutStopTheChainCarriesOn(): void
    {
        self::assertSame('reason.next', $this->resolve('2026-10-26 11:00', RoomFacts::none())->reason->code);
    }

    public function testComesBeforeTheVacation(): void
    {
        self::assertSame(850, StopRule::priority());
    }

    private function resolve(string $now, RoomFacts $facts): Decision
    {
        $next = new SpyRule(Decision::off(new Reason('reason.next')));

        return (new TargetResolver([new StopRule(), new OverrideRule(), $next]))->resolve(Contexts::make($now, facts: $facts));
    }
}
