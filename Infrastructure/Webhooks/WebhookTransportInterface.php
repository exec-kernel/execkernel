<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

interface WebhookTransportInterface
{
    public function send(WebhookRequest $request): WebhookTransportResponse;
}
