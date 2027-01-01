<?php

declare(strict_types=1);

namespace App\Tests\Integration\Engine;

use App\Application\Api\Audit\AuditMessageRenderer;
use App\Application\Api\HaTimeZone;
use App\Application\Engine\Audit\AuditLogger;
use App\Application\Engine\Evaluation\EvaluationTrigger;
use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Season;
use App\Domain\Decision\Decision;
use App\Domain\Decision\Reason;
use App\Domain\Room\RoomId;
use App\Infrastructure\Persistence\Entity\AuditEntry;
use App\Infrastructure\Persistence\Enum\ActorType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesNamespace;
use Symfony\Contracts\Translation\TranslatorInterface;

#[CoversClass(AuditLogger::class)]
#[CoversClass(AuditMessageRenderer::class)]
#[UsesNamespace('App\Application')]
#[UsesNamespace('App\Domain')]
#[UsesNamespace('App\Infrastructure')]
final class AuditLoggerTest extends EngineTestCase
{
    public function testLogsAnEntryWithItsRoomActorAndPayload(): void
    {
        $room = $this->createRoom();

        $this->audit()->log(ActorType::User, 'settings', 'audit.configuration.reloaded', ['rooms' => 1, 'entities' => 4], new RoomId($room->getId()->toRfc4122()), ['why' => 'test'], 'user-1');
        $this->audit()->log(ActorType::System, 'engine', 'audit.connection.lost');

        [$withRoom, $withoutRoom] = $this->auditEntries();
        self::assertSame('Living room', $withRoom->getRoomName());
        self::assertSame($room->getId()->toRfc4122(), $withRoom->getRoom()?->getId()->toRfc4122());
        self::assertSame(ActorType::User, $withRoom->getActorType());
        self::assertSame('user-1', $withRoom->getActorId());
        self::assertSame(['why' => 'test'], $withRoom->getPayload());
        self::assertSame('2026-10-26 07:00:00', $withRoom->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertNull($withoutRoom->getRoom());
        self::assertSame([], $withoutRoom->getParams());
    }

    public function testADecisionIsOnlyRecordedWhenItChanges(): void
    {
        $room = new RoomId($this->createRoom()->getId()->toRfc4122());
        $comfort = Decision::heat(new \App\Domain\Climate\Temperature(21.0), new Reason('reason.schedule', ['preset' => 'comfort', 'until' => '22:30']));

        $this->audit()->logDecisionChange($room, $comfort, EvaluationTrigger::of('startup'));
        $this->audit()->logDecisionChange($room, $comfort, EvaluationTrigger::of('state:sensor.x'));
        self::assertSame([], $this->auditEntries('audit.decision.changed'), 'The first decision of a room is not news.');

        $night = Decision::heat(new \App\Domain\Climate\Temperature(17.0), new Reason('reason.schedule', ['preset' => 'night', 'until' => '06:30']));
        $this->audit()->logDecisionChange($room, $night, EvaluationTrigger::of('schedule'));
        $this->audit()->logDecisionChange($room, $night, EvaluationTrigger::of('schedule'));
        $off = Decision::off(new Reason('reason.no_rule'));
        $this->audit()->logDecisionChange($room, $off, EvaluationTrigger::of('reload'));

        $entries = $this->auditEntries('audit.decision.changed');
        self::assertCount(2, $entries);
        $byMode = [];
        foreach ($entries as $entry) {
            $byMode[self::auditString($entry, 'mode')] = $entry;
        }
        self::assertSame(['mode' => 'heat', 'target' => 17.0, 'reason' => 'schedule', 'reason_preset' => 'Night', 'reason_until' => '06:30', 'trigger' => 'schedule'], $byMode['heat']->getParams());
        self::assertSame('schedule', $byMode['heat']->getPayload()['cause']);
        self::assertSame(['mode' => 'heat', 'target' => 21.0, 'reason' => ['code' => 'reason.schedule', 'params' => ['preset' => 'comfort', 'until' => '22:30']]], $byMode['heat']->getPayload()['previous']);
        self::assertSame(['mode' => HvacMode::Off->value, 'reason' => 'no_rule', 'trigger' => 'reload'], $byMode['off']->getParams());
        self::assertSame(['code' => 'reason.no_rule', 'params' => []], $byMode['off']->getPayload()['reason']);
    }

    public function testWhilePausedAChangeIsRecordedAsWhatWouldHaveBeenDone(): void
    {
        $room = new RoomId($this->createRoom()->getId()->toRfc4122());
        $comfort = Decision::heat(new \App\Domain\Climate\Temperature(21.0), new Reason('reason.schedule', ['preset' => 'comfort', 'until' => '2026-10-26T22:30:00+01:00']));
        $this->audit()->logDecisionChange($room, $comfort, EvaluationTrigger::of('startup'), Season::Winter);

        $eco = Decision::heat(new \App\Domain\Climate\Temperature(18.0), new Reason('reason.room_vacant', ['preset' => 'eco', 'since' => '2026-10-26T06:00:00+01:00']));
        $this->audit()->logDecisionChange($room, $eco, new EvaluationTrigger('state:binary_sensor.presence', 'presence', 'Living presence', 'off'), Season::Winter);
        $this->audit()->logDecisionChange($room, $eco, EvaluationTrigger::of('schedule'), Season::Winter);
        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.house_empty', ['since' => '2026-10-26T06:30:00+01:00'])), new EvaluationTrigger('state:person.alice', 'person', 'Alice', 'not_home'), Season::Winter);

        self::assertSame([], $this->auditEntries('audit.decision.changed'));
        [$vacant, $empty] = $this->auditEntries('audit.decision.simulated');
        self::assertSame([
            'mode' => 'heat',
            'target' => 18.0,
            'season' => 'winter',
            'reason' => 'room_vacant',
            'reason_preset' => 'Eco',
            'reason_since' => '2026-10-26T06:00:00+01:00',
            'trigger' => 'presence',
            'trigger_entity' => 'Living presence',
            'trigger_state' => 'off',
        ], $vacant->getParams());
        self::assertSame([
            'mode' => 'off',
            'season' => 'winter',
            'reason' => 'house_empty',
            'reason_since' => '2026-10-26T06:30:00+01:00',
            'trigger' => 'person',
            'trigger_entity' => 'Alice',
            'trigger_state' => 'not_home',
        ], $empty->getParams());
        self::assertSame('state:person.alice', $empty->getPayload()['cause']);
        self::assertTrue($vacant->getPayload()['simulated']);
        self::assertSame('decision', $empty->getCategory());
        self::assertSame(ActorType::Automation, $empty->getActorType());
    }

    public function testThePausedWordingSaysNothingWasSent(): void
    {
        $translator = $this->service(TranslatorInterface::class);
        $off = ['mode' => 'off', 'season' => 'winter'];
        $heat = ['mode' => 'heat', 'target' => 21.0, 'season' => 'winter'];

        self::assertSame("En pause\u{00A0}: HA Climate aurait coupé le chauffage. Rien n’a été envoyé.", $translator->trans('audit.decision.simulated', $off, 'audit', 'fr'));
        self::assertSame("En pause\u{00A0}: HA Climate aurait réglé le chauffage sur 21\u{00A0}°C. Rien n’a été envoyé.", $translator->trans('audit.decision.simulated', $heat, 'audit', 'fr'));
        self::assertSame('Paused: HA Climate would have turned the heating off. Nothing was sent.', $translator->trans('audit.decision.simulated', $off, 'audit', 'en'));
        self::assertSame('Paused: HA Climate would have set the heating to 21 °C. Nothing was sent.', $translator->trans('audit.decision.simulated', $heat, 'audit', 'en'));
        self::assertSame('Paused: HA Climate would have turned the cooling off. Nothing was sent.', $translator->trans('audit.decision.simulated', ['mode' => 'off', 'season' => 'summer'], 'audit', 'en'));
    }

    /**
     * Every automatic action is shown with why it happened and what triggered it.
     *
     * @param array<string, scalar|null> $params
     */
    #[DataProvider('explainedEntries')]
    public function testAnAutomaticActionIsRenderedWithItsReasonAndTrigger(string $key, array $params, string $french, string $english): void
    {
        $entry = new AuditEntry(new \DateTimeImmutable('2026-10-26T07:00:00Z'), ActorType::Automation, 'decision', $key, $params);
        $this->service(HaTimeZone::class)->remember('Europe/Paris');
        $renderer = $this->service(AuditMessageRenderer::class);

        self::assertSame($french, $renderer->render($entry, 'fr'));
        self::assertSame($english, $renderer->render($entry, 'en'));
    }

    /**
     * @return iterable<string, array{string, array<string, scalar|null>, string, string}>
     */
    public static function explainedEntries(): iterable
    {
        yield 'schedule slot change' => [
            'audit.decision.changed',
            ['mode' => 'heat', 'target' => 17.0, 'reason' => 'schedule', 'reason_preset' => 'Nuit', 'reason_until' => '2026-10-26T22:30:00+01:00', 'trigger' => 'schedule'],
            "Chauffage réglé à 17 °C. Raison\u{00A0}: planning Nuit jusqu’à 22:30. Déclencheur\u{00A0}: changement de créneau du planning.",
            'Heating set to 17 °C. Reason: Nuit schedule until 22:30. Trigger: schedule slot change.',
        ];
        yield 'presence gone' => [
            'audit.decision.changed',
            ['mode' => 'heat', 'target' => 18.0, 'reason' => 'room_vacant', 'reason_preset' => 'Eco', 'reason_since' => '2026-10-26T07:30:00+01:00', 'trigger' => 'rule_deadline'],
            "Chauffage réglé à 18 °C. Raison\u{00A0}: pièce inoccupée depuis 07:30, préréglage Eco. Déclencheur\u{00A0}: fin d’un délai d’attente.",
            'Heating set to 18 °C. Reason: room empty since 07:30, Eco preset. Trigger: end of a waiting delay.',
        ];
        yield 'presence detected' => [
            'audit.command.sent',
            ['device' => 'climate.living', 'service' => 'climate.set_temperature', 'mode' => 'heat', 'target' => 21.0, 'reason' => 'schedule', 'reason_preset' => 'Confort', 'reason_until' => '2026-10-26T22:30:00+01:00', 'trigger' => 'presence', 'trigger_entity' => 'Mouvement salon', 'trigger_state' => 'on'],
            "climate.living réglé en chauffage à 21 °C. Raison\u{00A0}: planning Confort jusqu’à 22:30. Déclencheur\u{00A0}: présence détectée (Mouvement salon).",
            'climate.living set to heating at 21 °C. Reason: Confort schedule until 22:30. Trigger: presence detected (Mouvement salon).',
        ];
        yield 'window opened' => [
            'audit.decision.changed',
            ['mode' => 'off', 'reason' => 'opening_open', 'reason_since' => '2026-10-26T07:55:00+01:00', 'trigger' => 'opening', 'trigger_entity' => 'Fenêtre salon', 'trigger_state' => 'open'],
            "Arrêt. Raison\u{00A0}: fenêtre ou porte ouverte depuis 07:55. Déclencheur\u{00A0}: ouverture de Fenêtre salon.",
            'Switched off. Reason: window or door open since 07:55. Trigger: Fenêtre salon opened.',
        ];
        yield 'everybody left' => [
            'audit.decision.simulated',
            ['mode' => 'off', 'season' => 'winter', 'reason' => 'house_empty', 'reason_since' => '2026-10-26T07:30:00+01:00', 'trigger' => 'person', 'trigger_entity' => 'Alice', 'trigger_state' => 'not_home'],
            "En pause\u{00A0}: HA Climate aurait coupé le chauffage. Rien n’a été envoyé. Raison\u{00A0}: personne à la maison depuis 07:30. Déclencheur\u{00A0}: départ de Alice.",
            'Paused: HA Climate would have turned the heating off. Nothing was sent. Reason: nobody home since 07:30. Trigger: Alice left.',
        ];
        yield 'temperature' => [
            'audit.decision.changed',
            ['mode' => 'heat', 'target' => 21.0, 'reason' => 'preheat', 'reason_preset' => 'Confort', 'reason_at' => '2026-10-26T09:00:00+01:00', 'trigger' => 'temperature', 'trigger_entity' => 'Température salon', 'trigger_state' => '18.5', 'trigger_value' => 18.5],
            "Chauffage réglé à 21 °C. Raison\u{00A0}: préchauffage pour atteindre Confort à 09:00. Déclencheur\u{00A0}: température relevée à 18,5\u{00A0}°C (Température salon).",
            'Heating set to 21 °C. Reason: preheating to reach Confort at 09:00. Trigger: temperature measured at 18.5 °C (Température salon).',
        ];
        yield 'postponed by anti-cycling' => [
            'audit.command.deferred',
            ['device' => 'climate.living', 'until' => '2026-10-26T08:10:00+01:00', 'reason' => 'anti_cycling_min_off', 'reason_until' => '2026-10-26T08:10:00+01:00', 'trigger' => 'startup'],
            "Commande vers climate.living reportée jusqu’à 08:10. Raison\u{00A0}: anti-cyclage, durée d’arrêt minimale pas encore écoulée. Déclencheur\u{00A0}: démarrage de HA Climate.",
            'Command to climate.living postponed until 08:10. Reason: anti-cycling, minimum off time not reached yet. Trigger: HA Climate started.',
        ];
        yield 'postponement recorded before triggers were' => [
            'audit.command.deferred',
            ['device' => 'climate.living', 'until' => '2026-10-26T08:10:00+01:00', 'reason' => 'reason.anti_cycling_min_on'],
            "Commande vers climate.living reportée jusqu’à 08:10. Raison\u{00A0}: anti-cyclage, durée de marche minimale pas encore écoulée.",
            'Command to climate.living postponed until 08:10. Reason: anti-cycling, minimum run time not reached yet.',
        ];
        yield 'simulation recorded before triggers were' => [
            'audit.decision.simulated',
            ['mode' => 'heat', 'target' => 21.0, 'season' => 'winter', 'reason' => 'schedule', 'preset' => 'Confort', 'until' => '2026-10-26T22:30:00+01:00'],
            "En pause\u{00A0}: HA Climate aurait réglé le chauffage sur 21\u{00A0}°C. Rien n’a été envoyé. Raison\u{00A0}: planning Confort jusqu’à 22:30.",
            'Paused: HA Climate would have set the heating to 21 °C. Nothing was sent. Reason: Confort schedule until 22:30.',
        ];
        yield 'decision recorded before reasons were' => [
            'audit.decision.changed',
            ['mode' => 'heat', 'target' => 21.0],
            'Chauffage réglé à 21 °C',
            'Heating set to 21 °C',
        ];
    }

    public function testAChangeOfReasonAloneIsRecorded(): void
    {
        $room = new RoomId($this->createRoom()->getId()->toRfc4122());
        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.no_schedule')), EvaluationTrigger::of('startup'));

        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.no_rule')), EvaluationTrigger::of('reload'));

        self::assertCount(1, $this->auditEntries('audit.decision.changed'));
    }

    public function testForgettingARoomMakesItsNextDecisionTheFirstAgain(): void
    {
        $room = new RoomId($this->createRoom()->getId()->toRfc4122());
        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.no_schedule')), EvaluationTrigger::of('startup'));

        $this->audit()->forget($room);
        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.no_rule')), EvaluationTrigger::of('reload'));

        self::assertSame([], $this->auditEntries('audit.decision.changed'));
    }

    public function testAnEvaluationFailureIsRecordedOncePerDistinctProblem(): void
    {
        $room = new RoomId($this->createRoom()->getId()->toRfc4122());

        $this->audit()->logEvaluationFailure($room, 'No temperature');
        $this->audit()->logEvaluationFailure($room, 'No temperature');
        self::assertCount(1, $this->auditEntries('audit.evaluation.failed'));

        $this->audit()->logEvaluationFailure($room, 'Other problem');
        self::assertCount(2, $this->auditEntries('audit.evaluation.failed'));

        // Once the room works again, a new failure is news again.
        $this->audit()->logDecisionChange($room, Decision::off(new Reason('reason.no_rule')), EvaluationTrigger::of('reload'));
        $this->audit()->logEvaluationFailure($room, 'Other problem');
        self::assertCount(3, $this->auditEntries('audit.evaluation.failed'));
    }

    /**
     * Every audit key the code can write must be translated in each supported language.
     *
     * @param array<string, scalar|null> $params
     */
    #[DataProvider('auditMessages')]
    public function testEveryAuditKeyIsTranslatedInEnglishAndFrench(string $key, array $params): void
    {
        $translator = $this->service(TranslatorInterface::class);

        foreach (['en', 'fr'] as $locale) {
            $text = $translator->trans($key, $params, 'audit', $locale);
            self::assertNotSame($key, $text, \sprintf('"%s" is not translated in %s.', $key, $locale));
            self::assertStringNotContainsString('{', $text, \sprintf('"%s" has an unresolved placeholder in %s: %s', $key, $locale, $text));
            self::assertStringNotContainsString('=', $text);
        }
        self::assertNotSame($translator->trans($key, $params, 'audit', 'en'), $translator->trans($key, $params, 'audit', 'fr'));
    }

    /**
     * @return iterable<string, array{string, array<string, scalar|null>}>
     */
    public static function auditMessages(): iterable
    {
        yield 'engine started' => ['audit.engine.started', ['rooms' => 2, 'timers' => 1, 'overrides' => 0, 'commands' => 3]];
        yield 'decision heat' => ['audit.decision.changed', ['mode' => 'heat', 'target' => 21.5]];
        yield 'decision cool' => ['audit.decision.changed', ['mode' => 'cool', 'target' => 24.0]];
        yield 'decision off' => ['audit.decision.changed', ['mode' => 'off']];
        yield 'simulated off winter' => ['audit.decision.simulated', ['mode' => 'off', 'season' => 'winter']];
        yield 'simulated off summer' => ['audit.decision.simulated', ['mode' => 'off', 'season' => 'summer']];
        yield 'simulated heat' => ['audit.decision.simulated', ['mode' => 'heat', 'target' => 21.0, 'season' => 'winter']];
        yield 'simulated cool' => ['audit.decision.simulated', ['mode' => 'cool', 'target' => 24.0, 'season' => 'summer']];
        yield 'simulated unknown mode' => ['audit.decision.simulated', ['mode' => 'weird', 'season' => 'winter']];
        yield 'reason schedule' => ['audit.explanation.reason', ['reason' => 'schedule', 'preset' => 'Comfort', 'until' => '2026-10-26T22:30:00+01:00']];
        yield 'reason preheat' => ['audit.explanation.reason', ['reason' => 'preheat', 'preset' => 'Comfort', 'at' => '2026-10-26T06:30:00+01:00']];
        yield 'reason without device' => ['audit.explanation.reason', ['reason' => 'no_device']];
        yield 'reason without schedule' => ['audit.explanation.reason', ['reason' => 'no_schedule']];
        yield 'reason without rule' => ['audit.explanation.reason', ['reason' => 'no_rule']];
        yield 'reason vacation' => ['audit.explanation.reason', ['reason' => 'vacation', 'returnAt' => '2026-11-02T18:00:00+01:00']];
        yield 'reason house empty' => ['audit.explanation.reason', ['reason' => 'house_empty', 'since' => '2026-10-26T06:00:00+01:00']];
        yield 'reason opening' => ['audit.explanation.reason', ['reason' => 'opening_open', 'since' => '2026-10-26T06:00:00+01:00']];
        yield 'reason boost' => ['audit.explanation.reason', ['reason' => 'boost', 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'reason manual' => ['audit.explanation.reason', ['reason' => 'manual_override', 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'reason stopped' => ['audit.explanation.reason', ['reason' => 'stopped', 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'reason stop signal' => ['audit.explanation.reason', ['reason' => 'stop_signal', 'entity' => 'Fireplace']];
        yield 'reason room vacant' => ['audit.explanation.reason', ['reason' => 'room_vacant', 'preset' => 'Eco', 'since' => '2026-10-26T06:00:00+01:00']];
        yield 'reason old season off' => ['audit.explanation.reason', ['reason' => 'season_off']];
        yield 'reason minimum off time' => ['audit.explanation.reason', ['reason' => 'anti_cycling_min_off']];
        yield 'reason minimum run time' => ['audit.explanation.reason', ['reason' => 'anti_cycling_min_on']];
        yield 'reason unknown' => ['audit.explanation.reason', ['reason' => 'brand_new']];
        foreach (['startup', 'reload', 'reconnect', 'boost', 'stop', 'override_cancelled', 'alert', 'schedule', 'rule_deadline', 'command_deferred', 'timer', 'brand_new'] as $trigger) {
            yield 'trigger '.$trigger => ['audit.explanation.trigger', ['trigger' => $trigger]];
        }
        yield 'trigger presence on' => ['audit.explanation.trigger', ['trigger' => 'presence', 'trigger_entity' => 'Motion', 'trigger_state' => 'on']];
        yield 'trigger presence off' => ['audit.explanation.trigger', ['trigger' => 'presence', 'trigger_entity' => 'Motion', 'trigger_state' => 'off']];
        yield 'trigger stop signal on' => ['audit.explanation.trigger', ['trigger' => 'stop_signal', 'trigger_entity' => 'Fireplace', 'trigger_state' => 'on']];
        yield 'trigger stop signal off' => ['audit.explanation.trigger', ['trigger' => 'stop_signal', 'trigger_entity' => 'Fireplace', 'trigger_state' => 'off']];
        yield 'trigger opening open' => ['audit.explanation.trigger', ['trigger' => 'opening', 'trigger_entity' => 'Window', 'trigger_state' => 'open']];
        yield 'trigger opening closed' => ['audit.explanation.trigger', ['trigger' => 'opening', 'trigger_entity' => 'Window', 'trigger_state' => 'closed']];
        yield 'trigger opening unavailable' => ['audit.explanation.trigger', ['trigger' => 'opening', 'trigger_entity' => 'Window', 'trigger_state' => 'unavailable']];
        yield 'trigger person home' => ['audit.explanation.trigger', ['trigger' => 'person', 'trigger_entity' => 'Alice', 'trigger_state' => 'home']];
        yield 'trigger person away' => ['audit.explanation.trigger', ['trigger' => 'person', 'trigger_entity' => 'Alice', 'trigger_state' => 'not_home']];
        yield 'trigger person in a zone' => ['audit.explanation.trigger', ['trigger' => 'person', 'trigger_entity' => 'Alice', 'trigger_state' => 'Work']];
        yield 'trigger temperature' => ['audit.explanation.trigger', ['trigger' => 'temperature', 'trigger_entity' => 'Sensor', 'trigger_state' => '19.5', 'trigger_value' => 19.5]];
        yield 'trigger device' => ['audit.explanation.trigger', ['trigger' => 'device', 'trigger_entity' => 'Heat pump', 'trigger_state' => 'heat']];
        yield 'trigger weather' => ['audit.explanation.trigger', ['trigger' => 'weather', 'trigger_entity' => 'Home', 'trigger_state' => 'sunny']];
        yield 'trigger anchor' => ['audit.explanation.trigger', ['trigger' => 'anchor', 'trigger_entity' => 'Alarm', 'trigger_state' => '2026-10-26T06:30:00+01:00']];
        yield 'trigger entity' => ['audit.explanation.trigger', ['trigger' => 'entity', 'trigger_entity' => 'Sensor', 'trigger_state' => 'unavailable']];
        yield 'paused' => ['audit.engine.paused', []];
        yield 'resumed' => ['audit.engine.resumed', []];
        yield 'command heat' => ['audit.command.sent', ['device' => 'climate.a', 'service' => 'climate.set_temperature', 'mode' => 'heat', 'target' => 21.0]];
        yield 'command cool' => ['audit.command.sent', ['device' => 'climate.a', 'service' => 'climate.set_temperature', 'mode' => 'cool', 'target' => 24.0]];
        yield 'command off' => ['audit.command.sent', ['device' => 'climate.a', 'service' => 'climate.set_hvac_mode', 'mode' => 'off', 'target' => null]];
        yield 'command failed' => ['audit.command.failed', ['device' => 'climate.a', 'service' => 'climate.set_temperature', 'error' => 'boom']];
        yield 'command deferred' => ['audit.command.deferred', ['device' => 'climate.a', 'until' => '2026-10-26T08:00:00+01:00', 'reason' => 'reason.min_off']];
        yield 'manual change' => ['audit.manual_change.detected', ['device' => 'climate.a', 'oldMode' => 'heat', 'newMode' => 'heat', 'oldTemperature' => '21 °C', 'newTemperature' => '24 °C']];
        yield 'evaluation failed' => ['audit.evaluation.failed', ['error' => 'boom']];
        yield 'maintenance' => ['audit.maintenance.done', ['audit' => 12, 'commands' => 1, 'overrides' => 0]];
        yield 'reloaded' => ['audit.configuration.reloaded', ['rooms' => 2, 'entities' => 9]];
        yield 'connection lost' => ['audit.connection.lost', []];
        yield 'connection restored' => ['audit.connection.restored', []];
        yield 'alert opened' => ['audit.alert.opened', ['key' => 'entity.sensor.living_temperature', 'type' => 'entity_unavailable']];
        yield 'alert resolved' => ['audit.alert.resolved', ['key' => 'entity.sensor.living_temperature', 'type' => 'entity_unavailable']];
        yield 'notification sent' => ['audit.notification.sent', ['type' => 'window_open', 'target' => 'notify.mobile_app_phone']];
        yield 'notification failed' => ['audit.notification.failed', ['type' => 'window_open', 'target' => 'notify.mobile_app_phone', 'error' => 'boom']];
        yield 'boost ended in a vacant room' => ['audit.override.boost_ended_vacant', ['since' => '2026-10-26T06:00:00+01:00']];
        yield 'boost kept' => ['audit.override.boost_kept', []];
        yield 'boost target' => ['audit.override.boost_target', ['target' => 22.5, 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'boost cooling' => ['audit.override.boost_started', ['mode' => 'cool', 'delta' => 1.5, 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'boost heating' => ['audit.override.boost_started', ['mode' => 'heat', 'delta' => 1.5, 'until' => '2026-10-26T09:00:00+01:00']];
        yield 'manual off' => ['audit.override.manual_started', ['mode' => 'off', 'until' => '2026-10-26T10:00:00+01:00']];
        yield 'manual heat' => ['audit.override.manual_started', ['mode' => 'heat', 'target' => 24.0, 'until' => '2026-10-26T10:00:00+01:00']];
        yield 'manual cool' => ['audit.override.manual_started', ['mode' => 'cool', 'target' => 24.0, 'until' => '2026-10-26T10:00:00+01:00']];
        yield 'stop started' => ['audit.override.stop_started', ['until' => '2026-10-26T10:00:00+01:00']];
        yield 'stop cancelled' => ['audit.override.cancelled', ['type' => 'stop']];
        yield 'override cancelled' => ['audit.override.cancelled', ['type' => 'boost']];
    }

    public function testTheTestedKeysAreExactlyThoseUsedInTheSources(): void
    {
        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/src'));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && 'php' === $file->getExtension()) {
                preg_match_all("/'(audit\\.[a-z_]+(?:\\.[a-z_]+)+)'/", (string) file_get_contents($file->getPathname()), $matches);
                $used = [...$used, ...$matches[1]];
            }
        }
        $tested = array_unique(array_map(static fn (array $case): string => $case[0], [...self::auditMessages()]));

        // No longer written since a boost is a temperature, still worded for the history.
        $used[] = 'audit.override.boost_started';
        $used = array_unique($used);
        sort($used);
        sort($tested);
        self::assertSame($used, $tested, 'Add the new audit key to auditMessages() and to both audit translation files.');
    }

    private function audit(): AuditLogger
    {
        return $this->service(AuditLogger::class);
    }
}
