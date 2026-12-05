<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class NonTerminalOutputException extends OutputException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-OUTPUT-001',
            message: 'Nodo no terminal con outputs definidos.',
            context: ['node_id' => $nodeId],
        );
    }
}
