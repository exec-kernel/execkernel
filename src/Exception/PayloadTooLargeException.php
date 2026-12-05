<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class PayloadTooLargeException extends PerformanceException
{
    public function __construct(
        string $payloadType,
        int $sizeBytes,
        int $maxBytes,
        int $nodeId,
    ) {
        parent::__construct(
            ekCode: 'EK-PERF-003',
            message: 'Payload excede el tamaño permitido.',
            context: [
                'payload_type' => $payloadType,
                'size_bytes' => $sizeBytes,
                'max_bytes' => $maxBytes,
                'node_id' => $nodeId,
            ],
        );
    }
}
