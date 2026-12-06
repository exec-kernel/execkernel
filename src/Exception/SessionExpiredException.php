<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionExpiredException extends SessionException
{
    public function __construct(
        int $sessionStart,
        ?int $age,
        ?int $ttl,
        ?string $reason = null,
        ?int $idleAge = null,
        ?int $idleTtl = null,
        ?int $hardExpiration = null,
    )
    {
        parent::__construct(
            ekCode: 'EK-TIME-002',
            message: 'Session expired.',
            context: [
                'session_start' => $sessionStart,
                'session_age' => $age,
                'session_ttl' => $ttl,
                'reason' => $reason,
                'idle_age' => $idleAge,
                'idle_ttl' => $idleTtl,
                'hard_expiration' => $hardExpiration,
            ],
        );
    }
}
