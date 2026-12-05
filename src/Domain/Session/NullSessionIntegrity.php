<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

final class NullSessionIntegrity implements SessionIntegrityInterface
{
    public function sign(SessionState $state): string
    {
        return '';
    }

    public function verify(SessionState $state, string $signature): bool
    {
        return true;
    }
}
