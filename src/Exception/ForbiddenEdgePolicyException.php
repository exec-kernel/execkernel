<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ForbiddenEdgePolicyException extends SecurityException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(int $edgeId, array $context = [])
    {
        $context = array_merge(['edge_id' => $edgeId], $context);

        parent::__construct(
            ekCode: 'EK-SEC-POL-001',
            message: 'Edge prohibido por la política de seguridad.',
            context: $context,
        );
    }
}
