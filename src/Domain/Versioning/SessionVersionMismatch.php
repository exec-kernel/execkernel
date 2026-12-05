<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Versioning;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;

final class SessionVersionMismatch
{
    public function __construct(
        public readonly Graph $graph,
        public readonly SessionState $state,
        public readonly ?string $graphVersion,
        public readonly ?string $sessionGraphVersion,
        public readonly ?string $dslVersion,
        public readonly ?string $sessionDslVersion,
    ) {
    }

    public function hasGraphMismatch(): bool
    {
        return $this->graphVersion !== $this->sessionGraphVersion;
    }

    public function hasDslMismatch(): bool
    {
        return $this->dslVersion !== $this->sessionDslVersion;
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [
            'graph_version' => $this->graphVersion,
            'session_graph_version' => $this->sessionGraphVersion,
            'dsl_version' => $this->dslVersion,
            'session_dsl_version' => $this->sessionDslVersion,
        ];
    }
}
