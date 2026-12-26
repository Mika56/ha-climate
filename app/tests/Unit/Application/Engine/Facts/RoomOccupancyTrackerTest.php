<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Engine\Facts;

use App\Application\Engine\Configuration\EngineConfiguration;
use App\Application\Engine\Facts\RoomOccupancyTracker;
use App\Domain\Climate\Season;
use App\Domain\Decision\GlobalPolicy;
use App\Domain\Decision\RoomConfiguration;
use App\Domain\Room\RoomId;
use App\Tests\Unit\Domain\Support\Fixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesNamespace;
use PHPUnit\Framework\TestCase;

/**
 * The room is set back after 10 minutes of vacancy, and has a minimum presence of 3 minutes unless stated otherwise.
 */
#[CoversClass(RoomOccupancyTracker::class)]
#[UsesClass(EngineConfiguration::class)]
#[UsesNamespace('App\Domain')]
final class RoomOccupancyTrackerTest extends TestCase
{
    public function testWithoutMinimumPresenceEveryObservationIsTakenAsIs(): void
    {
        $tracker = new RoomOccupancyTracker();
        $room = self::room(0);

        self::assertObserved(['06:00', null], $tracker, $room, '06:00', '07:00');
        self::assertObserved([null, null], $tracker, $room, null, '07:00');
        self::assertObserved(['07:01', null], $tracker, $room, '07:01', '07:01');
    }

    public function testAShortVisitToAVacantRoomLeavesNoTrace(): void
    {
        $tracker = new RoomOccupancyTracker();
        $room = self::room();

        self::assertObserved(['06:00', null], $tracker, $room, '06:00', '06:10');
        self::assertObserved(['06:00', '07:03'], $tracker, $room, null, '07:00');
        self::assertObserved(['06:00', '07:03'], $tracker, $room, null, '07:02');
        self::assertObserved(['06:00', null], $tracker, $room, '07:02', '07:02');
        self::assertObserved(['06:00', '07:13'], $tracker, $room, null, '07:10');
    }

    public function testAPresenceThatLastsMakesTheRoomOccupied(): void
    {
        $tracker = new RoomOccupancyTracker();
        $room = self::room();
        $tracker->observe($room, self::at('06:00'), self::at('06:10'));
        $tracker->observe($room, null, self::at('07:00'));

        self::assertObserved([null, null], $tracker, $room, null, '07:03');
        self::assertObserved(['08:00', null], $tracker, $room, '08:00', '08:00');
    }

    public function testAPresenceCountsAtOnceWhileTheVacancyDelayIsRunning(): void
    {
        $tracker = new RoomOccupancyTracker();
        $room = self::room();
        $tracker->observe($room, self::at('06:00'), self::at('06:00'));

        self::assertObserved([null, null], $tracker, $room, null, '06:09');
        self::assertObserved(['06:10', null], $tracker, $room, '06:10', '06:10');
    }

    public function testALongVisitCountsEvenWhenItIsOnlySeenOver(): void
    {
        $tracker = new RoomOccupancyTracker();
        $room = self::room();
        $tracker->observe($room, self::at('06:00'), self::at('06:10'));
        $tracker->observe($room, null, self::at('07:00'));

        self::assertObserved(['07:03', null], $tracker, $room, '07:03', '07:05');
    }

    public function testAnOccupiedRoomNeverSeenVacantIsOccupiedAtOnce(): void
    {
        self::assertObserved([null, null], new RoomOccupancyTracker(), self::room(), null, '07:00');
    }

    public function testRetainForgetsTheRoomsThatAreNoLongerConfigured(): void
    {
        $tracker = new RoomOccupancyTracker();
        $kept = self::room();
        $removed = self::room(id: 'removed');
        $tracker->observe($kept, self::at('06:00'), self::at('06:10'));
        $tracker->observe($removed, self::at('06:00'), self::at('06:10'));

        $tracker->retain(new EngineConfiguration([$kept], [], new GlobalPolicy(1800, Fixtures::preset('eco'), Fixtures::preset('away')), Season::Winter, [], null, null, 90, 120));

        self::assertObserved(['06:00', '07:03'], $tracker, $kept, null, '07:00');
        self::assertObserved([null, null], $tracker, $removed, null, '07:00');
    }

    /**
     * @param array{string|null, string|null} $expected
     */
    private static function assertObserved(array $expected, RoomOccupancyTracker $tracker, RoomConfiguration $room, ?string $vacantSince, string $now): void
    {
        self::assertEquals(
            array_map(static fn (?string $time): ?\DateTimeImmutable => null === $time ? null : self::at($time), $expected),
            $tracker->observe($room, null === $vacantSince ? null : self::at($vacantSince), self::at($now)),
        );
    }

    private static function room(int $minimumPresence = 180, string $id = 'living'): RoomConfiguration
    {
        return new RoomConfiguration(new RoomId($id), 'Living', [Fixtures::device()], Fixtures::temperatures(), null, null, null, [], [], 600, 120, 1800, minimumPresence: $minimumPresence);
    }

    private static function at(string $time): \DateTimeImmutable
    {
        return Fixtures::at('2026-10-26 '.$time.':00');
    }
}
