<?php

declare(strict_types=1);

namespace App\Application\Api\Input;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class BoostRequest
{
    public function __construct(
        #[Assert\Range(min: 5, max: 35)]
        public float $target,
        #[Assert\Range(min: 1, max: 1440)]
        public ?int $durationMinutes = null,
        public bool $untilNextSlot = false,
    ) {
    }

    #[Assert\Callback]
    public function validateHasAnEnd(ExecutionContextInterface $context): void
    {
        if (null === $this->durationMinutes && !$this->untilNextSlot) {
            $context->buildViolation('This value should not be blank.')->atPath('durationMinutes')->addViolation();
        }
    }
}
