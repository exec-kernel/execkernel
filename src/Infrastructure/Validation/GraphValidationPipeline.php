<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation;

use ExecKernel\Domain\Engine\TerminalOutputRegistry;
use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\Rules\ConditionValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\ConditionParameterValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\ConditionTypeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\CustomRuleValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\DeadEdgeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\EdgeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\LabelValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\MetadataValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\OutputValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\NodeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\PluginGraphValidatorRule;
use ExecKernel\Infrastructure\Validation\Rules\ReferenceValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\RuleVersionCompatibilityRule;
use ExecKernel\Infrastructure\Validation\Rules\SemanticValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\StructuralValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\VersionCompatibilityRule;

final class GraphValidationPipeline
{
    /**
     * @param GraphValidationRuleInterface[] $rules
     */
    public function __construct(private readonly array $rules)
    {
    }

    /**
     * @param GraphValidatorInterface[] $validators
     * @param string[]|null $allowedCustomHandlers
     */
    public static function default(
        string $engineVersion,
        CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        bool $strict = true,
        array $validators = [],
        ?TerminalOutputRegistry $terminalOutputRegistry = null,
        ?array $allowedCustomHandlers = null,
        array $pluginRuleTypes = [],
    ): self
    {
        $rules = [
            new StructuralValidationRule(),
            new ReferenceValidationRule(),
            new MetadataValidationRule($strict),
            new LabelValidationRule($strict),
            new NodeValidationRule(),
            new EdgeValidationRule(),
            new ConditionValidationRule(),
            new ConditionTypeValidationRule($strict,array_merge(\ExecKernel\Domain\Engine\Rules\RuleParameterContract::TYPES,$pluginRuleTypes)),
            new RuleVersionCompatibilityRule(),
            new ConditionParameterValidationRule($strict),
            new DeadEdgeValidationRule($strict),
            new CustomRuleValidationRule($strict, $allowedCustomHandlers),
            new OutputValidationRule($terminalOutputRegistry),
            new SemanticValidationRule(),
            new VersionCompatibilityRule($engineVersion, $compatibilityMode),
        ];

        foreach ($validators as $validator) {
            if ($validator instanceof GraphValidatorInterface) {
                $rules[] = new PluginGraphValidatorRule($validator);
            }
        }

        return new self($rules);
    }

    public function validate(RawGraphData $data): GraphValidationResult
    {
        $warnings = [];

        foreach ($this->rules as $rule) {
            $rule->validate($data);

            if ($rule instanceof GraphValidationWarningRuleInterface) {
                $warnings = array_merge($warnings, $rule->warnings());
            }
        }

        return new GraphValidationResult($warnings);
    }
}
