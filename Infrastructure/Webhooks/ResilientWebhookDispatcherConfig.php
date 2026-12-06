<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class ResilientWebhookDispatcherConfig
{
    public function __construct(
        public readonly WebhookRetryPolicy $retryPolicy,
        public readonly int $timeoutMs,
        public readonly WebhookCircuitBreakerConfig $circuitBreaker,
        public readonly WebhookIdempotencyConfig $idempotency,
    ) {
        if ($this->timeoutMs <= 0) {
            throw new \InvalidArgumentException('Timeout must be greater than 0.');
        }
    }
}
