<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class DirectCycleException extends GraphException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-CYCLE-002',
            message: 'Direct self-loop detected in the graph.',
            context: ['node_id' => $nodeId],
        );
    }
}
