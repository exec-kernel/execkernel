<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

final class NullStateVersioning implements StateVersioningInterface
{
    public function assertVersion(string $sessionId, SessionState $state, ?string $expectedHash = null): void
    {
    }

    public function hash(SessionState $state): ?string
    {
        return null;
    }
}
