<?php

declare(strict_types=1);

namespace App\Infrastructure\HomeAssistant;

use App\Application\Port\HomeAssistant\SubscriptionInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

/**
 * A subscription of the WebSocket connection: its listener and the WebSocket id it currently uses (a new one
 * after each reconnection).
 *
 * Items are handed to the listener sequentially, from a fiber of their own, so a slow listener (or one that
 * calls the gateway) never blocks the connection reader.
 *
 * @internal
 *
 * @template T of object
 */
abstract class LiveSubscription implements SubscriptionInterface
{
    /** WebSocket message id of the live subscription, null while not subscribed. */
    public ?int $wsId = null;

    private bool $active = true;
    private bool $draining = false;

    /** @var list<T> */
    private array $queue = [];

    /**
     * @param \Closure(T): void                   $listener
     * @param \Closure(LiveSubscription<T>): void $onUnsubscribe
     */
    public function __construct(
        private readonly \Closure $listener,
        private readonly \Closure $onUnsubscribe,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The WebSocket command that (re)starts the subscription, without its id.
     *
     * @return array<string, mixed>
     */
    abstract public function command(): array;

    /**
     * Called each time the subscription is about to be (re)started.
     */
    public function starting(): void
    {
    }

    /**
     * What the item is about, for the logs.
     *
     * @param T $item
     */
    abstract protected function subject(object $item): string;

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Stops delivering without telling Home Assistant (used when the connection is gone for good).
     */
    public function deactivate(): void
    {
        $this->active = false;
        $this->queue = [];
    }

    public function unsubscribe(): void
    {
        if (!$this->active) {
            return;
        }
        $this->deactivate();
        ($this->onUnsubscribe)($this);
    }

    /**
     * @param list<T> $items
     */
    public function dispatch(array $items): void
    {
        if (!$this->active || [] === $items) {
            return;
        }
        array_push($this->queue, ...$items);
        if (!$this->draining) {
            $this->draining = true;
            EventLoop::queue($this->drain(...));
        }
    }

    private function drain(): void
    {
        while ($this->active && null !== ($item = array_shift($this->queue))) {
            try {
                ($this->listener)($item);
            } catch (\Throwable $e) {
                $this->logger->error('Subscription listener failed for {subject}: {message}', [
                    'subject' => $this->subject($item),
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }
        $this->draining = false;
    }
}
