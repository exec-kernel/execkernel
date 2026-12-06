<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EdgeNotAllowedException extends EdgeException
{
    public function __construct(int $edgeId, int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-SELECT-001',
            message: 'Edge is not allowed from the current node.',
            context: ['edge_id' => $edgeId, 'node_id' => $nodeId],
        );
    }
}
