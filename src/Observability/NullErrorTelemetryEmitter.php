<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class NullErrorTelemetryEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
    }
}
