<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class UnknownRuleTypeException extends ConditionException
{
    public function __construct(string $ruleType)
    {
        parent::__construct(
            ekCode: 'EK-RULE-001',
            message: 'Tipo de regla desconocido.',
            context: ['rule_type' => $ruleType],
        );
    }
}
