<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateEdgeException extends GraphException
{
    public function __construct(int $fromNodeId, int $toNodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-005',
            message: 'Edge duplicado entre nodos.',
            context: ['from_node_id' => $fromNodeId, 'to_node_id' => $toNodeId],
        );
    }
}
