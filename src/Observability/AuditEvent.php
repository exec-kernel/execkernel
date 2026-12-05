<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use DateTimeImmutable;

final class AuditEvent
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $event,
        public readonly string $ekCode,
        public readonly string $sessionId,
        public readonly array $data,
        public readonly DateTimeImmutable $timestamp = new DateTimeImmutable(),
    ) {
    }
}
