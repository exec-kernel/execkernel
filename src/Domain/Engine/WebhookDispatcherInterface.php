<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface WebhookDispatcherInterface
{
    /**
     * A delivery adapter receives configuration (possibly including a signing
     * secret) separately from payload. The adapter that serializes the HTTP
     * request signs the exact bytes it sends; never expose configuration as
     * event data. Queue adapters must preserve event_id and delivery_id.
     *
     * @param array<string, mixed> $webhookConfig
     * @param array<string, mixed> $payload
     */
    public function dispatch(array $webhookConfig, array $payload): void;
}
