<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Exception\PayloadTooLargeException;

final class PayloadBudgetValidator
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function assertWithinBudget(array $payload, int $nodeId): void
    {
        $type = $payload['type'] ?? 'node';
        $maxBytes = $type === 'terminal'
            ? PerformanceBudget::TERMINAL_PAYLOAD_MAX_BYTES
            : PerformanceBudget::NODE_PAYLOAD_MAX_BYTES;

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $sizeBytes = strlen($encoded);

        if ($sizeBytes > $maxBytes) {
            throw new PayloadTooLargeException((string) $type, $sizeBytes, $maxBytes, $nodeId);
        }
    }
}
