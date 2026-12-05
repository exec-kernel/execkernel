<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

final class PerformanceBudget
{
    public const NODE_EXECUTION_MAX_MS = 20.0;
    public const CUSTOM_RULE_MAX_MS = 2.0;
    public const MAX_RULE_TIME_MS = 50.0;
    public const MAX_NAVIGATION_TIME_MS = 5.0;
    public const MAX_PERSIST_TIME_MS = 20.0;
    public const MAX_CONDITIONS_PER_EDGE = 32;
    public const NODE_PAYLOAD_MAX_BYTES = 64 * 1024;
    public const TERMINAL_PAYLOAD_MAX_BYTES = 128 * 1024;
    public const CONTEXT_MAX_ENTRIES = 128;
    public const CONTEXT_MAX_DEPTH = 4;
    public const HISTORY_MAX_LENGTH = 256;
}
