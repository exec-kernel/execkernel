<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Engine\WebhookDispatcherInterface;

final class CompositeWebhookDispatcher implements WebhookDispatcherInterface
{
    /**
     * @param list<WebhookDispatcherInterface> $dispatchers
     */
    public function __construct(
        private readonly array $dispatchers,
    ) {
    }

    /**
     * @param array<string, mixed> $webhookConfig
     * @param array<string, mixed> $payload
     */
    public function dispatch(array $webhookConfig, array $payload): void
    {
        [$config,$payload]=WebhookDelivery::prepare($webhookConfig,$payload);
        $failed=false;
        foreach ($this->dispatchers as $dispatcher) {
            try {
                $dispatcher->dispatch($config,$payload);
            } catch (\Throwable) {
                $failed=true;
            }
        }
        if ($failed) {
            throw new WebhookDispatchException('One or more webhook delivery adapters failed.');
        }
    }
}
