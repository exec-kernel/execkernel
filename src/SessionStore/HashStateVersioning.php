<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Exception\SessionPersistenceConflictException;

/**
 * Generates deterministic state hashes using an exact typed JSON representation.
 */
final class HashStateVersioning implements StateVersioningInterface
{
    /**
     * @param SessionStoreInterface $store Source of persisted states for CAS checks.
     * @param string|null $salt Optional salt used when hashing the JSON payload.
     */
    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly ?string $salt = null,
    ) {
    }

    /**
     * @param string $sessionId
     * @param SessionState $state
     * @param string|null $expectedHash
     *
     * @throws SessionPersistenceConflictException
     */
    public function assertVersion(string $sessionId, SessionState $state, ?string $expectedHash = null): void
    {
        if ($expectedHash === null) {
            return;
        }

        $currentState = $this->store->load($sessionId);
        $actualHash = $currentState instanceof SessionState ? $this->hash($currentState) : null;

        if ($expectedHash !== $actualHash) {
            throw new SessionPersistenceConflictException($sessionId, $expectedHash, $actualHash);
        }

        // This is the precondition on the snapshot being interpreted, not
        // on a future candidate write (LockingSessionStore checks that
        // write against the backing store under its own lock).
        $inputHash=$this->hash($state);
        if ($expectedHash !== $inputHash) {
            throw new SessionPersistenceConflictException($sessionId, $expectedHash, $inputHash);
        }
    }

    /**
     * @param SessionState $state
     * @return string|null
     *
     * @throws \ExecKernel\Exception\SerializationException
     */
    public function hash(SessionState $state): ?string
    {
        // Preserve the order and types of the complete state projection.
        // In particular, strict context_value comparisons observe array order.
        $json = (new SessionStatePersistenceSerializer())->encode($state->toArray());
        // New token domain; callers must reacquire old optimistic tokens.
        $salt = $this->salt;
        $prefix = "execkernel-state-v2\\0" . ($salt === null ? 'none:' : strlen($salt) . ':' . $salt . ':');
        return hash('sha256', $prefix . $json);
    }
}
