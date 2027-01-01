<?php

declare(strict_types=1);

namespace App\Domain\Decision\Rule;

use App\Domain\Decision\Decision;
use App\Domain\Decision\OverrideType;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomRuleInterface;

/**
 * Keeps the room off because something else heats it (a fire is burning...): until the time the user chose, or
 * for as long as one of the room's stop signals is active. It comes before the vacation and the empty house, which
 * may otherwise run the room at the absent preset, and it beats a boost.
 */
final readonly class StopRule implements RoomRuleInterface
{
    public static function priority(): int
    {
        return 850;
    }

    public function apply(RoomEvaluationContext $context, callable $next): Decision
    {
        $override = $context->facts->override;
        if (OverrideType::Stop === $override?->type && null !== $override->endsAt && !$override->hasEndedAt($context->now)) {
            $until = $override->endsAt->setTimezone($context->now->getTimezone())->format(\DATE_ATOM);

            return Decision::off(new Reason('reason.stopped', ['until' => $until]))->withReevaluateAt($override->endsAt);
        }

        if (null !== $context->facts->stopSignal) {
            return Decision::off(new Reason('reason.stop_signal', ['entity' => $context->facts->stopSignal]));
        }

        return $next($context);
    }
}
