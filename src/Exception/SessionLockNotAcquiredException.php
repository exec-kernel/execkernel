<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionLockNotAcquiredException extends ConcurrencyException
{
    public function __construct(
        string $sessionId,
        ?string $lockKey = null,
        ?int $ttlSeconds = null,
    ) {
        $context = ['session_id' => $sessionId];

        if ($lockKey !== null) {
            $context['lock_key'] = $lockKey;
        }

        if ($ttlSeconds !== null) {
            $context['ttl_seconds'] = $ttlSeconds;
        }

        parent::__construct(
            ekCode: 'EK-LOCK-001',
            message: 'No se pudo adquirir lock de sesión.',
            context: $context,
            httpStatus: 409,
        );
    }
}
