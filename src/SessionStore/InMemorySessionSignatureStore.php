<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

final class InMemorySessionSignatureStore implements SessionSignatureStoreInterface
{
    /** @var array<string, string> */
    private array $signatures = [];

    public function saveSignature(string $sessionId, string $signature): void
    {
        $this->signatures[$sessionId] = $signature;
    }

    public function loadSignature(string $sessionId): ?string
    {
        return $this->signatures[$sessionId] ?? null;
    }

    public function deleteSignature(string $sessionId): void
    {
        unset($this->signatures[$sessionId]);
    }
}
