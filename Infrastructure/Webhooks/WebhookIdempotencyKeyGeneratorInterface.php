<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

interface WebhookIdempotencyKeyGeneratorInterface
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $webhookConfig
     */
    public function generate(array $payload, array $webhookConfig): string;
}
