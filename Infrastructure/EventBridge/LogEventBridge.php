<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\EventBridge;

use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernelEvent;

final class LogEventBridge implements EventBridgeInterface
{
    public function publish(ExecKernelEvent $event): void
    {
        $payload = \ExecKernel\Observability\ObservationData::fields([
            'timestamp' => $event->timestamp,
            'session_id' => $event->sessionId,
            'graph_code' => $event->graphCode,
            'flow_id' => $event->flowId,
            'operation_id' => $event->operationId,
            'event_id' => $event->eventId,
            'event_phase' => $event->phase,
            'event_sequence' => $event->sequence,
        ])+[
            'type'=>$event->type->value,
            'data'=>\ExecKernel\Observability\ObservationData::fields($event->data),
        ];

        error_log(json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
