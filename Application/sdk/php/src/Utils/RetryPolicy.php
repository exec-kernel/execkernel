<?php

declare(strict_types=1);

namespace ExecKernel\Utils;

final class RetryPolicy
{
    public function __construct(
        private readonly int $retries = 0,
        private readonly int $backoffMs = 0,
    ) {
        if ($retries<0||$backoffMs<0||$backoffMs>intdiv(PHP_INT_MAX,1000)) {
            throw new \InvalidArgumentException('Invalid retry policy.');
        }
    }

    public static function noRetries(): self
    {
        return new self();
    }

    public function retries(): int
    {
        return $this->retries;
    }

    public function backoffMs(): int
    {
        return $this->backoffMs;
    }

    public function shouldRetry(int $attempt, ?\Throwable $exception = null, bool $readOnly = false): bool
    {
        if (!$readOnly||$attempt<0||$attempt>=$this->retries) return false;
        if (!$exception instanceof \ExecKernel\Exceptions\ExecKernelConnectionException
            && !$exception instanceof \ExecKernel\Exceptions\ExecKernelTimeoutException) return false;
        return ($exception->details()['retryable_transport']??true)===true;
    }

    public function wait(): void
    {
        if ($this->backoffMs > 0) {
            usleep($this->backoffMs * 1000);
        }
    }
}
