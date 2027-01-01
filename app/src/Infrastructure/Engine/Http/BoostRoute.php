<?php

declare(strict_types=1);

namespace App\Infrastructure\Engine\Http;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Application\Engine\Override\OverrideCommands;
use App\Application\Engine\Override\OverrideRejectedException;
use App\Domain\Climate\Temperature;
use App\Domain\Exception\DomainExceptionInterface;

/**
 * `POST /internal/rooms/{roomId}/boost`: boosts a room, then answers with its new status.
 *
 * Body (JSON object, no other key accepted):
 * - `target`: number from 5 to 35, the temperature of the room (°C) while the boost runs;
 * - `durationMinutes`: optional integer from 1 to 1440;
 * - `untilNextSlot`: optional boolean, the boost ends when the next schedule slot starts;
 * - `actor`: optional name or id of the Home Assistant user (default `api`), kept in the audit trail.
 * At least one of `durationMinutes` and `untilNextSlot` is required; with both, the earlier end wins.
 */
final readonly class BoostRoute implements InternalRouteInterface
{
    public const int MAX_DURATION_MINUTES = 1440;
    public const string DEFAULT_ACTOR = 'api';

    private const array KEYS = ['target', 'durationMinutes', 'untilNextSlot', 'actor'];

    public function __construct(private OverrideCommands $commands)
    {
    }

    public function method(): string
    {
        return 'POST';
    }

    public function path(): string
    {
        return '/internal/rooms/{roomId}/boost';
    }

    public function requiresToken(): bool
    {
        return true;
    }

    public function handle(Request $request): Response
    {
        try {
            $roomId = OverrideRouteSupport::roomId($request);
            $body = OverrideRouteSupport::body($request, self::KEYS);
            $actor = OverrideRouteSupport::actor($body);
        } catch (DomainExceptionInterface $e) {
            return OverrideRouteSupport::badRequest($e->getMessage());
        }

        $target = $body['target'] ?? null;
        if (!\is_int($target) && !\is_float($target)) {
            return OverrideRouteSupport::badRequest('"target" is required and must be a number.');
        }
        if ($target < Temperature::MIN || $target > Temperature::MAX) {
            return OverrideRouteSupport::badRequest(\sprintf('"target" must be between %.1f and %.1f.', Temperature::MIN, Temperature::MAX));
        }

        $duration = $body['durationMinutes'] ?? null;
        if (null !== $duration && (!\is_int($duration) || $duration < 1 || $duration > self::MAX_DURATION_MINUTES)) {
            return OverrideRouteSupport::badRequest(\sprintf('"durationMinutes" must be an integer between 1 and %d.', self::MAX_DURATION_MINUTES));
        }

        $untilNextSlot = $body['untilNextSlot'] ?? false;
        if (!\is_bool($untilNextSlot)) {
            return OverrideRouteSupport::badRequest('"untilNextSlot" must be a boolean.');
        }
        if (null === $duration && !$untilNextSlot) {
            return OverrideRouteSupport::badRequest('Give "durationMinutes" or set "untilNextSlot".');
        }

        try {
            $status = $this->commands->boost($roomId, new Temperature((float) $target), $duration, $untilNextSlot, $actor);
        } catch (OverrideRejectedException $e) {
            return OverrideRouteSupport::rejected($e);
        }

        return JsonResponse::create($status);
    }
}
