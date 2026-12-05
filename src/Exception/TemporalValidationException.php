<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class TemporalValidationException extends ConditionException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(string $ruleType, string $message, array $context = [])
    {
        parent::__construct(
            ekCode: 'EK-VALIDATION-001',
            message: $message,
            context: ['rule_type' => $ruleType, ...$context],
        );
    }
}
