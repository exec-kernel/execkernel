<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;

interface PayloadOutputHookInterface
{
    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array;
}
