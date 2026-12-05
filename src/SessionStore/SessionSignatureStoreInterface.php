<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

interface SessionSignatureStoreInterface
{
    public function saveSignature(string $sessionId, string $signature): void;

    public function loadSignature(string $sessionId): ?string;

    public function deleteSignature(string $sessionId): void;
}
