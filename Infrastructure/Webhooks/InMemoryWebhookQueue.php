<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class InMemoryWebhookQueue implements WebhookQueueInterface
{
    /**
     * @var list<array{config: array<string, mixed>, payload: array<string, mixed>}>
     */
    private array $items = [];

    public function enqueue(array $webhookConfig, array $payload): void
    {
        $this->items[] = [
            'config' => $webhookConfig,
            'payload' => $payload,
        ];
    }

    /**
     * @return list<array{config: array<string, mixed>, payload: array<string, mixed>}>
     */
    public function items(): array
    {
        return $this->items;
    }
}
