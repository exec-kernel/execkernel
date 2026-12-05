<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class WebhookIdempotencyConfig
{
    public function __construct(
        public readonly bool $enabled,
        public readonly string $headerName,
        public readonly WebhookIdempotencyKeyGeneratorInterface $generator,
    ) {
        if ($this->enabled && ($this->headerName === '' || in_array(strtolower($this->headerName), ['content-type','accept','x-execkernel-signature'], true))) {
            throw new \InvalidArgumentException('Idempotency requires a non-reserved header name.');
        }
    }
}
