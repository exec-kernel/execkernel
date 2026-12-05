<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\SessionPersistenceResult;

interface SessionStoreInterface
{
    public function save(string $sessionId, SessionState $state): SessionPersistenceResult;

    public function load(string $sessionId): ?SessionState;

    public function delete(string $sessionId): void;
}
