<?php

declare(strict_types=1);

namespace App\Infrastructure\HomeAssistant;

use App\Application\Port\HomeAssistant\EntityState;
use App\Application\Port\HomeAssistant\EntityStateChange;
use Psr\Log\LoggerInterface;

/**
 * State of one `subscribe_entities` subscription: its entities and the cache of their full states.
 *
 * @internal
 *
 * @extends LiveSubscription<EntityStateChange>
 */
final class EntitySubscription extends LiveSubscription
{
    /** True until the first event after (re)subscribing has been decoded. */
    public bool $awaitingInitial = true;

    /** @var array<string, EntityState> */
    public array $cache = [];

    /**
     * @param list<string>                                        $entityIds
     * @param \Closure(EntityStateChange): void                   $listener
     * @param \Closure(LiveSubscription<EntityStateChange>): void $onUnsubscribe
     */
    public function __construct(
        public readonly array $entityIds,
        \Closure $listener,
        \Closure $onUnsubscribe,
        LoggerInterface $logger,
    ) {
        parent::__construct($listener, $onUnsubscribe, $logger);
    }

    public function command(): array
    {
        return ['type' => 'subscribe_entities', 'entity_ids' => $this->entityIds];
    }

    public function starting(): void
    {
        $this->awaitingInitial = true;
    }

    protected function subject(object $item): string
    {
        return $item->entityId;
    }
}
