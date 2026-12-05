<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class NavigationTimeExceededException extends PerformanceException
{
    public function __construct(
        float $durationMs,
        float $maxMs,
        ?int $edgeId = null,
        ?int $nodeId = null,
    ) {
        $context = [
            'duration_ms' => $durationMs,
            'max_ms' => $maxMs,
            'scope' => 'navigation',
        ];

        if ($edgeId !== null) {
            $context['edge_id'] = $edgeId;
        }

        if ($nodeId !== null) {
            $context['node_id'] = $nodeId;
        }

        parent::__construct(
            ekCode: 'EK-PERF-001',
            message: 'Tiempo de navegación excedido.',
            context: $context,
        );
    }
}
