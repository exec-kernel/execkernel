<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

interface WebhookClockInterface
{
    public function nowMs(): int;
}
