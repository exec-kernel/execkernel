<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionLockInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\SessionStore\HashStateVersioning;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\LockingSessionStore;
use ExecKernel\SessionStore\SessionStoreInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class LockingSessionStoreTest extends TestCase
{
    public function testSaveFailsWhenLockIsHeldAndPreviousStateRemains(): void
    {
        $initialState = $this->buildState();
        $store = new LockingStoreMemorySessionStore($initialState);
        $lock = new LockingStoreSessionLock();
        $lock->forceLock('session-1');

        $lockingStore = new LockingSessionStore($store, $lock);
        $this->expectException(SessionLockNotAcquiredException::class);

        try {
            $lockingStore->save('session-1', $this->buildState(updatedAt: 1700000001));
        } catch (SessionLockNotAcquiredException $exception) {
            self::assertSame('EK-LOCK-001', $exception->ekCode);
            self::assertTrue($lock->isLocked('session-1'));
            self::assertSame($initialState, $store->load('session-1'));

            throw $exception;
        }
    }

    public function testSaveWithExpectedHashPropagatesConflictAndReleasesLock(): void
    {
        $initialState = $this->buildState();
        $store = new LockingStoreMemorySessionStore($initialState);
        $lock = new LockingStoreSessionLock();
        $versioning = new HashStateVersioning($store);

        $lockingStore = new LockingSessionStore($store, $lock, $versioning);
        $this->expectException(SessionPersistenceConflictException::class);

        try {
            $lockingStore->saveWithExpectedHash(
                'session-2',
                $this->buildState(updatedAt: 1700000002),
                'stale-hash',
            );
        } catch (SessionPersistenceConflictException $exception) {
            self::assertSame('EK-STATE-007', $exception->ekCode);
            self::assertSame($initialState, $store->load('session-2'));
            self::assertTrue($lock->wasReleased('session-2'));

            throw $exception;
        }
    }

    public function testHashPreservesOrderedStatePayloads(): void
    {
        $store = new LockingStoreMemorySessionStore($this->buildState());
        $versioning = new HashStateVersioning($store);

        $stateA = $this->buildState(
            contextValues: [
                'alpha' => ['b' => 2, 'a' => 1],
                'beta' => 3,
            ],
        );

        $stateB = $this->buildState(
            contextValues: [
                'beta' => 3,
                'alpha' => ['a' => 1, 'b' => 2],
            ],
        );

        self::assertNotSame($versioning->hash($stateA), $versioning->hash($stateB));
        self::assertSame($versioning->hash($stateA), $versioning->hash($stateA));
    }

    private function buildState(
        int $updatedAt = 1700000000,
        array $contextValues = ['key' => 'value'],
        array $historyEdges = [],
        array $historyNodes = [1],
    ): SessionState
    {
        return new SessionState(
            '1',
            1,
            new Context($contextValues, new ContextValidationPolicy(allowArrays: true)),
            new History($historyEdges, $historyNodes),
            1700000000,
            $updatedAt,
            1700000000,
            flowId: 1,
        );
    }
}

final class LockingStoreMemorySessionStore implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions = [];

    public function __construct(SessionState $initialState)
    {
        $this->sessions['session-1'] = $initialState;
        $this->sessions['session-2'] = $initialState;
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $this->sessions[$sessionId] = $state;

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }
}

final class LockingStoreSessionLock implements SessionLockInterface
{
    /** @var array<string, bool> */
    private array $locked = [];

    /** @var array<string, bool> */
    private array $released = [];

    public function acquire(string $sessionId): bool
    {
        if (($this->locked[$sessionId] ?? false) === true) {
            return false;
        }

        $this->locked[$sessionId] = true;
        return true;
    }

    public function release(string $sessionId): void
    {
        if (($this->locked[$sessionId] ?? false) === true) {
            unset($this->locked[$sessionId]);
        }

        $this->released[$sessionId] = true;
    }

    public function forceLock(string $sessionId): void
    {
        $this->locked[$sessionId] = true;
    }

    public function isLocked(string $sessionId): bool
    {
        return $this->locked[$sessionId] ?? false;
    }

    public function wasReleased(string $sessionId): bool
    {
        return $this->released[$sessionId] ?? false;
    }
}
