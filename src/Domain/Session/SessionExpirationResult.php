<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

final class SessionExpirationResult
{
    /**
     * @param array<string, mixed> $context
     */
    private function __construct(
        public readonly bool $expired,
        public readonly ?string $reason = null,
        public readonly array $context = [],
    ) {
    }

    /**
     * @return self
     */
    public static function active(): self
    {
        return new self(false);
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function expired(string $reason, array $context = []): self
    {
        return new self(true, $reason, $context);
    }
}
