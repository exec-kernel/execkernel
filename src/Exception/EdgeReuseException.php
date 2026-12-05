<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EdgeReuseException extends EdgeException
{
    public function __construct(int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-CYCLE-001',
            message: 'Este edge ya fue utilizado en la sesión.',
            context: ['edge_id' => $edgeId],
            httpStatus: 409,
        );
    }
}
