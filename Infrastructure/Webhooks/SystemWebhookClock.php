<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class SystemWebhookClock implements WebhookClockInterface
{
    public function nowMs(): int
    {
        return (int) floor(hrtime(true) / 1_000_000);
    }
}
