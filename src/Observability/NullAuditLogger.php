<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class NullAuditLogger implements AuditLoggerInterface
{
    /**
     * Discard audit events without persisting them.
     *
     * @param AuditEvent $event Audit event to ignore.
     */
    public function log(AuditEvent $event): void
    {
        // Intentionally no-op.
    }
}
