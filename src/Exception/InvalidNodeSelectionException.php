<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class InvalidNodeSelectionException extends NodeException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-SELECT-002',
            message: 'Nodo destino no corresponde.',
            context: ['node_id' => $nodeId],
        );
    }
}
