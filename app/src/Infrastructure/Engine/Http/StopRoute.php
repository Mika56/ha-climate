<?php

declare(strict_types=1);

namespace App\Infrastructure\Engine\Http;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Application\Engine\Override\OverrideCommands;
use App\Application\Engine\Override\OverrideRejectedException;
use App\Domain\Exception\DomainExceptionInterface;
use App\Domain\Schedule\MinuteOfDay;

/**
 * `POST /internal/rooms/{roomId}/stop`: keeps a room off for a while, then answers with its new status.
 *
 * Body (JSON object, no other key accepted), exactly one of the first two being required:
 * - `durationMinutes`: integer from 1 to 1440;
 * - `untilMinuteOfDay`: integer from 0 to 1439, the next time it is that time in the Home Assistant time zone;
 * - `actor`: optional name or id of the Home Assistant user (default `api`), kept in the audit trail.
 */
final readonly class StopRoute implements InternalRouteInterface
{
    private const array KEYS = ['durationMinutes', 'untilMinuteOfDay', 'actor'];

    public function __construct(private OverrideCommands $commands)
    {
    }

    public function method(): string
    {
        return 'POST';
    }

    public function path(): string
    {
        return '/internal/rooms/{roomId}/stop';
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

        $duration = $body['durationMinutes'] ?? null;
        $until = $body['untilMinuteOfDay'] ?? null;
        if (null !== $duration && (!\is_int($duration) || $duration < 1 || $duration > BoostRoute::MAX_DURATION_MINUTES)) {
            return OverrideRouteSupport::badRequest(\sprintf('"durationMinutes" must be an integer between 1 and %d.', BoostRoute::MAX_DURATION_MINUTES));
        }
        if (null !== $until && (!\is_int($until) || $until < 0 || $until > MinuteOfDay::MAX)) {
            return OverrideRouteSupport::badRequest(\sprintf('"untilMinuteOfDay" must be an integer between 0 and %d.', MinuteOfDay::MAX));
        }
        if ((null === $duration) === (null === $until)) {
            return OverrideRouteSupport::badRequest('Give either "durationMinutes" or "untilMinuteOfDay".');
        }

        try {
            return JsonResponse::create($this->commands->stop($roomId, $duration, $until, $actor));
        } catch (OverrideRejectedException $e) {
            return OverrideRouteSupport::rejected($e);
        }
    }
}
