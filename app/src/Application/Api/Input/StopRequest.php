<?php

declare(strict_types=1);

namespace App\Application\Api\Input;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Until when a room is kept off: for a duration, or until a time of the day in the Home Assistant time zone.
 */
final readonly class StopRequest
{
    public function __construct(
        #[Assert\Range(min: 1, max: 1440)]
        public ?int $durationMinutes = null,
        #[Assert\Range(min: 0, max: 1439)]
        public ?int $untilMinuteOfDay = null,
    ) {
    }

    #[Assert\Callback]
    public function validateHasOneEnd(ExecutionContextInterface $context): void
    {
        if (null === $this->durationMinutes && null === $this->untilMinuteOfDay) {
            $context->buildViolation('This value should not be blank.')->atPath('durationMinutes')->addViolation();
        }
        if (null !== $this->durationMinutes && null !== $this->untilMinuteOfDay) {
            $context->buildViolation('This value should be blank.')->atPath('untilMinuteOfDay')->addViolation();
        }
    }
}
