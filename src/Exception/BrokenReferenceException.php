<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class BrokenReferenceException extends GraphException
{
    public function __construct(int $edgeId, int $missingNodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-006',
            message: 'Edge points to a nonexistent node.',
            context: ['edge_id' => $edgeId, 'missing_node_id' => $missingNodeId],
        );
    }
}
