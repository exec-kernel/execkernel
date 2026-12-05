<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Security;

final class SandboxResult
{
    public function __construct(
        public readonly bool $allowed,
        public readonly ?string $errorCode,
        public readonly ?string $debugOutput = null,
    ) {
    }
}
