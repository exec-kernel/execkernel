<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;

final class OpenTelemetryErrorEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * Create the emitter with an OpenTelemetry tracer.
     *
     * @param TracerInterface $tracer Tracer used to create spans.
     */
    private ObservationFailureReporter $failures;

    public function __construct(private readonly TracerInterface $tracer,?callable $failureObserver=null)
    {
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    /**
     * Emit error telemetry as a span event.
     *
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        if ($this->failures->isReporting()) { return; }
        $span=null;
        try {
            $sanitized = ErrorTelemetrySanitizer::sanitizeEvent($event);
            $attributes = $this->buildAttributes($sanitized);

            $spanBuilder = $this->tracer->spanBuilder('execkernel.error');
            $spanBuilder->setParent(OpenTelemetryParent::fromRecord($sanitized));
            $spanBuilder->setAttributes($attributes);

            $span = $spanBuilder->startSpan();
            $span->setStatus($this->resolveStatusCode($sanitized['severity'] ?? 'BLOCKER'));
            $span->addEvent('execkernel.error', $this->buildEventPayload($sanitized));
        } catch (\Throwable $failure) {
            $this->failures->report('otel_error','emit',$failure);
            // Telemetry must not affect execution.
        } finally {
            if ($span!==null) { try { $span->end(); } catch (\Throwable $failure) { $this->failures->report('otel_error','end',$failure); } }
        }
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, bool|int|float|string>
     */
    private function buildAttributes(array $event): array
    {
        $attributes = [
            'ek.error.code' => $event['error_code'],
            'ek.error.severity' => $event['severity'] ?? 'BLOCKER',
            'ek.error.otel_severity' => $this->mapToOtelSeverity($event['severity'] ?? 'BLOCKER'),
        ];

        foreach ([
            'flow_id' => 'ek.flow.id',
            'node_id' => 'ek.node.id',
            'edge_id' => 'ek.edge.id',
            'session_id' => 'ek.session.id',
            'trace_id' => 'ek.trace.id',
            'span_id' => 'ek.span.id',
            'graph_code'=>'ek.graph.code','graph_version'=>'ek.graph.version',
            'operation_id'=>'ek.operation.id','observation_id'=>'ek.observation.id','event_phase'=>'ek.event.phase',
        ] as $source => $target) {
            if (isset($event[$source])) {
                $attributes[$target] = (string) $event[$source];
            }
        }

        if (isset($event['timestamp']) && is_int($event['timestamp'])) {
            $attributes['ek.timestamp'] = $event['timestamp'];
        }

        $context = $event['context'] ?? [];
        if (is_array($context)) {
            foreach (ErrorTelemetrySanitizer::sanitizeContext($context) as $key => $value) {
                if (is_scalar($value)) {
                    $attributes['ek.context.' . $key] = $value;
                    continue;
                }

                if (is_array($value)) {
                    foreach ($value as $nestedKey => $nestedValue) {
                        if (is_scalar($nestedValue)) {
                            $attributes['ek.context.' . $key . '.' . $nestedKey] = $nestedValue;
                        }
                    }
                }
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function buildEventPayload(array $event): array
    {
        $payload = [
            'message' => $event['message'] ?? '',
            'error_code' => $event['error_code'],
        ];

        foreach (['flow_id', 'node_id', 'edge_id', 'session_id', 'trace_id', 'span_id','graph_code','graph_version','operation_id','operation_kind','observation_id','event_phase','observation_sequence'] as $key) {
            if (isset($event[$key])) {
                $payload[$key] = $event[$key];
            }
        }

        if (isset($event['context']) && is_array($event['context'])) {
            foreach (ErrorTelemetrySanitizer::sanitizeContext($event['context']) as $key=>$value) {
                if (is_scalar($value)) { $payload['context.'.$key]=$value; }
            }
        }

        return $payload;
    }

    private function resolveStatusCode(string $severity): string
    {
        return match ($severity) {
            'FATAL', 'BLOCKER', 'RULE_FAILURE' => StatusCode::STATUS_ERROR,
            default => StatusCode::STATUS_UNSET,
        };
    }

    private function mapToOtelSeverity(string $severity): string
    {
        return match ($severity) {
            'FATAL' => 'Fatal',
            'BLOCKER' => 'Error',
            'RULE_FAILURE', 'WARNING' => 'Warn',
            'INFO' => 'Info',
            default => 'Error',
        };
    }
}
