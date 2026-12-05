<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class RuleEvaluationTimeoutException extends PerformanceException
{
    public function __construct(
        float $durationMs,
        float $maxMs,
        string $rule,
        ?int $edgeId = null,
    ) {
        $context = [
            'duration_ms' => $durationMs,
            'max_ms' => $maxMs,
            'rule' => $rule,
        ];

        if ($edgeId !== null) {
            $context['edge_id'] = $edgeId;
        }

        parent::__construct(
            ekCode: 'EK-RULE-004',
            message: 'Evaluación de regla excedió el tiempo máximo.',
            context: $context,
        );
    }
}
