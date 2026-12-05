<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

interface RuntimeMonitorInterface
{
    /**
     * @param array<string, mixed> $payload
     */
    public function onEvent(string $eventName, array $payload): void;

    public function flush(): void;
}
