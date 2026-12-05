<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionState;

final class SessionPersistenceResult
{
    public function __construct(
        public readonly SessionState $state,
        public readonly bool $persisted,
        public readonly ?string $stateHash = null,
        /** @var list<string> Non-fatal operational diagnostics. */
        public readonly array $warnings = [],
    ) {
    }

    public static function persisted(SessionState $state, ?string $stateHash = null): self
    {
        return new self($state, true, $stateHash);
    }

    public static function stateless(SessionState $state, ?string $stateHash = null): self
    {
        return new self($state, false, $stateHash);
    }

    public function withHash(?string $stateHash): self
    {
        if ($stateHash === $this->stateHash) {
            return $this;
        }

        return new self($this->state, $this->persisted, $stateHash, $this->warnings);
    }

    public function withWarning(string $warning): self
    {
        if (in_array($warning, $this->warnings, true)) return $this;
        return new self($this->state, $this->persisted, $this->stateHash, [...$this->warnings, $warning]);
    }

}
