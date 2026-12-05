<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

class ContextKeyMissingException extends SessionException
{
    public function __construct(string $key)
    {
        parent::__construct(
            ekCode: 'EK-SESSION-003',
            message: 'Clave de contexto no disponible.',
            context: ['key' => $key],
        );
    }
}
