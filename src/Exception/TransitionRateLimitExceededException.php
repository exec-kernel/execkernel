<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class TransitionRateLimitExceededException extends SecurityException
{
    public function __construct(int $maxTransitions, int $windowSeconds, int $lastTransitionAt, int $timestamp)
    {
        parent::__construct(
            ekCode: 'EK-SEC-POL-003',
            message: 'Se excedió el límite de transiciones permitido.',
            context: [
                'max_transitions' => $maxTransitions,
                'window_seconds' => $windowSeconds,
                'last_transition_at' => $lastTransitionAt,
                'timestamp' => $timestamp,
            ],
            httpStatus: 429,
        );
    }
}
