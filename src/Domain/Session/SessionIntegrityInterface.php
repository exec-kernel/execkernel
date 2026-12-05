<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

interface SessionIntegrityInterface
{
    public function sign(SessionState $state): string;

    public function verify(SessionState $state, string $signature): bool;
}
