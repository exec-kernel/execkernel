<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Engine\WebhookDispatcherInterface;

final class AsyncWebhookDispatcher implements WebhookDispatcherInterface
{
    public function __construct(private readonly WebhookQueueInterface $queue)
    {
    }

    public function dispatch(array $webhookConfig, array $payload): void
    {
        [$config,$payload]=WebhookDelivery::prepare($webhookConfig,$payload);
        $this->queue->enqueue($config,$payload);
    }
}
