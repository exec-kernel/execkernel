<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Security;

interface SandboxDriverInterface
{
    /**
     * @param array<string, mixed> $context
     */
    public function execute(string $code, array $context): SandboxResult;
}
