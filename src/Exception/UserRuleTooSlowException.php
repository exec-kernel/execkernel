<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UserRuleTooSlowException extends PerformanceException
{
    public function __construct(
        float $durationMs,
        float $maxMs,
        ?string $handler = null,
        ?int $edgeId = null,
    ) {
        $context = [
            'duration_ms' => $durationMs,
            'max_ms' => $maxMs,
            'rule' => 'custom_rule',
        ];

        if ($handler !== null) {
            $context['handler'] = $handler;
        }

        if ($edgeId !== null) {
            $context['edge_id'] = $edgeId;
        }

        parent::__construct(
            ekCode: 'EK-PERF-002',
            message: 'Custom rule exceeded its time budget.',
            context: $context,
        );
    }
}
