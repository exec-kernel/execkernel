<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

final class WebhookRetryPolicy
{
    public function __construct(
        public readonly int $maxAttempts,
        public readonly int $baseDelayMs,
        public readonly float $multiplier,
        public readonly int $maxDelayMs,
    ) {
        if ($this->maxAttempts < 1) {
            throw new \InvalidArgumentException('Retry policy requiere al menos un intento.');
        }

        if ($this->baseDelayMs < 0 || $this->maxDelayMs < 0) {
            throw new \InvalidArgumentException('Retry policy requiere delays no negativos.');
        }

        if (!is_finite($this->multiplier) || $this->multiplier < 1.0) {
            throw new \InvalidArgumentException('Retry policy requiere multiplicador >= 1.');
        }
    }

    public function delayForAttempt(int $attempt): int
    {
        if ($attempt < 1 || $this->baseDelayMs === 0) {
            return 0;
        }
        $cap=$this->maxDelayMs > 0 ? $this->maxDelayMs : PHP_INT_MAX;
        $delay=$this->baseDelayMs * ($this->multiplier ** ($attempt-1));
        // Clamp before the int cast, including floating-point overflow.
        if (!is_finite((float)$delay) || $delay >= $cap) {
            return $cap;
        }
        $rounded=round($delay);
        return $rounded >= $cap ? $cap : (int)$rounded;
    }
}
