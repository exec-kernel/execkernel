<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class DefaultWebhookIdempotencyKeyGenerator implements WebhookIdempotencyKeyGeneratorInterface
{
    public function generate(array $payload, array $webhookConfig): string
    {
        $id=$payload['delivery_id'] ?? null;
        if (!is_string($id) || $id==='') {
            throw new WebhookDispatchException('Missing webhook delivery identity.');
        }
        return hash('sha256',serialize([$id,$webhookConfig['url'] ?? null]));
    }
}
