<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateNodeIdException extends GraphException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-003',
            message: 'Nodo duplicado en el grafo.',
            context: ['node_id' => $nodeId],
        );
    }
}
