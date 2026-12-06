<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionPersistenceTimeoutException extends SessionException
{
    public function __construct(
        string $operation,
        float $durationMs,
        float $maxMs,
        ?string $sessionId = null,
    ) {
        parent::__construct(
            ekCode: 'EK-PERSIST-003',
            message: 'Session persistence exceeded the time limit.',
            context: [
                'operation' => $operation,
                'duration_ms' => $durationMs,
                'max_ms' => $maxMs,
                'session_id' => $sessionId,
            ],
        );
    }
}
