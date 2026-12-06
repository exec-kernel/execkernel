<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidEdgeException extends SecurityException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(int $edgeId, int $nodeId, string $reason = 'edge_invalid', array $context = [])
    {
        $context = array_merge([
            'edge_id' => $edgeId,
            'node_id' => $nodeId,
            'reason' => $reason,
        ], $context);

        parent::__construct(
            ekCode: 'EK-SEC-NAV-001',
            message: 'Invalid edge for the current node.',
            context: $context,
        );
    }
}
