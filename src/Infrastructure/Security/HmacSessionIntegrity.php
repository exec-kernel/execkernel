<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Security;

use ExecKernel\Domain\Session\SessionBoundIntegrityInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;

/** Compatibility entrypoint for the common, exact HMAC contract. */
final class HmacSessionIntegrity implements SessionBoundIntegrityInterface
{
    private readonly HmacSessionIntegritySigner $signer;

    public function __construct(#[\SensitiveParameter] string $key)
    {
        $this->signer = new HmacSessionIntegritySigner($key);
    }

    public function sign(SessionState $state): string
    {
        return $this->signer->sign($state);
    }

    public function verify(SessionState $state, #[\SensitiveParameter] string $signature): bool
    {
        return $this->signer->verify($state, $signature);
    }

    public function signForSession(string $sessionId, SessionState $state): string
    {
        return $this->signer->signForSession($sessionId, $state);
    }

    public function verifyForSession(string $sessionId, SessionState $state, #[\SensitiveParameter] string $signature): bool
    {
        return $this->signer->verifyForSession($sessionId, $state, $signature);
    }

    public function __debugInfo(): array
    {
        return ['configured' => true];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Signing key objects must not be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new \LogicException('Signing key objects must be configured explicitly.');
    }
}
