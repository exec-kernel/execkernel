<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionNotFoundException extends SessionException
{
    public function __construct(string $sessionId)
    {
        parent::__construct(
            ekCode: 'EK-SESSION-001',
            message: 'Sesión no encontrada.',
            context: ['session_id' => $sessionId],
            httpStatus: 404,
        );
    }
}
