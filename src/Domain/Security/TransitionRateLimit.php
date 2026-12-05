<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Security;

final class TransitionRateLimit
{
    public function __construct(
        public readonly int $maxTransitions,
        public readonly int $windowSeconds,
    ) {
        if ($this->maxTransitions <= 0) {
            throw new \InvalidArgumentException('maxTransitions must be greater than zero.');
        }

        if ($this->windowSeconds <= 0) {
            throw new \InvalidArgumentException('windowSeconds must be greater than zero.');
        }
    }

    public function minIntervalSeconds(): float
    {
        return $this->windowSeconds / $this->maxTransitions;
    }

    public function isExceeded(int $lastTransitionAt, int $timestamp): bool
    {
        if ($timestamp <= $lastTransitionAt) {
            return true;
        }

        // Whole-second timestamps require ceil(window / transitions).
        // Avoid rounding large integers through a floating point quotient.
        $minimum = intdiv($this->windowSeconds, $this->maxTransitions)
            + ($this->windowSeconds % $this->maxTransitions === 0 ? 0 : 1);
        $elapsed = $timestamp - $lastTransitionAt;
        // An overflowing positive difference is greater than any allowed
        // minimum interval (which is bounded by PHP_INT_MAX).
        return is_int($elapsed) && $elapsed < $minimum;
    }
}
