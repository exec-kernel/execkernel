<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use ExecKernel\Exception\RuleCircuitOpenException;

final class RuleCircuitBreaker
{
    /**
     * @var array<string, RuleCircuitBreakerState>
     */
    private array $states = [];

    public function __construct(private readonly RuleCircuitBreakerConfig $config)
    {
    }

    /**
     * Read-only check: a view never allocates state or moves an open
     * circuit into half-open. Only an actual evaluation claims that trial.
     * @param array<string, mixed> $context
     */
    public function violation(string $key, int $nowMs, array $context = []): ?RuleCircuitOpenException
    {
        $state = $this->states[$key] ?? null;
        if ($state === null || $state->status !== RuleCircuitBreakerState::STATUS_OPEN) {
            return null;
        }

        if ($state->openedAtMs === null) {
            return new RuleCircuitOpenException('Circuit breaker abierto sin timestamp.', [
                'rule_key' => $key,
                ...$context,
            ]);
        }

        $elapsed = $nowMs - $state->openedAtMs;
        if ($elapsed < $this->config->windowMs) {
            return new RuleCircuitOpenException('Circuit breaker abierto para reglas.', [
                'rule_key' => $key,
                'remaining_ms' => $this->config->windowMs - $elapsed,
                ...$context,
            ]);
        }

        return null;
    }

    /** @param array<string, mixed> $context */
    public function assertAllows(string $key, int $nowMs, array $context = []): void
    {
        $violation = $this->violation($key, $nowMs, $context);
        if ($violation !== null) {
            throw $violation;
        }

        $state = $this->stateFor($key);
        if ($state->status === RuleCircuitBreakerState::STATUS_OPEN) {
            $state->status = RuleCircuitBreakerState::STATUS_HALF_OPEN;
            $state->failures = [];
            $state->openedAtMs = null;
        }
    }

    public function recordSuccess(string $key): void
    {
        $state = $this->stateFor($key);

        if ($state->status === RuleCircuitBreakerState::STATUS_HALF_OPEN) {
            $this->resetState($state);
            return;
        }

        if ($state->status === RuleCircuitBreakerState::STATUS_CLOSED) {
            $state->failures = [];
        }
    }

    public function recordFailure(string $key, int $nowMs): void
    {
        $state = $this->stateFor($key);

        if ($state->status === RuleCircuitBreakerState::STATUS_HALF_OPEN) {
            $this->openCircuit($state, $nowMs);
            return;
        }

        $this->pruneFailures($state, $nowMs);
        $state->failures[] = $nowMs;

        if (count($state->failures) >= $this->config->failureThreshold) {
            $this->openCircuit($state, $nowMs);
        }
    }

    private function stateFor(string $key): RuleCircuitBreakerState
    {
        if (!isset($this->states[$key])) {
            $this->states[$key] = new RuleCircuitBreakerState();
        }

        return $this->states[$key];
    }

    private function pruneFailures(RuleCircuitBreakerState $state, int $nowMs): void
    {
        $cutoff = $nowMs - $this->config->windowMs;
        $state->failures = array_values(array_filter(
            $state->failures,
            static fn (int $timestamp): bool => $timestamp >= $cutoff,
        ));
    }

    private function openCircuit(RuleCircuitBreakerState $state, int $nowMs): void
    {
        $state->status = RuleCircuitBreakerState::STATUS_OPEN;
        $state->openedAtMs = $nowMs;
        $state->failures = [];
    }

    private function resetState(RuleCircuitBreakerState $state): void
    {
        $state->status = RuleCircuitBreakerState::STATUS_CLOSED;
        $state->openedAtMs = null;
        $state->failures = [];
    }
}

final class RuleCircuitBreakerState
{
    public const STATUS_CLOSED = 'closed';
    public const STATUS_OPEN = 'open';
    public const STATUS_HALF_OPEN = 'half_open';

    public string $status = self::STATUS_CLOSED;
    public ?int $openedAtMs = null;

    /**
     * @var list<int>
     */
    public array $failures = [];
}
