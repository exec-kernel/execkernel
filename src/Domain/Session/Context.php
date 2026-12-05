<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Exception\ContextLimitExceededException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\InvalidContextKeyException;

final class Context
{
    /** @var array<string, mixed> */
    private array $values;
    private ContextValidationPolicy $policy;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values = [], ?ContextValidationPolicy $policy = null)
    {
        $this->policy = $policy ?? ContextValidationPolicy::default();
        $this->values = self::enforceBudget(self::validate($values, $this->policy));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function with(string $key, mixed $value): self
    {
        $new = $this->values;
        $new[$key] = $value;

        return new self($new, $this->policy);
    }

    public function merge(self $other): self
    {
        return new self(array_merge($this->values, $other->values), $this->policy);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values, ?ContextValidationPolicy $policy = null): self
    {
        return new self($values, $policy);
    }

    /**
     * @param array<string, mixed> $values
     *
     * Genera telemetría EK-PERF-003 con `payload_type=context` cuando se supera
     * el presupuesto configurado para tamaño de contexto.
     *
     * @return array<string, mixed>
     */
    private static function enforceBudget(array $values): array
    {
        $entries = count($values);

        if ($entries > PerformanceBudget::CONTEXT_MAX_ENTRIES) {
            throw new ContextLimitExceededException($entries, PerformanceBudget::CONTEXT_MAX_ENTRIES, self::estimateBytes($values));
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function validate(array $values, ContextValidationPolicy $policy): array
    {
        $invalidKeys = [];
        $validated = [];

        foreach ($values as $key => $value) {
            if (!is_string($key) || !$policy->isKeyAllowed($key)) {
                $invalidKeys[] = $key;
                continue;
            }

            $validated[$key] = self::validatedValue($value, $policy, 1, $key);
        }

        if ($invalidKeys !== []) {
            throw new InvalidContextKeyException($invalidKeys);
        }

        return $validated;
    }

    private static function validatedValue(
        mixed $value,
        ContextValidationPolicy $policy,
        int $depth,
        string $path,
    ): mixed {
        if (is_array($value)) {
            if (!$policy->allowArrays) {
                throw new InvalidSessionStateException([
                    'reason' => 'context_array_not_allowed',
                    'key' => self::sanitizePath($path),
                ]);
            }

            if ($depth > $policy->maxDepth) {
                throw new InvalidSessionStateException([
                    'reason' => 'context_depth_exceeded',
                    'key' => self::sanitizePath($path),
                    'max_depth' => $policy->maxDepth,
                ]);
            }

            $validated = [];
            foreach ($value as $nestedKey => $nestedValue) {
                $nestedPath = $path . '.' . self::sanitizePathSegment($nestedKey);
                if (is_string($nestedKey) && preg_match('//u', $nestedKey) !== 1) {
                    throw new InvalidSessionStateException(['reason'=>'context_invalid_value','key'=>self::sanitizePath($nestedPath),'value_type'=>'invalid_utf8_key']);
                }
                $validated[$nestedKey] = self::validatedValue($nestedValue, $policy, $depth + 1, $nestedPath);
            }

            return $validated;
        }

        if (is_int($value) || is_bool($value)
            || (is_float($value) && is_finite($value))
            || (is_string($value) && preg_match('//u', $value) === 1)) {
            return $value;
        }

        throw new InvalidSessionStateException([
            'reason' => 'context_invalid_value',
            'key' => self::sanitizePath($path),
            'value_type' => get_debug_type($value),
        ]);
    }

    private static function sanitizePath(string $path): string
    {
        return preg_replace('/[^a-zA-Z0-9_.:-]/', '?', $path) ?? $path;
    }

    private static function sanitizePathSegment(mixed $segment): string
    {
        if (is_int($segment)) {
            return (string) $segment;
        }

        if (!is_string($segment)) {
            return 'invalid';
        }

        return self::sanitizePath($segment);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function estimateBytes(array $values): ?int
    {
        $encoded = json_encode($values);

        if ($encoded === false) {
            return null;
        }

        return strlen($encoded);
    }
}
