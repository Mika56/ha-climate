<?php

declare(strict_types=1);

namespace App\Domain\Decision\Rule;

use App\Domain\Climate\HvacMode;
use App\Domain\Decision\Decision;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomRuleInterface;

/**
 * Lowers the comfort of a room nobody is in: after the room's vacancy delay, the vacancy preset replaces the
 * target, but only when it is more economical than what the rest of the chain decided (lower when heating,
 * higher when cooling). A vacancy preset the room is off for switches it off. Before the delay elapses, the
 * room asks to be evaluated again at that instant; so it does for the instant a visit in progress will have lasted
 * long enough to make the room occupied. A running boost is an explicit request, so the vacancy does not lower it (what
 * happens to a boost when everybody leaves is a setting of the room, applied before the rules).
 */
final readonly class RoomVacancyRule implements RoomRuleInterface
{
    public static function priority(): int
    {
        return 400;
    }

    public function apply(RoomEvaluationContext $context, callable $next): Decision
    {
        $since = $context->facts->roomVacantSince;
        $decision = $next($context);
        if (null === $since) {
            return $decision;
        }
        if (null !== $context->facts->occupiedAt) {
            $decision = $decision->withReevaluateAt($context->facts->occupiedAt);
        }

        $deadline = $since->modify(\sprintf('+%d seconds', $context->room->vacancyDelay));
        if ($deadline > $context->now) {
            return $decision->withReevaluateAt($deadline);
        }

        $mode = $context->mode();
        if (null === $decision->target || true === $context->facts->override?->isBoostAt($context->now)) {
            return $decision;
        }

        $preset = $context->policy->vacancyPreset;
        $economical = $context->room->presetTemperatures->for($preset, $mode);
        $reason = new Reason('reason.room_vacant', ['preset' => (string) $preset, 'since' => $since->format(\DATE_ATOM)]);
        if (null === $economical) {
            return new Decision(HvacMode::Off, null, $reason, $decision->reevaluateAt);
        }

        $saves = HvacMode::Heat === $mode ? $economical->isBelow($decision->target) : $economical->isAbove($decision->target);
        if (!$saves) {
            return $decision;
        }

        return new Decision($mode, $economical, $reason, $decision->reevaluateAt);
    }
}
