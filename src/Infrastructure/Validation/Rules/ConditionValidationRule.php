<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class ConditionValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        foreach ($data->conditions() as $condition) {
            $rule = $condition['rule'] ?? null;
            $params = $condition['params'] ?? [];
            if (!is_string($rule) || $rule === '' || !is_array($params)) {
                throw new GraphValidationException(
                    'Condición inválida.',
                    ['condition' => $condition],
                    'EK-GRAPH-040'
                );
            }
        }
    }
}
