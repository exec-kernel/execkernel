<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

interface WebhookSleeperInterface
{
    public function sleepMs(int $milliseconds): void;
}
