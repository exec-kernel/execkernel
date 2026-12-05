<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class EdgeNotFoundException extends EdgeException
{
    public function __construct(int $edgeId)
    {
        parent::__construct(
            ekCode: 'EK-SELECT-001',
            message: 'Edge no encontrado.',
            context: ['edge_id' => $edgeId],
        );
    }
}
