<?php

declare(strict_types=1);

namespace App\Domain\Decision\Rule;

use App\Domain\Climate\HvacMode;
use App\Domain\Decision\Decision;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomRuleInterface;

/**
 * Once nobody has been home for the configured delay, the room is switched off or, if the policy says so,
 * brought down to the absent preset (never above what the room would otherwise get: a room already off or
 * already more economical stays as it is; an absent preset the room is off for switches it off). Before the
 * delay, the room carries on and asks to be evaluated again the instant the delay elapses, so no Home Assistant
 * event is needed. A boost asked for during the absence, to warm the house up before coming back, wins.
 */
final readonly class HouseEmptyRule implements RoomRuleInterface
{
    public static function priority(): int
    {
        return 700;
    }

    public function apply(RoomEvaluationContext $context, callable $next): Decision
    {
        $since = $context->facts->houseEmptySince;
        if (null === $since || true === $context->facts->override?->overridesAbsenceAt($context->now)) {
            return $next($context);
        }

        $deadline = $since->modify(\sprintf('+%d seconds', $context->policy->houseEmptyDelaySeconds));
        if ($deadline > $context->now) {
            return $next($context)->withReevaluateAt($deadline);
        }

        $reason = new Reason('reason.house_empty', ['since' => $since->format(\DATE_ATOM)]);
        if ($context->policy->offWhenHouseEmpty) {
            return Decision::off($reason);
        }

        $decision = $next($context);
        if (null === $decision->target) {
            return $decision;
        }

        $mode = $context->mode();
        $absent = $context->room->presetTemperatures->for($context->policy->absentPreset, $mode);
        if (null === $absent) {
            return new Decision(HvacMode::Off, null, $reason, $decision->reevaluateAt);
        }

        $saves = HvacMode::Heat === $mode ? $absent->isBelow($decision->target) : $absent->isAbove($decision->target);
        if (!$saves) {
            return $decision;
        }

        return new Decision($mode, $absent, $reason, $decision->reevaluateAt);
    }
}
