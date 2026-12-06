<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class TerminalNodeHasEdgesException extends GraphException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-007',
            message: 'Terminal node has outgoing edges.',
            context: ['node_id' => $nodeId],
        );
    }
}
