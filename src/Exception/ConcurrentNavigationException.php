<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ConcurrentNavigationException extends ConcurrencyException
{
    public function __construct(
        string $sessionId,
        ?int $edgeId = null,
    ) {
        $context = ['session_id' => $sessionId];

        if ($edgeId !== null) {
            $context['edge_id'] = $edgeId;
        }

        parent::__construct(
            ekCode: 'EK-RACE-001',
            message: 'Doble navegación concurrente detectada.',
            context: $context,
            httpStatus: 409,
        );
    }
}
