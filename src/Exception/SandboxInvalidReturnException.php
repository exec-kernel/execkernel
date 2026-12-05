<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SandboxInvalidReturnException extends SandboxException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-RULE-022',
            message: 'El sandbox devolvió un valor inválido.',
            context: $context,
        );
    }
}
