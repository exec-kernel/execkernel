<?php
declare(strict_types=1);

use ExecKernel\Infrastructure\Webhooks\CurlWebhookTransport;
use ExecKernel\Infrastructure\Webhooks\DefaultWebhookIdempotencyKeyGenerator;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcherConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitBreakerConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookIdempotencyConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryPolicy;

// Application helper for these examples, not an ExecKernel API function.
function createWebhookDispatcher(int $maxAttempts = 1): ResilientWebhookDispatcher
{
    return new ResilientWebhookDispatcher(
        new ResilientWebhookDispatcherConfig(
            retryPolicy: new WebhookRetryPolicy(
                maxAttempts: $maxAttempts,
                baseDelayMs: 100,
                multiplier: 2.0,
                maxDelayMs: 1000,
            ),
            timeoutMs: 1000,
            circuitBreaker: new WebhookCircuitBreakerConfig(
                failureThreshold: 3,
                recoveryTimeoutMs: 30000,
                successThreshold: 1,
            ),
            idempotency: new WebhookIdempotencyConfig(
                enabled: true,
                headerName: 'Idempotency-Key',
                generator: new DefaultWebhookIdempotencyKeyGenerator(),
            ),
        ),
        transport: new CurlWebhookTransport(),
    );
}
