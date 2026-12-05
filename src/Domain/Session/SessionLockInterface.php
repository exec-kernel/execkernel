<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

interface SessionLockInterface
{
    public function acquire(string $sessionId): bool;

    public function release(string $sessionId): void;
}
