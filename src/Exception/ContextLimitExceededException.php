<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ContextLimitExceededException extends PerformanceException
{
    public function __construct(int $entries, int $maxEntries, ?int $estimatedBytes = null)
    {
        parent::__construct(
            ekCode: 'EK-PERF-003',
            message: 'Context excede el límite permitido.',
            context: [
                'payload_type' => 'context',
                'entries' => $entries,
                'max_entries' => $maxEntries,
                'estimated_bytes' => $estimatedBytes,
                'policy' => 'reject',
            ],
            severity: 'BLOCKER',
        );
    }
}
