<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class RuleCircuitOpenException extends ConditionException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-RULE-006',
            message: $message,
            context: $context,
        );
    }
}
