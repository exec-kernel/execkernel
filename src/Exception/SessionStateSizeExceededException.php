<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class SessionStateSizeExceededException extends SecurityException
{
    public function __construct(int $sizeBytes, int $maxBytes)
    {
        parent::__construct(
            ekCode: 'EK-SEC-POL-004',
            message: 'Session size exceeds the allowed limit.',
            context: [
                'size_bytes' => $sizeBytes,
                'max_bytes' => $maxBytes,
            ],
        );
    }
}
