<?php

declare(strict_types=1);

namespace App\Domain\Decision\Rule;

use App\Domain\Climate\HvacMode;
use App\Domain\Decision\ActiveOverride;
use App\Domain\Decision\Decision;
use App\Domain\Decision\OverrideType;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomRuleInterface;

/**
 * Applies the boost or manual override in force.
 *
 * - Boost: the target asked for from the interface. It also switches on a room that the schedule keeps off.
 * - Manual: the target (or "off") set on the device itself.
 *
 * Both win over everything below: schedule, pre-heating and room vacancy.
 *
 * Priority 500: the rules above it (no device 900, stop 850, vacation 800, house empty 700, opening 600) answer
 * first and the override is then not even consulted: an open window beats a boost or a manual setting. A boost
 * asked for during an absence is not stopped by it, though: the vacation and house empty rules then step aside (see
 * {@see ActiveOverride::$overridesAbsence}). A stop is the business of {@see StopRule}.
 *
 * The override ends at its `endsAt` (always concrete, see {@see ActiveOverride}): the decision asks to be
 * evaluated again then, so the room falls back to the schedule with no event from Home Assistant.
 */
final readonly class OverrideRule implements RoomRuleInterface
{
    public static function priority(): int
    {
        return 500;
    }

    public function apply(RoomEvaluationContext $context, callable $next): Decision
    {
        $override = $context->facts->override;
        $mode = $context->mode();

        if (null === $override || OverrideType::Stop === $override->type || $override->hasEndedAt($context->now)) {
            return $next($context);
        }

        $decision = OverrideType::Boost === $override->type
            ? $this->boosted($context, $override, $next)
            : $this->manual($context, $override, $mode);

        return null === $override->endsAt ? $decision : $decision->withReevaluateAt($override->endsAt);
    }

    /**
     * @param callable(RoomEvaluationContext): Decision $next
     */
    private function boosted(RoomEvaluationContext $context, ActiveOverride $override, callable $next): Decision
    {
        $reason = new Reason('reason.boost', ['until' => self::until($context, $override)]);

        // The deadlines of the rules below still count: the room becoming vacant may end the boost.
        return new Decision($context->mode(), $override->target, $reason, $next($context)->reevaluateAt);
    }

    private function manual(RoomEvaluationContext $context, ActiveOverride $override, HvacMode $mode): Decision
    {
        $reason = new Reason('reason.manual_override', ['until' => self::until($context, $override)]);
        if (null === $override->target) {
            return Decision::off($reason);
        }

        return HvacMode::Heat === $mode ? Decision::heat($override->target, $reason) : Decision::cool($override->target, $reason);
    }

    private static function until(RoomEvaluationContext $context, ActiveOverride $override): ?string
    {
        return $override->endsAt?->setTimezone($context->now->getTimezone())->format(\DATE_ATOM);
    }
}
