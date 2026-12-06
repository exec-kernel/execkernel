<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EdgeReuseException extends EdgeException
{
    public function __construct(int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-CYCLE-001',
            message: 'This edge has already been used in the session.',
            context: ['edge_id' => $edgeId],
            httpStatus: 409,
        );
    }
}
