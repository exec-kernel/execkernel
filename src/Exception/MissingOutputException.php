<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class MissingOutputException extends InvalidOutputException
{
    public function __construct(int $nodeId)
    {
        parent::__construct(
            'Terminal node has no defined outputs.',
            ['node_id' => $nodeId],
        );
    }
}
