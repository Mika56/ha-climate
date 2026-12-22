<?php

declare(strict_types=1);

namespace App\Infrastructure\HomeAssistant;

use App\Application\Port\HomeAssistant\HomeAssistantEvent;
use Psr\Log\LoggerInterface;

/**
 * One `subscribe_events` subscription, to a single type of event. Events fired while disconnected are missed.
 *
 * @internal
 *
 * @extends LiveSubscription<HomeAssistantEvent>
 */
final class EventSubscription extends LiveSubscription
{
    /**
     * @param \Closure(HomeAssistantEvent): void                   $listener
     * @param \Closure(LiveSubscription<HomeAssistantEvent>): void $onUnsubscribe
     */
    public function __construct(
        public readonly string $eventType,
        \Closure $listener,
        \Closure $onUnsubscribe,
        LoggerInterface $logger,
    ) {
        parent::__construct($listener, $onUnsubscribe, $logger);
    }

    public function command(): array
    {
        return ['type' => 'subscribe_events', 'event_type' => $this->eventType];
    }

    protected function subject(object $item): string
    {
        return $item->type;
    }
}
