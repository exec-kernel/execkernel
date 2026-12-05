<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface LoggerAdapterInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void;
}
