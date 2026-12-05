<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Session\SessionState;

final class EngineResult
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly SessionState $state,
        public readonly array $payload,
        public readonly ?RuntimeEventBatch $eventBatch = null,
    ) {
    }
}
