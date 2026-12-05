<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface ErrorTelemetryEmitterInterface
{
    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void;
}
