<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class ConditionEvaluationResult
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly bool $allowed,
        public readonly ?string $rule = null,
        public readonly ?string $reason = null,
        public readonly ?string $ekCode = null,
        public readonly array $context = [],
    ) {
    }

    public static function allowed(): self
    {
        return new self(true);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function blocked(
        string $rule,
        string $reason,
        array $context = [],
        string $ekCode = 'EK-RULE-003',
    ): self {
        return new self(false, $rule, $reason, $ekCode, $context);
    }
}
