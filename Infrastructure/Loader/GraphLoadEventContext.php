<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

final class GraphLoadEventContext
{
    public function __construct(
        public readonly ?string $sessionId = null,
        public readonly ?int $timestamp = null,
        public readonly ?string $expectedChecksum = null,
    ) {
    }
}
