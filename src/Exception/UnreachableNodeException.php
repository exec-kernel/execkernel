<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UnreachableNodeException extends GraphException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-008',
            message: 'Node is unreachable from the root.',
            context: ['node_id' => $nodeId],
        );
    }
}
