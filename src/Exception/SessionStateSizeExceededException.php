<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionStateSizeExceededException extends SecurityException
{
    public function __construct(int $sizeBytes, int $maxBytes)
    {
        parent::__construct(
            ekCode: 'EK-SEC-POL-004',
            message: 'El tamaño de la sesión supera el límite permitido.',
            context: [
                'size_bytes' => $sizeBytes,
                'max_bytes' => $maxBytes,
            ],
        );
    }
}
