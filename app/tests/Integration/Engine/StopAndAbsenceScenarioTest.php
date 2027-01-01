<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Application\Engine\Evaluation\LiveStatusPublisher;
use App\Application\Engine\Facts\StopSignalContributor;
use App\Application\Engine\Override\AbsenceBoostHandler;
use App\Application\Engine\Override\OverrideCommands;
use App\Application\Engine\Override\OverrideManager;
use App\Application\Engine\Override\OverrideRejectedException;
use App\Domain\Climate\Season;
use App\Domain\Climate\TemperatureDelta;
use App\Domain\Decision\Rule\StopRule;
use App\Domain\HomeAssistant\EntityId;
use App\Domain\Room\PresenceSignal;
use App\Domain\Room\PresenceSignalKind;
use App\Domain\Room\RoomId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

/**
 * What the user asks for against what the sensors say: a boost that prepares a return to an empty house, and a room
 * kept off because a fire is burning. It is 08:00 in Paris, the schedule is on comfort 21 until 22:30.
 */
#[CoversClass(StopRule::class)]
#[CoversClass(StopSignalContributor::class)]
#[CoversClass(AbsenceBoostHandler::class)]
#[CoversClass(OverrideManager::class)]
#[UsesNamespace('App\Application')]
#[UsesNamespace('App\Domain')]
#[UsesNamespace('App\Infrastructure')]
final class StopAndAbsenceScenarioTest extends EngineTestCase
{
    private const string FIREPLACE = 'binary_sensor.fireplace';

    private RoomId $roomId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->homeAssistant()->followingClock(fn (): \DateTimeImmutable => $this->clock()->now());
    }

    public function testABoostWarmsAnEmptyHouseUpBeforeTheReturn(): void
    {
        $this->start(person: 'not_home');
        $this->timers()->advance(1800);
        self::assertSame(['reason.house_empty', null], $this->decision());

        $this->boost();
        self::assertSame(['reason.boost', 23.0], $this->decision());

        // On the way home, through a zone: the house is "empty since" later than the boost, which goes on.
        $this->homeAssistant()->pushStateChange('person.alice', 'Work');
        $this->timers()->advance(1800);
        self::assertSame(['reason.boost', 23.0], $this->decision());

        $this->timers()->advance(5400);
        self::assertSame(['reason.house_empty', null], $this->decision(), 'The boost is over and nobody came.');
    }

    public function testOnceSomebodyCameHomeTheEmptyHouseBeatsTheBoostAgain(): void
    {
        $this->start(person: 'not_home');
        $this->timers()->advance(1800);
        $this->boost();

        $this->homeAssistant()->pushStateChange('person.alice', 'home');
        self::assertSame(['reason.boost', 23.0], $this->decision());

        $this->homeAssistant()->pushStateChange('person.alice', 'not_home');
        $this->timers()->advance(1799);
        self::assertSame(['reason.boost', 23.0], $this->decision());
        $this->timers()->advance(1);
        self::assertSame(['reason.house_empty', null], $this->decision());
    }

    public function testABoostStartedAtHomeDoesNotHeatTheHouseOnceEverybodyLeft(): void
    {
        $this->start(person: 'home');
        $this->boost();
        $this->homeAssistant()->pushStateChange('person.alice', 'not_home');
        $this->timers()->advance(1800);

        self::assertSame(['reason.house_empty', null], $this->decision());
    }

    public function testABoostPreparesAnEarlyReturnFromVacationEvenWithAHouseSitter(): void
    {
        $this->start(person: 'home', configure: function (): void {
            $this->settings()->configureVacation(true, null, new \DateTimeImmutable('2026-11-02 17:00:00 UTC'), true);
        });
        self::assertSame(['reason.vacation', null], $this->decision());

        $this->boost();
        self::assertSame(['reason.boost', 23.0], $this->decision());

        $this->timers()->advance(7200);
        self::assertSame(['reason.vacation', null], $this->decision());
    }

    public function testARoomIsKeptOffForADurationThenTheScheduleResumes(): void
    {
        $this->start();
        $this->boost();

        $status = $this->service(OverrideCommands::class)->stop($this->roomId, 120, null, 'alice');

        self::assertSame('reason.stopped', $status->decision->reason->code);
        self::assertSame('2026-10-26T10:00:00+01:00', $status->override?->endsAt?->format(\DATE_ATOM));
        self::assertSame('alice', $this->auditEntries('audit.override.stop_started')[0]->getActorId());
        self::assertSame(['hvac_mode' => 'off'], array_last($this->homeAssistant()->serviceCalls())?->serviceData);

        $this->timers()->advance(7199);
        self::assertSame(['reason.stopped', null], $this->decision());
        $this->timers()->advance(1);
        self::assertSame(['reason.schedule', 21.0], $this->decision(), 'The boost it replaced does not come back.');
    }

    public function testARoomIsKeptOffUntilATimeOfTheDayInTheTimeZoneOfTheHouse(): void
    {
        $this->start();
        $commands = $this->service(OverrideCommands::class);

        self::assertSame('2026-10-26T22:00:00+01:00', $commands->stop($this->roomId, null, 22 * 60, 'alice')->override?->endsAt?->format(\DATE_ATOM));
        self::assertSame('2026-10-27T06:15:00+01:00', $commands->stop($this->roomId, null, 6 * 60 + 15, 'alice')->override?->endsAt?->format(\DATE_ATOM));
        self::assertSame('2026-10-27T08:00:00+01:00', $commands->stop($this->roomId, null, 8 * 60, 'alice')->override?->endsAt?->format(\DATE_ATOM), 'Now is over: tomorrow.');

        $commands->cancel($this->roomId, 'alice');
        self::assertSame(['reason.schedule', 21.0], $this->decision());
        self::assertSame('stop', $this->auditEntries('audit.override.cancelled')[0]->getParams()['type']);
    }

    public function testAStopNeedsAnEnd(): void
    {
        $this->start();

        $this->expectException(OverrideRejectedException::class);
        $this->service(OverrideManager::class)->startStop($this->roomId, null, null, 'alice');
    }

    public function testAStopSignalKeepsTheRoomOffWhileItIsActive(): void
    {
        $this->start();
        $this->homeAssistant()->pushStateChange(self::FIREPLACE, 'on', ['friendly_name' => 'Cheminée']);

        $decision = $this->service(LiveStatusPublisher::class)->snapshot()[0]->decision;
        self::assertSame('reason.stop_signal', $decision->reason->code);
        self::assertSame(['entity' => 'Cheminée'], $decision->reason->params);
        $entry = $this->auditEntries('audit.decision.changed')[0];
        self::assertSame('stop_signal', $entry->getParams()['trigger']);
        self::assertSame('on', $entry->getParams()['trigger_state']);

        $this->boost();
        self::assertSame(['reason.stop_signal', null], $this->decision());

        $this->homeAssistant()->pushStateChange(self::FIREPLACE, 'unavailable');
        self::assertSame(['reason.boost', 23.0], $this->decision(), 'An unavailable signal is ignored.');
        $this->homeAssistant()->pushStateChange(self::FIREPLACE, 'off');
        self::assertSame(['reason.boost', 23.0], $this->decision());
    }

    private function start(string $person = 'home', ?\Closure $configure = null): void
    {
        $this->setSeason(Season::Winter);
        $this->settings()->configurePresence(1800, ['person.alice']);
        $room = $this->createRoom();
        $room->configureStopSignals([new PresenceSignal(new EntityId(self::FIREPLACE), PresenceSignalKind::Active)]);
        if (null !== $configure) {
            $configure();
        }
        $this->em()->flush();
        $this->roomId = new RoomId($room->getId()->toRfc4122());
        $this->seedDevice(mode: 'heat', target: 21.0);
        $this->seedSensor();
        $this->homeAssistant()->seedState('person.alice', $person);
        $this->homeAssistant()->seedState(self::FIREPLACE, 'off');
        $this->startEngine();
    }

    private function boost(): void
    {
        $this->service(OverrideCommands::class)->boost($this->roomId, new TemperatureDelta(2.0), 120, false, 'alice');
    }

    /**
     * @return array{string, float|null}
     *
     * @phpstan-impure
     */
    private function decision(): array
    {
        $decision = $this->service(LiveStatusPublisher::class)->snapshot()[0]->decision;

        return [$decision->reason->code, $decision->target?->toFloat()];
    }
}
