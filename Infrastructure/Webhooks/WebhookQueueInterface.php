<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

interface WebhookQueueInterface
{
    /**
     * @param array<string, mixed> $webhookConfig
     * @param array<string, mixed> $payload
     */
    public function enqueue(array $webhookConfig, array $payload): void;
}
