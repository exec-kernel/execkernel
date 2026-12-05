<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class WebhookCircuitBreaker
{
    /** @var array<string,WebhookCircuitBreakerState> */
    private array $states=[];

    public function __construct(private readonly WebhookCircuitBreakerConfig $config,private readonly WebhookClockInterface $clock) {}

    /** True for a half-open trial, which must finish before another trial. */
    public function allowRequest(string $key): bool
    {
        $state=$this->stateFor($key);
        if ($state->status===WebhookCircuitBreakerState::STATUS_OPEN) {
            if ($state->openedAtMs===null || $this->clock->nowMs()-$state->openedAtMs<$this->config->recoveryTimeoutMs) {
                throw new WebhookCircuitOpenException('Webhook circuit is open.');
            }
            $state->status=WebhookCircuitBreakerState::STATUS_HALF_OPEN;
            $state->successes=0;
            $state->failures=0;
        }
        if ($state->status===WebhookCircuitBreakerState::STATUS_HALF_OPEN) {
            if ($state->inFlight) {
                throw new WebhookCircuitOpenException('Webhook recovery trial already in progress.');
            }
            $state->inFlight=true;
            return true;
        }
        return false;
    }

    public function recordSuccess(string $key): void
    {
        $state=$this->stateFor($key);
        $state->inFlight=false;
        if ($state->status===WebhookCircuitBreakerState::STATUS_HALF_OPEN) {
            if (++$state->successes >= $this->config->successThreshold) {
                $this->states[$key]=new WebhookCircuitBreakerState();
            }
            return;
        }
        $state->failures=0;
    }

    public function recordFailure(string $key): void
    {
        $state=$this->stateFor($key);
        $state->inFlight=false;
        ++$state->failures;
        if ($state->status===WebhookCircuitBreakerState::STATUS_HALF_OPEN
            || $state->failures >= $this->config->failureThreshold) {
            $state->status=WebhookCircuitBreakerState::STATUS_OPEN;
            $state->openedAtMs=$this->clock->nowMs();
            $state->successes=0;
        }
    }

    private function stateFor(string $key): WebhookCircuitBreakerState
    {
        return $this->states[$key] ??= new WebhookCircuitBreakerState();
    }
}

final class WebhookCircuitBreakerState
{
    public const STATUS_CLOSED='closed';
    public const STATUS_OPEN='open';
    public const STATUS_HALF_OPEN='half_open';
    public string $status=self::STATUS_CLOSED;
    public int $failures=0;
    public int $successes=0;
    public ?int $openedAtMs=null;
    public bool $inFlight=false;
}
