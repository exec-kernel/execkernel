<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;

final class SessionVersionUpgradeDecision
{
    /**
     * @param array<string, mixed> $context
     */
    private function __construct(
        public readonly bool $allowed,
        public readonly ?Graph $graph,
        public readonly ?SessionState $state,
        public readonly ?string $message,
        public readonly array $context,
    ) {
    }

    public static function allow(?Graph $graph = null, ?SessionState $state = null): self
    {
        return new self(true, $graph, $state, null, []);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function block(string $message, array $context = []): self
    {
        return new self(false, null, null, $message, $context);
    }
}
