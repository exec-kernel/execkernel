<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface SchedulerEventDispatcherInterface
{
    public function dispatchSchedulerEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;
}
