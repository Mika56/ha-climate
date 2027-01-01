<?php

declare(strict_types=1);

namespace App\Domain\Decision\Rule;

use App\Domain\Climate\HvacMode;
use App\Domain\Climate\Temperature;
use App\Domain\Decision\ActiveOverride;
use App\Domain\Decision\Decision;
use App\Domain\Decision\OverrideType;
use App\Domain\Decision\Reason;
use App\Domain\Decision\RoomEvaluationContext;
use App\Domain\Decision\RoomRuleInterface;

/**
 * Applies the boost or manual override in force.
 *
 * - Boost: the remaining rules give the base decision, the boost moves its target by the delta (up when
 *   heating, down when cooling, clamped to the temperature range). An "off" base stays off: a boost never
 *   switches a room on against the rules below it.
 * - Manual: the absolute target (or "off") chosen by the user wins over everything below, schedule included.
 *
 * Priority 500: the rules above it (no device 900, stop 850, vacation 800, house empty 700, opening 600) answer
 * first and the override is then not even consulted: an open window beats a boost or a manual setting. A boost
 * asked for during an absence is not stopped by it, though: the vacation and house empty rules then step aside (see
 * {@see ActiveOverride::$overridesAbsence}), and so does the room vacancy rule (400) for any boost. What remains
 * below is the "base" of a boost and is ignored by a manual override. A stop is the business of {@see StopRule}.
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
        $base = $next($context);
        $delta = $override->delta;
        if ($base->isOff() || null === $base->target || null === $delta) {
            return $base;
        }

        $reason = new Reason('reason.boost', ['delta' => $delta->toFloat(), 'until' => self::until($context, $override)]);
        $shift = HvacMode::Heat === $base->mode ? $delta->toFloat() : -$delta->toFloat();
        $target = new Temperature(max(Temperature::MIN, min(Temperature::MAX, $base->target->toFloat() + $shift)));

        return new Decision($base->mode, $target, $reason, $base->reevaluateAt);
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
