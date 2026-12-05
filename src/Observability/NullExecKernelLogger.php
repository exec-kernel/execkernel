<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class NullExecKernelLogger implements ExecKernelLoggerInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
    }
}
