<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernelEvent;
use ExecKernel\Domain\Engine\ExecKernelEventType;

final class SDKEventBridgeEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * Create the emitter with an SDK event bridge.
     *
     * @param EventBridgeInterface $eventBridge Bridge used to publish SDK events.
     */
    private ObservationFailureReporter $failures;

    public function __construct(private readonly EventBridgeInterface $eventBridge,?callable $failureObserver=null)
    {
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    /**
     * Emit the error telemetry event via the SDK event bridge.
     *
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        if ($this->failures->isReporting()) { return; }
        try {
            $sanitized = ErrorTelemetrySanitizer::sanitizeEvent($event);
            $timestamp = $this->resolveTimestamp($sanitized);
            $sessionId = isset($sanitized['session_id']) ? (string) $sanitized['session_id'] : '';

            $payload = [
                'error_code' => $sanitized['error_code'],
                'message' => $sanitized['message'] ?? '',
                'severity' => $sanitized['severity'] ?? 'BLOCKER',
            ];

            foreach (['flow_id', 'node_id', 'edge_id', 'trace_id', 'span_id','graph_code','graph_version','operation_id','operation_kind','observation_id','event_phase','observation_sequence'] as $key) {
                if (isset($sanitized[$key])) {
                    $payload[$key] = $sanitized[$key];
                }
            }

            if (isset($sanitized['context']) && is_array($sanitized['context'])) {
                $payload['context'] = $sanitized['context'];
            }

            $flowEvent = new ExecKernelEvent(
                ExecKernelEventType::ENGINE_ERROR,
                $payload,
                $timestamp,
                $sessionId,
                graphCode:$sanitized['graph_code'] ?? null,
                flowId:$sanitized['flow_id'] ?? null,
                operationId:$sanitized['operation_id'] ?? null,
                eventId:$sanitized['observation_id'] ?? null,
                phase:$sanitized['event_phase'] ?? null,
                sequence:$sanitized['observation_sequence'] ?? null,
            );

            $this->eventBridge->publish($flowEvent);
        } catch (\Throwable $failure) {
            $this->failures->report('bridge_error','emit',$failure);
            // SDK notifications must not stop engine execution.
        }
    }

    private function resolveTimestamp(array $event): int
    {
        return ObservationData::errorTimestamp($event['timestamp'] ?? null) ?? time();
    }
}
