<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class TerminalNodeTransitionException extends SessionException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-STATE-004',
            message: 'No se puede continuar desde un nodo terminal.',
            context: ['node_id' => $nodeId],
        );
    }
}
