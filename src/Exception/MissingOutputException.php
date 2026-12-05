<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingOutputException extends InvalidOutputException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            'Nodo terminal sin outputs definidos.',
            ['node_id' => $nodeId],
        );
    }
}
