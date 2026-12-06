<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class NonTerminalOutputException extends OutputException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            ekCode: 'EK-OUTPUT-001',
            message: 'Non-terminal node has defined outputs.',
            context: ['node_id' => $nodeId],
        );
    }
}
