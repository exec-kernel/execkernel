<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class PerformanceBudget
{
    public const MAX_CONDITIONS_PER_EDGE = 32;
    public const NODE_PAYLOAD_MAX_BYTES = 64 * 1024;
    public const TERMINAL_PAYLOAD_MAX_BYTES = 128 * 1024;
    public const CONTEXT_MAX_ENTRIES = 128;
    public const CONTEXT_MAX_DEPTH = 4;
    public const HISTORY_MAX_LENGTH = 256;

    /**
     * Optional wall-clock acceptance thresholds, in milliseconds.
     * Null disables only that threshold, not measurement or sandbox isolation.
     */
    public function __construct(
        public readonly ?float $customRuleMaxMs = null,
        public readonly ?float $ruleMaxMs = null,
        public readonly ?float $navigationMaxMs = null,
        public readonly ?float $operationMaxMs = null,
    ) {
        foreach ([
            'customRuleMaxMs' => $customRuleMaxMs,
            'ruleMaxMs' => $ruleMaxMs,
            'navigationMaxMs' => $navigationMaxMs,
            'operationMaxMs' => $operationMaxMs,
        ] as $name => $limit) {
            if ($limit !== null && (!is_finite($limit) || $limit <= 0.0)) {
                throw new \InvalidArgumentException($name . ' must be a positive finite duration in milliseconds or null.');
            }
        }
    }
}
