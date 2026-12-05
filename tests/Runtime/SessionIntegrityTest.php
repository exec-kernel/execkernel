<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SessionIntegrityException;
use ExecKernel\Exception\SessionPersistenceTimeoutException;
use ExecKernel\Infrastructure\Security\HmacSessionIntegrity;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use ExecKernel\SessionStore\InMemorySessionSignatureStore;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionSignatureStoreInterface;
use ExecKernel\SessionStore\SessionStoreInterface;
use ExecKernel\SessionStore\SignedSessionStore;
use ExecKernel\SessionStore\TimeoutAwareSessionStore;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class SessionIntegrityTest extends TestCase
{
    public function testSessionStateFromArrayRejectsMissingSignature(): void
    {
        $state = $this->buildState();
        $integrity = new HmacSessionIntegritySigner('test-key');

        $this->expectException(SessionIntegrityException::class);

        try {
            SessionState::fromArray($state->toArray(), null, $integrity);
        } catch (SessionIntegrityException $exception) {
            self::assertSame('EK-SEC-SES-001', $exception->ekCode);
            self::assertSame('signature_missing', $exception->context['reason'] ?? null);

            throw $exception;
        }
    }

    public function testSessionStateFromArrayRejectsInvalidSignature(): void
    {
        $state = $this->buildState();
        $integrity = new HmacSessionIntegritySigner('test-key');
        $payload = $state->toArray();
        $payload['signature'] = 'invalid-signature';

        $this->expectException(SessionIntegrityException::class);

        try {
            SessionState::fromArray($payload, null, $integrity);
        } catch (SessionIntegrityException $exception) {
            self::assertSame('EK-SEC-SES-001', $exception->ekCode);
            self::assertSame('signature_invalid', $exception->context['reason'] ?? null);

            throw $exception;
        }
    }

    public function testHmacSessionIntegrityDetectsContextAndHistoryTampering(): void
    {
        $state = $this->buildState(contextValues: ['role' => 'user'], historyEdges: [10], historyNodes: [1, 2]);
        $integrity = new HmacSessionIntegrity('test-key');
        $signature = $integrity->sign($state);

        self::assertTrue($integrity->verify($state, $signature));

        $tamperedContext = $state->withContext(new Context(['role' => 'admin']));
        self::assertFalse($integrity->verify($tamperedContext, $signature));

        $tamperedHistory = $state->withHistory(new History([10, 11], [1, 2, 3]));
        self::assertFalse($integrity->verify($tamperedHistory, $signature));
    }

    public function testSignedSessionStorePropagatesSignatureLookupFailure(): void
    {
        $state = $this->buildState();
        $store = new SessionIntegritySessionStore($state);
        $integrity = new HmacSessionIntegritySigner('test-key');
        $signatureStore = new ThrowingSignatureStore();
        $signedStore = new SignedSessionStore($store, $signatureStore, $integrity);

        $this->expectException(SessionIntegrityException::class);

        try {
            $signedStore->load('session-lookup');
        } catch (SessionIntegrityException $exception) {
            self::assertSame('signature_lookup_failed', $exception->context['reason'] ?? null);

            throw $exception;
        }
    }

    public function testSignedSessionStoreRejectsTamperedState(): void
    {
        $store = new SessionIntegritySessionStore();
        $signatureStore = new InMemorySessionSignatureStore();
        $integrity = new HmacSessionIntegritySigner('test-key');
        $signedStore = new SignedSessionStore($store, $signatureStore, $integrity);
        $state = $this->buildState(contextValues: ['step' => 1]);

        $signedStore->save('session-tamper', $state);

        $tampered = $state->withContext(new Context(['step' => 2]));
        $store->setState('session-tamper', $tampered);

        $this->expectException(SessionIntegrityException::class);

        try {
            $signedStore->load('session-tamper');
        } catch (SessionIntegrityException $exception) {
            self::assertSame('signature_invalid', $exception->context['reason'] ?? null);

            throw $exception;
        }
    }

    public function testTimeoutAwareSessionStoreRejectsExpiredPersistenceWindow(): void
    {
        $state = $this->buildState();
        $store = new SessionIntegritySessionStore($state);
        $stopwatch = new SessionIntegrityFixedStopwatch(PerformanceBudget::MAX_PERSIST_TIME_MS + 1.0);
        $timeoutStore = new TimeoutAwareSessionStore($store, $stopwatch);

        $this->expectException(SessionPersistenceTimeoutException::class);

        try {
            $timeoutStore->load('session-timeout');
        } catch (SessionPersistenceTimeoutException $exception) {
            self::assertSame('EK-PERSIST-003', $exception->ekCode);

            throw $exception;
        }
    }

    private function buildState(
        array $contextValues = ['step' => 0],
        array $historyEdges = [],
        array $historyNodes = [1],
    ): SessionState {
        return new SessionState(
            '1',
            1,
            new Context($contextValues),
            new History($historyEdges, $historyNodes),
            1700000000,
            1700000100,
            1700000100,
            flowId: 1,
        );
    }
}

final class SessionIntegrityFixedStopwatch implements StopwatchInterface, StopwatchRunningInterface
{
    public function __construct(private readonly float $elapsedMs)
    {
    }

    public function start(): StopwatchRunningInterface
    {
        return $this;
    }

    public function elapsedMs(): float
    {
        return $this->elapsedMs;
    }
}

final class SessionIntegritySessionStore implements SessionStoreInterface
{
    /** @var array<string, SessionState> */
    private array $sessions = [];

    public function __construct(?SessionState $state = null, ?string $sessionId = null)
    {
        if ($state instanceof SessionState) {
            $this->sessions[$sessionId ?? 'session-lookup'] = $state;
        }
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

    public function setState(string $sessionId, SessionState $state): void
    {
        $this->sessions[$sessionId] = $state;
    }
}

final class ThrowingSignatureStore implements SessionSignatureStoreInterface
{
    public function saveSignature(string $sessionId, string $signature): void
    {
    }

    public function loadSignature(string $sessionId): ?string
    {
        throw new RuntimeException('signature store unavailable');
    }

    public function deleteSignature(string $sessionId): void
    {
    }
}
