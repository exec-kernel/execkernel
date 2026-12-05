<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

final class RuleCircuitBreakerConfig
{
    public function __construct(
        public readonly int $failureThreshold,
        public readonly int $windowMs,
    ) {
        if ($this->failureThreshold < 1) {
            throw new \InvalidArgumentException('Circuit breaker requiere failureThreshold >= 1.');
        }

        if ($this->windowMs < 0) {
            throw new \InvalidArgumentException('Circuit breaker requiere windowMs >= 0.');
        }
    }
}
