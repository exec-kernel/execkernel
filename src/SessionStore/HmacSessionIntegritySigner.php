<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionBoundIntegrityInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SerializationException;
use ExecKernel\Exception\SessionIntegrityException;

final class HmacSessionIntegritySigner implements SessionBoundIntegrityInterface
{
    public function __construct(
        #[\SensitiveParameter]
        private readonly string $key,
    ) {
        if ($key === '') {
            throw new \InvalidArgumentException('A non-empty signing key is required.');
        }
    }

    public function sign(SessionState $state): string
    {
        return $this->digest("execkernel-integrity-v2\0snapshot\0", $state);
    }

    public function verify(SessionState $state, #[\SensitiveParameter] string $signature): bool
    {
        return hash_equals($this->sign($state), $signature);
    }

    public function signForSession(string $sessionId, SessionState $state): string
    {
        if ($sessionId === '') {
            throw new SessionIntegrityException('signature_session_id_missing');
        }

        // Byte-length framing preserves an exact opaque lookup identity.
        return $this->digest("execkernel-integrity-v2\0session\0" . strlen($sessionId) . ':' . $sessionId, $state);
    }

    public function verifyForSession(string $sessionId, SessionState $state, #[\SensitiveParameter] string $signature): bool
    {
        return hash_equals($this->signForSession($sessionId, $state), $signature);
    }

    private function digest(string $domain, SessionState $state): string
    {
        try {
            // Do not sort maps or collapse integral floats. Both are
            // observable by strict rule comparisons.
            $json = (new SessionStatePersistenceSerializer())->encode($state->toArray());
        } catch (SerializationException) {
            throw new SessionIntegrityException('signature_serialization_failed');
        }

        return hash_hmac('sha256', $domain . $json, $this->key);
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
