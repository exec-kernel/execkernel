<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class WebhookCircuitBreakerConfig
{
    public function __construct(
        public readonly int $failureThreshold,
        public readonly int $recoveryTimeoutMs,
        public readonly int $successThreshold,
    ) {
        if ($this->failureThreshold < 1) {
            throw new \InvalidArgumentException('Circuit breaker requiere failureThreshold >= 1.');
        }

        if ($this->recoveryTimeoutMs < 0) {
            throw new \InvalidArgumentException('Circuit breaker requiere recoveryTimeoutMs >= 0.');
        }

        if ($this->successThreshold < 1) {
            throw new \InvalidArgumentException('Circuit breaker requiere successThreshold >= 1.');
        }
    }
}
