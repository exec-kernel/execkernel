<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SandboxRuntimeException extends SandboxException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-RULE-021',
            message: 'Error en la ejecución del sandbox.',
            context: $context,
        );
    }
}
