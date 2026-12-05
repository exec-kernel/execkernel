<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class HistoryLimitExceededException extends PerformanceException
{
    public function __construct(string $historyType, int $entries, int $maxEntries)
    {
        parent::__construct(
            ekCode: 'EK-PERF-004',
            message: 'Historial supera el límite permitido.',
            context: [
                'history_type' => $historyType,
                'entries' => $entries,
                'max_entries' => $maxEntries,
            ],
            severity: 'WARNING',
        );
    }
}
