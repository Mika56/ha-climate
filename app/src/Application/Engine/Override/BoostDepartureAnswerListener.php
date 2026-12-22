<?php

declare(strict_types=1);

namespace App\Application\Engine\Override;

use App\Application\Engine\Audit\AuditLogger;
use App\Application\Port\HomeAssistant\CommandFailedException;
use App\Application\Port\HomeAssistant\HomeAssistantEvent;
use App\Application\Port\HomeAssistant\HomeAssistantGatewayInterface;
use App\Domain\Decision\OverrideType;
use App\Domain\Room\RoomId;
use App\Infrastructure\Persistence\Enum\ActorType;
use App\Infrastructure\Persistence\Repository\RoomOverrideRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Receives the answers to the notification of {@see BoostDepartureHandler}: the mobile apps of Home Assistant
 * fire an event when a button of a notification is pressed. An answer about a boost that is over is ignored.
 */
final readonly class BoostDepartureAnswerListener
{
    public const string EVENT_TYPE = 'mobile_app_notification_action';

    /** The actor of an answer whose Home Assistant user is not known. */
    private const string UNKNOWN_ACTOR = 'notification';

    public function __construct(
        private HomeAssistantGatewayInterface $gateway,
        private RoomOverrideRepository $overrides,
        private OverrideCommands $commands,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function listen(): void
    {
        try {
            $this->gateway->subscribeEvents(self::EVENT_TYPE, $this->onEvent(...));
        } catch (CommandFailedException $e) {
            // The engine works without it: only the buttons of the notification have no effect.
            $this->logger->warning('Home Assistant refused the subscription to the notification answers: {message}', ['message' => $e->getMessage()]);
        }
    }

    private function onEvent(HomeAssistantEvent $event): void
    {
        $action = $event->data['action'] ?? null;
        $parsed = \is_string($action) ? BoostDepartureAnswer::parse($action) : null;
        if (null === $parsed) {
            return; // A notification of somebody else.
        }

        [$answer, $boostId] = $parsed;
        $boost = $this->overrides->find($boostId);
        if (null === $boost || OverrideType::Boost !== $boost->getType() || !$boost->isActiveAt($this->clock->now())) {
            $this->logger->info('Answer about a boost that is over, ignored.');

            return;
        }

        $roomId = new RoomId($boost->getRoom()->getId()->toRfc4122());
        $actor = $event->userId ?? self::UNKNOWN_ACTOR;
        if (BoostDepartureAnswer::Keep === $answer) {
            $this->audit->log(ActorType::User, 'override', 'audit.override.boost_kept', [], $roomId, [], $actor);

            return;
        }

        try {
            $this->commands->cancel($roomId, $actor);
        } catch (OverrideRejectedException $e) {
            $this->logger->info('The boost could not be ended from the notification: {message}', ['message' => $e->getMessage()]);
        }
    }
}
