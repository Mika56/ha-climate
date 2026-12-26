<?php

declare(strict_types=1);

namespace App\Application\Port\HomeAssistant;

/**
 * An event of the Home Assistant event bus.
 */
final readonly class HomeAssistantEvent
{
    /**
     * @param array<string, mixed> $data
     * @param string|null          $userId the Home Assistant user behind the event, when known
     */
    public function __construct(
        public string $type,
        public array $data,
        public ?string $userId = null,
    ) {
    }
}
