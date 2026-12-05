<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Engine\Rules\RuleParameterContract;
use ExecKernel\Exception\ConditionException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\GraphValidationWarningRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class ConditionParameterValidationRule implements GraphValidationRuleInterface, GraphValidationWarningRuleInterface
{
    private array $warnings = [];

    public function __construct(private readonly bool $strict = true) {}

    public function validate(RawGraphData $data): void
    {
        $this->warnings = [];
        foreach ($data->conditions() as $condition) {
            $rule=$condition['rule'];
            try {
                RuleParameterContract::validate($rule,$condition['params']);
            } catch (ConditionException $e) {
                $context=['edge_id'=>$condition['edge_id'],'rule'=>$rule,'ek_code'=>$e->ekCode]+$e->context;
                if ($this->strict) {
                    throw new GraphValidationException($e->getMessage(),$context,'EK-GRAPH-040');
                }
                $this->warnings[]=new GraphValidationWarning($e->getMessage(),$context,'condition_parameters');
            }
        }
    }

    public function warnings(): array
    {
        return $this->warnings;
    }
}
