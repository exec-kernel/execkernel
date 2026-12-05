<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

final class NullSessionLock implements SessionLockInterface
{
    public function acquire(string $sessionId): bool
    {
        return true;
    }

    public function release(string $sessionId): void
    {
    }
}
