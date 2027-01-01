<?php

declare(strict_types=1);

namespace App\Infrastructure\Engine\Http;

use Amp\Http\HttpStatus;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use App\Application\Engine\Override\OverrideRejectedException;
use App\Domain\Exception\DomainExceptionInterface;
use App\Domain\Exception\InvalidValueException;
use App\Domain\Room\RoomId;

/**
 * Shared by the routes working on `/internal/rooms/{roomId}/...`.
 */
final class OverrideRouteSupport
{
    private function __construct()
    {
    }

    /**
     * @throws DomainExceptionInterface when the path carries an unusable room id
     */
    public static function roomId(Request $request): RoomId
    {
        $parameters = $request->getAttribute(InternalRouter::PARAMETERS_ATTRIBUTE);
        $value = \is_array($parameters) ? ($parameters['roomId'] ?? null) : null;

        return new RoomId(\is_string($value) ? rawurldecode($value) : '');
    }

    /**
     * The JSON object sent, which may only hold the given keys.
     *
     * @param list<string> $keys
     *
     * @return array<mixed>
     *
     * @throws DomainExceptionInterface
     */
    public static function body(Request $request, array $keys): array
    {
        $body = json_decode($request->getBody()->buffer(), true);
        if (!\is_array($body) || ([] !== $body && array_is_list($body))) {
            throw new InvalidValueException('The body must be a JSON object.');
        }
        $unknown = array_diff(array_keys($body), $keys);
        if ([] !== $unknown) {
            throw new InvalidValueException(\sprintf('Unknown field "%s".', implode('", "', array_map(strval(...), $unknown))));
        }

        return $body;
    }

    /**
     * @param array<mixed> $body
     *
     * @throws DomainExceptionInterface
     */
    public static function actor(array $body): string
    {
        $actor = $body['actor'] ?? BoostRoute::DEFAULT_ACTOR;
        if (!\is_string($actor) || '' === trim($actor) || mb_strlen($actor) > 128) {
            throw new InvalidValueException('"actor" must be a string of 1 to 128 characters.');
        }

        return trim($actor);
    }

    public static function badRequest(string $message): Response
    {
        return JsonResponse::create(['error' => 'invalid_request', 'message' => $message], HttpStatus::BAD_REQUEST);
    }

    public static function rejected(OverrideRejectedException $e): Response
    {
        $status = match ($e->reason) {
            OverrideRejectedException::ROOM_NOT_FOUND, OverrideRejectedException::NO_ACTIVE_OVERRIDE => HttpStatus::NOT_FOUND,
            OverrideRejectedException::NO_END => HttpStatus::BAD_REQUEST,
            default => HttpStatus::CONFLICT,
        };

        return JsonResponse::create(['error' => $e->reason, 'message' => $e->getMessage()], $status);
    }
}
