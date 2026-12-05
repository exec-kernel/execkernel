<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class UsleepWebhookSleeper implements WebhookSleeperInterface
{
    public function sleepMs(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        time_nanosleep(intdiv($milliseconds, 1000), ($milliseconds % 1000) * 1_000_000);
    }
}
