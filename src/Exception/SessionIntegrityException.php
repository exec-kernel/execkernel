<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionIntegrityException extends SecurityException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $reason, array $context = [])
    {
        $context = array_merge(['reason' => $reason], $context);

        parent::__construct(
            ekCode: 'EK-SEC-SES-001',
            message: 'Fallo de integridad en la sesión.',
            context: $context,
            httpStatus: 409,
        );
    }
}
