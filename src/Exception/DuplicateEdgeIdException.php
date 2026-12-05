<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DuplicateEdgeIdException extends GraphException
{
    public function __construct(int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-GRAPH-004',
            message: 'Edge duplicado en el grafo.',
            context: ['edge_id' => $edgeId],
        );
    }
}
