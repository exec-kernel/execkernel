<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class CustomRuleValidationRule implements GraphValidationRuleInterface
{
    private bool $strict;

    /**
     * @var string[]|null
     */
    private ?array $allowedHandlers;

    private bool $enforceAllowlist;

    /**
     * @param string[]|null $allowedHandlers
     */
    public function __construct(bool $strict, ?array $allowedHandlers = null)
    {
        $this->strict = $strict;
        $this->enforceAllowlist = $allowedHandlers !== null;
        if ($allowedHandlers === null) {
            $this->allowedHandlers = null;
            return;
        }

        $this->allowedHandlers = array_values(array_filter(
            $allowedHandlers,
            static fn (mixed $handler): bool => is_string($handler) && $handler !== '',
        ));
    }

    public function validate(RawGraphData $data): void
    {
        foreach ($data->conditions() as $condition) {
            $rule = $condition['rule'] ?? null;
            if (!is_string($rule) || $rule === '') {
                continue;
            }

            $normalizedRule = $rule === 'custom' ? 'custom_rule' : $rule;
            if ($normalizedRule !== 'custom_rule') {
                continue;
            }

            if ($this->strict && $this->allowedHandlers === null) {
                throw new GraphValidationException(
                    'Regla custom_rule requiere allowlist en modo estricto.',
                    ['condition' => $condition],
                    'EK-GRAPH-041',
                );
            }

            $params = $condition['params'] ?? null;
            if (!is_array($params)) {
                throw new GraphValidationException(
                    'Regla custom_rule con parámetros inválidos.',
                    ['condition' => $condition],
                    'EK-GRAPH-041',
                );
            }

            $handler = $params['handler'] ?? null;
            if (!is_string($handler) || $handler === '') {
                throw new GraphValidationException(
                    'Regla custom_rule sin handler.',
                    ['condition' => $condition],
                    'EK-GRAPH-041',
                );
            }

            if ($this->enforceAllowlist && !in_array($handler, $this->allowedHandlers ?? [], true)) {
                throw new GraphValidationException(
                    'Handler custom_rule no permitido.',
                    ['handler' => $handler, 'condition' => $condition],
                    'EK-GRAPH-041',
                );
            }
        }
    }
}
