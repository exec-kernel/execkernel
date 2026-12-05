<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\UnknownRuleTypeException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationWarningRuleInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class ConditionTypeValidationRule implements GraphValidationRuleInterface, GraphValidationWarningRuleInterface
{
    /**
     * @var string[]
     */
    private array $allowedRules = \ExecKernel\Domain\Engine\Rules\RuleParameterContract::TYPES;

    public function __construct(private readonly bool $strict = true, ?array $allowedRules = null)
    {
        if ($allowedRules !== null) {
            $this->allowedRules = array_values(array_filter(
                $allowedRules,
                static fn (mixed $rule): bool => is_string($rule) && $rule !== ''
            ));
        }
    }

    private array $warnings = [];

    public function warnings(): array { return $this->warnings; }

    public function validate(RawGraphData $data): void
    {
        $this->warnings=[];
        foreach ($data->conditions() as $condition) {
            $rule = $condition['rule'] ?? null;
            if (!is_string($rule) || $rule === '') {
                throw new InvalidRuleFormatException('Condición sin tipo de regla.', ['condition' => $condition]);
            }

            if (!is_array($condition['params'] ?? null)) {
                throw new InvalidRuleFormatException('Condición sin parámetros válidos.', ['condition' => $condition]);
            }

            if (!in_array($rule, $this->allowedRules, true)) {
                if (!$this->strict) {
                    $this->warnings[]=new GraphValidationWarning('Regla externa o desconocida; requiere registro runtime.',['edge_id'=>$condition['edge_id'],'rule'=>$rule],'condition_type');
                    continue;
                }
                throw new UnknownRuleTypeException($rule);
            }
        }
    }
}
