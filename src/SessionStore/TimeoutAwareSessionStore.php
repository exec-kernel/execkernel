<?php

declare(strict_types=1);

namespace ExecKernel\SessionStore;

use ExecKernel\Domain\Engine\BudgetDuration;
use ExecKernel\Domain\Engine\MonotonicStopwatch;
use ExecKernel\Domain\Engine\StopwatchInterface;
use ExecKernel\Domain\Engine\StopwatchRunningInterface;
use ExecKernel\Domain\Session\NullStateVersioning;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Session\StateVersioningInterface;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\SessionPersistenceTimeoutException;
use ExecKernel\Exception\SessionLockNotAcquiredException;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\NullRuntimeMetricsCollector;
use ExecKernel\Observability\RuntimeMetricNames;
use ExecKernel\SessionStore\SessionPersistenceResult;

final class TimeoutAwareSessionStore implements ConditionalSessionStoreInterface
{
    private MetricsAdapterInterface $metricsCollector;

    public function __construct(
        private readonly SessionStoreInterface $store,
        private readonly StopwatchInterface $stopwatch = new MonotonicStopwatch(),
        private readonly StateVersioningInterface $versioning = new NullStateVersioning(),
        private readonly bool $statelessOnFailure = false,
        ?MetricsAdapterInterface $metricsCollector = null,
        private readonly ?float $maxDurationMs = 20.0,
    ) {
        if ($maxDurationMs !== null && (!is_finite($maxDurationMs) || $maxDurationMs <= 0.0)) {
            throw new \InvalidArgumentException('maxDurationMs must be a positive finite duration in milliseconds or null.');
        }
        $this->metricsCollector = $metricsCollector ?? new NullRuntimeMetricsCollector();
    }

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        return $this->guardDuration(
            'save',
            $sessionId,
            fn (): SessionPersistenceResult => $this->store->save($sessionId, $state),
            $state,
        );
    }

    public function supportsConditionalWrites(): bool
    {
        return $this->store instanceof ConditionalSessionStoreInterface && $this->store->supportsConditionalWrites();
    }

    public function getStateHash(SessionState $state): string
    {
        if (!$this->supportsConditionalWrites()) {
            throw new \LogicException('Conditional writes are not available.');
        }
        return $this->store->getStateHash($state);
    }

    public function saveWithExpectedHash(string $sessionId, SessionState $state, ?string $expectedHash): SessionPersistenceResult
    {
        if ($expectedHash === null) return $this->save($sessionId, $state);
        if (!$this->supportsConditionalWrites()) throw new SessionLockNotAcquiredException($sessionId);
        return $this->guardDuration('save', $sessionId,
            fn (): SessionPersistenceResult => $this->store->saveWithExpectedHash($sessionId, $state, $expectedHash), $state);
    }

    public function createIfAbsent(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        if (!$this->supportsConditionalWrites()) throw new SessionLockNotAcquiredException($sessionId);
        return $this->guardDuration('save', $sessionId,
            fn (): SessionPersistenceResult => $this->store->createIfAbsent($sessionId, $state), $state);
    }

    public function load(string $sessionId): ?SessionState
    {
        return $this->guardDuration('load', $sessionId, fn (): ?SessionState => $this->store->load($sessionId));
    }

    public function delete(string $sessionId): void
    {
        $this->guardDuration('delete', $sessionId, function () use ($sessionId): void {
            $this->store->delete($sessionId);
        });
    }

    /**
     * @template TReturn
     * @param callable():TReturn $callback
     * @return TReturn
     */
    private function guardDuration(string $operation, ?string $sessionId, callable $callback, ?SessionState $state = null)
    {
        $timer = $this->stopwatch->start();
        $initialElapsed = BudgetDuration::elapsed($timer);

        if ($this->maxDurationMs !== null && $initialElapsed > $this->maxDurationMs) {
            $this->recordPersistenceLatency($operation, $initialElapsed);
            return $this->handleTimeout($operation, $sessionId, $state, $initialElapsed);
        }

        try {
            $result = $callback();
        } catch (ExecKernelException $exception) {
            $this->recordPersistenceLatency($operation, $this->elapsedMs($timer));
            // A logical conflict, lock rejection, integrity failure or inner
            // timeout must not be reclassified as a dependency outage or
            // bypassed by the opt-in stateless fallback.
            if ($exception instanceof DependencyFailureException
                && $this->statelessOnFailure && $state instanceof SessionState) {
                return $this->handleFailure($operation, $sessionId, $state, $exception);
            }
            throw $exception;
        } catch (\Throwable $exception) {
            $this->recordPersistenceLatency($operation, $this->elapsedMs($timer));
            return $this->handleFailure($operation, $sessionId, $state, $exception);
        }

        // A post-check cannot undo a mutation acknowledged by the inner
        // store. Preserve that acknowledgement (and the publication
        // boundary); for a save the histogram still records the overrun.
        $confirmedMutation = $operation === 'delete'
            || ($result instanceof SessionPersistenceResult && $result->persisted);
        // An invalid injected clock cannot disable a read/unconfirmed budget.
        // A measurement failure after confirmation cannot undo the write.
        $durationMs = $confirmedMutation
            ? $this->elapsedMs($timer)
            : BudgetDuration::elapsed($timer);
        $this->recordPersistenceLatency($operation, $durationMs);

        if (!$confirmedMutation && $this->maxDurationMs !== null && $durationMs !== null && $durationMs > $this->maxDurationMs) {
            return $this->handleTimeout($operation, $sessionId, $state, $durationMs);
        }

        if ($result instanceof SessionPersistenceResult) {
            return $this->attachHash($result);
        }

        return $result;
    }

    private function attachHash(SessionPersistenceResult $result): SessionPersistenceResult
    {
        if ($result->stateHash !== null) return $result;
        try {
            // Hash the actual acknowledged state, never a different candidate.
            return $result->withHash($this->versioning->hash($result->state));
        } catch (\Throwable) {
            // Optional enrichment cannot undo a commit or change fallback.
            return $result->withWarning('state_hash_unavailable');
        }
    }

    private function recordPersistenceLatency(string $operation, ?float $durationMs): void
    {
        if (!is_float($durationMs) && !is_int($durationMs)) {
            return;
        }

        $metricName = match ($operation) {
            'save' => RuntimeMetricNames::SESSION_WRITE_TIME,
            'load' => RuntimeMetricNames::SESSION_READ_TIME,
            default => null,
        };

        if ($metricName === null) {
            return;
        }

        try {
            $this->metricsCollector->observeHistogram($metricName, (float) $durationMs);
        } catch (\Throwable) {
            // Metrics must never affect persistence flow.
        }
    }

    private function handleTimeout(string $operation, ?string $sessionId, ?SessionState $state, float $durationMs): SessionPersistenceResult
    {
        if ($this->statelessOnFailure && $state instanceof SessionState) {
            return $this->attachHash(SessionPersistenceResult::stateless($state));
        }

        throw new SessionPersistenceTimeoutException(
            $operation,
            $durationMs,
            $this->maxDurationMs,
            $sessionId,
        );
    }

    private function handleFailure(
        string $operation,
        ?string $sessionId,
        ?SessionState $state,
        \Throwable $exception,
        ?float $durationMs = null,
    ): SessionPersistenceResult {
        if ($this->statelessOnFailure && $state instanceof SessionState) {
            return $this->attachHash(SessionPersistenceResult::stateless($state));
        }

        throw new DependencyFailureException([
            'operation' => $operation,
            'session_id' => $sessionId,
            'duration_ms' => $durationMs,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
        ]);
    }

    private function elapsedMs(StopwatchRunningInterface $timer): ?float
    {
        try {
            return BudgetDuration::elapsed($timer);
        } catch (\Throwable) {
            // Best-effort observation only after a confirmed mutation or
            // failure; never replace the already known operation outcome.
            return null;
        }
    }
}
