<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

interface AuditLoggerInterface
{
    /**
     * Record an audit event for compliance and traceability.
     *
     * @param AuditEvent $event Audit event to log.
     */
    public function log(AuditEvent $event): void;
}
