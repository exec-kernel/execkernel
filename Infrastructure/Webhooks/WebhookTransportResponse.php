<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class WebhookTransportResponse
{
    public function __construct(
        public readonly int $statusCode,
        public readonly string $body,
    ) {
    }
}
