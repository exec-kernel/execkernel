<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Session\NullSessionLock;
use ExecKernel\Domain\Session\NullStateVersioning;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\SerializationException;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Observability\LoggerAdapterInterface;

final class LockingSessionStore implements ConditionalSessionStoreInterface
{
    /** @var array<string,true> Local fence until the caller reconciles/replaces the wrapper. */
    private array $uncertainReleases = [];

    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly SessionLockInterface $sessionLock,
        private readonly StateVersioningInterface $versioning = new NullStateVersioning(),
        private readonly ?LoggerAdapterInterface $logger = null,
    ) {
    }

    public function supportsConditionalWrites(): bool
    {
        return !($this->sessionLock instanceof NullSessionLock);
    }

    public function getStateHash(SessionState $state): string
    {
        $versioning = $this->versioning instanceof NullStateVersioning
            ? new HashStateVersioning($this->store) : $this->versioning;
        $hash = $versioning->hash($state);
        if ($hash === null || $hash === '') {
            throw new SerializationException(['reason'=>'session_version_hash_unavailable']);
        }
        return $hash;
    }

    public function hasUncertainRelease(string $sessionId): bool
    {
        return isset($this->uncertainReleases[$sessionId]);
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        return $this->persist($sessionId, $state, null, false);
    }

    public function saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult
    {
        // Preserve the legacy null = unconditional save contract.
        return $this->persist($sessionId, $state, $expectedHash, false);
    }

    public function createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        return $this->persist($sessionId, $state, null, true);
    }

    public function load(string $sessionId): ?SessionState
    {
        // Inspection/reconciliation remains available even when mutations are fenced.
        return $this->store->load($sessionId);
    }

    public function delete(string $sessionId): void
    {
        $this->acquire($sessionId);
        $confirmed = false;
        try {
            $this->store->delete($sessionId);
            $confirmed = true;
        } finally {
            $this->release($sessionId, 'delete', $confirmed);
        }
    }

    private function persist(string $sessionId, SessionState $state, ?string $expectedHash, bool $create): SessionPersistenceResult
    {
        $guarded = $create || $expectedHash !== null;
        if ($guarded && !$this->supportsConditionalWrites()) {
            throw new SessionLockNotAcquiredException($sessionId);
        }
        $this->acquire($sessionId);
        $result = null;
        $releaseConfirmed = true;
        $confirmed = false;
        try {
            $candidateHash = null;
            if ($guarded) {
                // Compare the actual backing store under the same lock used for
                // the subsequent write, not an independently injected store.
                $current = $this->store->load($sessionId);
                $actualHash = $current === null ? null : $this->getStateHash($current);
                if (($create && $current !== null) || (!$create && ($current === null || $expectedHash !== $actualHash))) {
                    throw new SessionPersistenceConflictException($sessionId, $expectedHash, $actualHash);
                }
                $candidateHash = $this->getStateHash($state);
                // Custom policies remain extension points; the built-in hash
                // provider has already been checked against the correct store.
                if (!($this->versioning instanceof HashStateVersioning)) {
                    $this->versioning->assertVersion($sessionId, $state, $expectedHash);
                }
            } else {
                $this->versioning->assertVersion($sessionId, $state, null);
            }
            $result = $this->store->save($sessionId, $state);
            if ($result->persisted && $result->state->toArray() !== $state->toArray()) {
                throw new DependencyFailureException(['reason'=>'session_save_unconfirmed']);
            }
            $confirmed = $result->persisted;
            if ($guarded && $result->state->toArray() === $state->toArray()) {
                $result = $result->withHash($candidateHash);
            }
        } finally {
            $releaseConfirmed = $this->release($sessionId, 'save', $confirmed);
        }

        return $releaseConfirmed ? $result : $result->withWarning('lock_release_unconfirmed');
    }

    private function acquire(string $sessionId): void
    {
        if ($this->hasUncertainRelease($sessionId)) {
            throw new SessionLockNotAcquiredException($sessionId);
        }
        try {
            $acquired = $this->sessionLock->acquire($sessionId);
        } catch (\Throwable) {
            // Do not release a lock whose ownership was never acknowledged.
            $acquired = false;
        }
        if (!$acquired) throw new SessionLockNotAcquiredException($sessionId);
    }

    private function release(string $sessionId, string $operation, bool $confirmed): bool
    {
        try {
            $this->sessionLock->release($sessionId);
            return true;
        } catch (\Throwable $exception) {
            $this->uncertainReleases[$sessionId] = true;
            try {
                $this->logger?->log('error','Session lock release unconfirmed',[
                    'reason'=>'lock_release_unconfirmed','operation'=>$operation,
                    'session_id'=>$sessionId,'persisted'=>$confirmed,'exception_class'=>$exception::class,
                ]);
            } catch (\Throwable) {
                // Never mask the operation outcome with an observer failure.
            }
            return false;
        }
    }
}
