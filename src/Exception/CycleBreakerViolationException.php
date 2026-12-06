<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class CycleBreakerViolationException extends SecurityException
{
    public function __construct(int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-SEC-CYC-001',
            message: 'Edge repeated in the session.',
            context: ['edge_id' => $edgeId],
            httpStatus: 409,
        );
    }
}
