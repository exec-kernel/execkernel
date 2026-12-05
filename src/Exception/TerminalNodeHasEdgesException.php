<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class TerminalNodeHasEdgesException extends GraphException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-007',
            message: 'Nodo terminal con edges salientes.',
            context: ['node_id' => $nodeId],
        );
    }
}
