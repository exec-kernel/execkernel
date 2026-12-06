<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class InvalidEdgeSelectionException extends SessionException
{
    public function __construct(int $edgeId, int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-SELECT-001',
            message: 'Invalid edge selection for the current state.',
            context: ['edge_id' => $edgeId, 'node_id' => $nodeId],
        );
    }
}
