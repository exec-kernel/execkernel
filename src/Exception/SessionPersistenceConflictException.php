<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionPersistenceConflictException extends ConcurrencyException
{
    public function __construct(
        string $sessionId,
        ?string $expectedHash = null,
        ?string $actualHash = null,
    ) {
        $context = ['session_id' => $sessionId];

        if ($expectedHash !== null) {
            $context['expected_hash'] = $expectedHash;
        }

        if ($actualHash !== null) {
            $context['actual_hash'] = $actualHash;
        }

        parent::__construct(
            ekCode: 'EK-STATE-007',
            message: 'Conflicto al persistir SessionState.',
            context: $context,
            httpStatus: 409,
        );
    }
}
