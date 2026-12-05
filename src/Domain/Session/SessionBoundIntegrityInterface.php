<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

/** A persistence seal authenticates the lookup identity as well as its state. */
interface SessionBoundIntegrityInterface extends SessionIntegrityInterface
{
    public function signForSession(string $sessionId, SessionState $state): string;

    public function verifyForSession(string $sessionId, SessionState $state, string $signature): bool;
}
