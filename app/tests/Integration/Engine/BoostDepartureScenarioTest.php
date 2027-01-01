<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Application\Engine\Evaluation\LiveStatusPublisher;
use App\Application\Engine\Lifecycle\ConfigurationReloader;
use App\Application\Engine\Override\BoostDepartureAnswer;
use App\Application\Engine\Override\BoostDepartureAnswerListener;
use App\Application\Engine\Override\BoostDepartureHandler;
use App\Application\Engine\Override\OverrideCommands;
use App\Application\Port\HomeAssistant\CommandFailedException;
use App\Domain\Climate\Season;
use App\Domain\Climate\TemperatureDelta;
use App\Domain\Room\BoostOnDeparture;
use App\Domain\Room\RoomId;
use App\Infrastructure\Persistence\Repository\RoomOverrideRepository;
use App\Tests\Double\RecordedServiceCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesNamespace;

/**
 * Everybody leaves the living room during a boost of 2 degrees for 2 hours. The room is vacant after 10 minutes:
 * comfort 21 gives way to eco 18.
 */
#[CoversClass(BoostDepartureHandler::class)]
#[CoversClass(BoostDepartureAnswer::class)]
#[CoversClass(BoostDepartureAnswerListener::class)]
#[UsesNamespace('App\Application')]
#[UsesNamespace('App\Domain')]
#[UsesNamespace('App\Infrastructure')]
final class BoostDepartureScenarioTest extends NotificationTestCase
{
    private const string PRESENCE = 'binary_sensor.living_room_presence';

    private RoomId $roomId;

    public function testTheBoostGoesOnByDefault(): void
    {
        $this->startOccupied(BoostOnDeparture::Keep);
        $this->boost();
        $this->leaveFor(600);

        self::assertSame(['reason.boost', 20.0], $this->decision());
        self::assertSame([], $this->questions());
    }

    public function testTheBoostEndsWithTheDepartureAndDoesNotComeBack(): void
    {
        $this->startOccupied(BoostOnDeparture::End);
        $this->boost();
        $this->leaveFor(599);
        self::assertSame(['reason.boost', 23.0], $this->decision());

        $this->timers()->advance(1);
        self::assertSame(['reason.room_vacant', 18.0], $this->decision());
        self::assertSame([], $this->service(RoomOverrideRepository::class)->findAll());
        self::assertSame('2026-10-26T08:00:00+01:00', self::auditString($this->auditEntries('audit.override.boost_ended_vacant')[0], 'since'));

        $this->homeAssistant()->pushStateChange(self::PRESENCE, 'on');
        self::assertSame(['reason.schedule', 21.0], $this->decision());
    }

    public function testABoostStartedInAnEmptyRoomIsNotADeparture(): void
    {
        $this->startOccupied(BoostOnDeparture::End);
        $this->leaveFor(300);
        $this->boost();
        $this->timers()->advance(600);

        self::assertSame(['reason.boost', 20.0], $this->decision());
    }

    public function testTheNotificationAsksOncePerDeparture(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(599);
        self::assertSame([], $this->questions());
        $this->timers()->advance(1);

        $sent = $this->questions();
        self::assertCount(1, $sent);
        self::assertStringContainsString('08:00', self::stringData($sent[0], 'message'));
        self::assertStringContainsString('10:00', self::stringData($sent[0], 'message'));
        self::assertSame(['Maintenir le boost', 'Revenir au planning'], array_column($this->buttons(), 'title'));

        $this->homeAssistant()->pushStateChange(self::SENSOR, '19.7');
        self::assertCount(1, $this->questions(), 'Another evaluation does not ask again.');

        $this->homeAssistant()->pushStateChange(self::PRESENCE, 'on');
        $this->timers()->advance(60);
        $this->leaveFor(600);
        self::assertCount(2, $this->questions(), 'A new departure asks again.');
    }

    public function testEachDestinationIsNotifiedInItsLanguage(): void
    {
        $this->addTarget('notify.english_phone', locale: 'en');
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(600);

        self::assertCount(1, $this->questions(), 'Without a choice the destination follows Home Assistant, in French here.');
        self::assertSame(['Maintenir le boost', 'Revenir au planning'], array_column($this->buttons(), 'title'));

        $english = array_values(array_filter($this->notifications('english_phone'), static fn (RecordedServiceCall $call): bool => 'Boost running in an empty room' === $call->serviceData['title']));
        self::assertCount(1, $english);
        self::assertStringContainsString('has been empty since 08:00', self::stringData($english[0], 'message'));
        $data = $english[0]->serviceData['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['actions']);
        self::assertSame(['Keep the boost', 'Back to the schedule'], array_column($data['actions'], 'title'));
    }

    public function testARestartDoesNotAskAgain(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(600);
        self::assertCount(1, $this->questions());
        $left = $this->homeAssistant()->state(self::PRESENCE)->lastChanged ?? self::fail('No presence.');

        $this->restartEngine(700, function () use ($left): void {
            $this->homeAssistant()->followingClock(static fn (): \DateTimeImmutable => $left);
            $this->seedHouse('off');
        });

        self::assertSame(['reason.boost', 20.0], $this->decision());
        self::assertSame([], $this->questions());
    }

    public function testTheBoostIsKeptFromTheNotification(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(600);

        $this->press(0);

        self::assertSame(['reason.boost', 20.0], $this->decision());
        self::assertSame('user-42', $this->auditEntries('audit.override.boost_kept')[0]->getActorId());
    }

    public function testTheScheduleResumesFromTheNotificationAndALateAnswerIsIgnored(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(600);

        $this->press(1);

        self::assertSame(['reason.room_vacant', 18.0], $this->decision());
        self::assertSame('user-42', $this->auditEntries('audit.override.cancelled')[0]->getActorId());

        $this->boost();
        $this->press(1);
        self::assertSame(['reason.boost', 20.0], $this->decision(), 'The answer was about the previous boost.');
    }

    public function testNothingIsAskedNorEndedWhilePaused(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();
        $this->leaveFor(600);
        $this->setPaused(true);
        $this->service(ConfigurationReloader::class)->reload();

        $this->press(1);

        self::assertSame('reason.boost', $this->decision()[0]);
        self::assertSame([], $this->auditEntries('audit.override.cancelled'));
    }

    public function testTheActionsOfOtherNotificationsAreIgnored(): void
    {
        $this->startOccupied(BoostOnDeparture::Ask);
        $this->boost();

        foreach ([[], ['action' => 3], ['action' => 'OPEN_GARAGE'], ['action' => 'HA_CLIMATE_BOOST_END_123']] as $data) {
            $this->homeAssistant()->fireEvent(BoostDepartureAnswerListener::EVENT_TYPE, $data);
        }

        self::assertSame(['reason.boost', 23.0], $this->decision());
    }

    public function testTheEngineStartsWhenHomeAssistantRefusesTheEvents(): void
    {
        $this->homeAssistant()->refuseEventSubscriptions(new CommandFailedException('unauthorized', 'Unauthorized'));
        $this->startOccupied(BoostOnDeparture::Ask);

        self::assertSame(['reason.schedule', 21.0], $this->decision());
    }

    private function startOccupied(BoostOnDeparture $setting): void
    {
        $this->setSeason(Season::Winter);
        $room = $this->createRoom();
        $room->configureDelays(600, 120, 1800);
        $room->changeBoostOnDeparture($setting);
        $this->em()->flush();
        $this->roomId = new RoomId($room->getId()->toRfc4122());
        $this->seedHouse('on');
        $this->startEngine();
    }

    private function seedHouse(string $presence): void
    {
        $this->seedDevice(mode: 'heat', target: 21.0);
        $this->seedSensor();
        $this->homeAssistant()->seedState(self::PRESENCE, $presence);
    }

    private function boost(): void
    {
        $this->service(OverrideCommands::class)->boost($this->roomId, new TemperatureDelta(2.0), 120, false, 'alice');
    }

    private function leaveFor(int $seconds): void
    {
        $this->homeAssistant()->pushStateChange(self::PRESENCE, 'off');
        $this->timers()->advance($seconds);
    }

    /**
     * Presses a button of the first notification sent, the way the mobile app reports it.
     */
    private function press(int $button): void
    {
        $this->homeAssistant()->fireEvent(BoostDepartureAnswerListener::EVENT_TYPE, ['action' => $this->buttons()[$button]['action']], 'user-42');
    }

    /**
     * The notifications about the boost (the fake thermostat follows no command, which raises others).
     *
     * @return list<RecordedServiceCall>
     *
     * @phpstan-impure
     */
    private function questions(): array
    {
        return array_values(array_filter($this->notifications(), static fn (RecordedServiceCall $call): bool => 'Boost en cours dans une pièce vide' === $call->serviceData['title']));
    }

    /**
     * @return list<array{action: string, title: string}>
     */
    private function buttons(): array
    {
        $data = $this->questions()[0]->serviceData['data'] ?? null;
        self::assertIsArray($data);
        self::assertIsArray($data['actions']);
        $buttons = [];
        foreach ($data['actions'] as $button) {
            self::assertIsArray($button);
            self::assertIsString($button['action']);
            self::assertIsString($button['title']);
            $buttons[] = ['action' => $button['action'], 'title' => $button['title']];
        }

        return $buttons;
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
