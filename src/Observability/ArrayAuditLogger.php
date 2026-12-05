<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class ArrayAuditLogger implements AuditLoggerInterface
{
    /**
     * @var array<int, AuditEvent>
     */
    private array $events = [];

    /**
     * Store an audit event in memory.
     *
     * @param AuditEvent $event Audit event to record.
     */
    public function log(AuditEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return array<int, AuditEvent>
     */
    public function events(): array
    {
        return $this->events;
    }
}
