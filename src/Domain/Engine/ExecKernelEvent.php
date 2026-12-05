<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class ExecKernelEvent
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly ExecKernelEventType $type,
        public readonly array $data,
        public readonly int $timestamp,
        public readonly string $sessionId,
        public readonly ?string $graphCode = null,
        public readonly ?int $flowId = null,
        public readonly ?string $operationId = null,
        public readonly ?string $eventId = null,
        public readonly ?string $phase = null,
        public readonly ?int $sequence = null,
    ) {
    }
}
