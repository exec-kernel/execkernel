<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class RuleFailureException extends SecurityException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $rule, array $context = [])
    {
        $context = array_merge(['rule' => $rule], $context);

        parent::__construct(
            ekCode: 'EK-SEC-CON-001',
            message: 'Regla inválida o fallida.',
            context: $context,
        );
    }
}
