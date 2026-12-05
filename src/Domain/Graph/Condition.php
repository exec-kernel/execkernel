<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Exception\GraphValidationException;

/**
 * Condition is a value object that matches the declarative rule format:
 * ['rule' => string, 'params' => array<string, mixed>]
 */
final class Condition
{
    public readonly array $params;

    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        public readonly string $rule,
        array $params = [],
        public readonly ?string $version = null,
    ) {
        if ($rule === '') {
            throw new InvalidRuleFormatException('Regla de condición vacía.', [
                'rule' => $rule,
            ]);
        }

        if ($this->version !== null && trim($this->version) === '') {
            throw new InvalidRuleFormatException('Versión de condición inválida.', [
                'rule' => $rule,
                'version' => $this->version,
            ]);
        }

        try {
            $this->params = DeclarativeArray::snapshot($params);
        } catch (GraphValidationException $exception) {
            throw new InvalidRuleFormatException('Parámetros de condición no declarativos.', $exception->context);
        }
    }

    /**
     * @param array<string, mixed> $condition
     */
    public static function fromArray(array $condition): self
    {
        $rule = is_string($condition['rule'] ?? null) ? $condition['rule'] : '';
        $params = $condition['params'] ?? [];
        $version = $condition['version'] ?? null;

        if (!is_array($params)) {
            throw new InvalidRuleFormatException('Parámetros de condición inválidos.', [
                'rule' => $rule,
            ]);
        }

        if ($version !== null && !is_string($version)) {
            throw new InvalidRuleFormatException('Versión de condición inválida.', [
                'rule' => $rule,
                'version' => $version,
            ]);
        }

        return new self($rule, $params, $version);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'rule' => $this->rule,
            'params' => $this->params,
        ];

        if ($this->version !== null) {
            $payload['version'] = $this->version;
        }

        return $payload;
    }
}
