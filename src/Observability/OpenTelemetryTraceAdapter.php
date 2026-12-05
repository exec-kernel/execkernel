<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\TracerInterface;
use ExecKernel\Observability\TraceLevel;

final class OpenTelemetryTraceAdapter implements TraceAdapterInterface, TraceContextProviderInterface
{
    /**
     * Create the adapter with a tracer and a minimum trace level.
     *
     * @param TracerInterface $tracer OpenTelemetry tracer implementation.
     * @param string $level Minimum trace level to emit.
     */
    private ObservationFailureReporter $failures;

    public function __construct(
        private readonly TracerInterface $tracer,
        private readonly string $level = TraceLevel::BASIC,
        ?callable $failureObserver=null,
    ) {
        $this->failures=new ObservationFailureReporter($failureObserver);
    }

    /**
     * Emit a trace event as an OpenTelemetry span.
     *
     * @param array<string, mixed> $trace
     */
    public function emit(array $trace): void
    {
        if ($this->failures->isReporting()) { return; }
        $span=null;
        try {
            $payload=ObservationData::fields(is_array($trace['payload'] ?? null)?$trace['payload']:[]);
            $trace=ObservationData::fields($trace);
            $eventName=$trace['event'] ?? 'execkernel.event';
            $spanName=$this->mapSpanName($eventName,$payload);
            $spanBuilder=$this->tracer->spanBuilder($spanName);
            $spanBuilder->setParent(OpenTelemetryParent::fromRecord($trace));
            $spanBuilder->setAttributes($this->buildAttributes($spanName,$eventName,$trace,$payload));
            // This is an export span, not a measurement of a historical
            // operation. Its start/end use the SDK clock; observed time is
            // an attribute, including for explicitly simulated timestamps.
            $span=$spanBuilder->startSpan();
            $this->enrichSpan($span,$eventName,$payload);
        } catch (\Throwable $failure) {
            $this->failures->report('otel_trace','emit',$failure);
            // Export is optional, including direct use of the adapter.
        } finally {
            if ($span!==null) {
                try { $span->end(); } catch (\Throwable $failure) { $this->failures->report('otel_trace','end',$failure); }
            }
        }
    }

    /**
     * Return the minimum trace level used for emission.
     */
    public function level(): string
    {
        return $this->level;
    }

    /**
     * Determine if the adapter should emit the given event.
     *
     * @param string $event Trace event name.
     */
    public function shouldEmit(string $event): bool
    {
        return TraceLevel::allows($this->level, $event);
    }

    public function captureTraceContext():array
    {
        $context=Span::getCurrent()->getContext();
        return $context->isValid()?TraceIdentity::fields([
            'trace_id'=>$context->getTraceId(),'span_id'=>$context->getSpanId(),
            'trace_flags'=>$context->getTraceFlags(),'trace_remote'=>$context->isRemote(),
        ]):[];
    }

    /**
     * Return the current trace identifier if available.
     */
    public function getCurrentTraceId(): ?string
    {
        $context = Span::getCurrent()->getContext();

        if ($context->isValid()) {
            return $context->getTraceId();
        }

        return null;
    }

    /**
     * Return the current span identifier if available.
     */
    public function getCurrentSpanId(): ?string
    {
        $context = Span::getCurrent()->getContext();

        if ($context->isValid()) {
            return $context->getSpanId();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $payload
     * @return array<string, bool|int|float|string>
     */
    private function buildAttributes(string $spanName, string $eventName, array $trace, array $payload): array
    {
        $attributes = [];
        $traceId = $trace['trace_id'] ?? null;

        $this->addAttribute($attributes, 'ek.graph.id', $payload['flow_id'] ?? null);
        $this->addAttribute($attributes, 'ek.session.id', $trace['session_id'] ?? null);
        foreach (['graph_code'=>'ek.graph.code','graph_version'=>'ek.graph.version','operation_id'=>'ek.operation.id',
            'observation_id'=>'ek.observation.id','event_phase'=>'ek.event.phase'] as $source=>$target) {
            $this->addAttribute($attributes,$target,$trace[$source] ?? null);
        }
        $this->addAttribute($attributes, 'ek.trace.id', $traceId);
        $this->addAttribute($attributes,'ek.span.id',$trace['span_id'] ?? null);
        $this->addAttribute($attributes,'ek.timestamp',$trace['timestamp'] ?? null);
        $this->addAttribute($attributes,'ek.observed_at',$trace['ts'] ?? null);
        $this->addAttribute($attributes, 'ek.node.id', $payload['node_id'] ?? null);
        $this->addAttribute($attributes, 'ek.edge.id', $payload['edge_id'] ?? null);

        if (isset($payload['from'])) {
            $this->addAttribute($attributes, 'ek.node.current', $payload['from']);
        }

        if (isset($payload['to'])) {
            $this->addAttribute($attributes, 'ek.node.next', $payload['to']);
        }

        if (isset($payload['next_node'])) {
            $this->addAttribute($attributes, 'ek.node.next', $payload['next_node']);
        }

        if (isset($payload['conditions_total'])) {
            $this->addAttribute($attributes, 'ek.conditions.total', $payload['conditions_total']);
        }

        if (isset($payload['conditions_blocked'])) {
            $this->addAttribute($attributes, 'ek.conditions.blocked', $payload['conditions_blocked']);
        }

        $isConditionEvent = in_array(strtolower($eventName), ['condition.evaluate', 'conditioncheck', 'conditionresult'], true);
        if ($isConditionEvent) {
            $ruleType = $payload['rule'] ?? null;
            $this->addAttribute($attributes, 'ek.rule.type', $ruleType);
            if (array_key_exists('result', $payload)) {
                $this->addAttribute($attributes, 'ek.rule.result', $payload['result']);
            }
            if ($this->isTimeRule($payload)) {
                $this->addAttribute($attributes, 'ek.rule.time_type', $ruleType);
            }
        }

        if ($spanName === 'navigator.transition') {
            $this->addAttribute($attributes, 'ek.transition.result', $payload['result'] ?? null);
            if (isset($payload['latency_ms'])) {
                $this->addAttribute($attributes, 'ek.transition.latency_ms', $payload['latency_ms']);
            }
        }

        if ($spanName === 'execkernel.load_graph') {
            $this->addAttribute($attributes, 'ek.graph.nodes', $payload['nodes'] ?? null);
            $this->addAttribute($attributes, 'ek.graph.edges', $payload['edges'] ?? null);
            $this->addAttribute($attributes, 'ek.graph.checksum', $payload['checksum'] ?? null);
            $this->addAttribute($attributes, 'ek.loader.type', $payload['loader'] ?? null);
        }

        if ($spanName === 'payload.build') {
            $this->addAttribute($attributes, 'ek.payload.type', $payload['payload_type'] ?? null);
            if (isset($payload['duration_ms'])) {
                $this->addAttribute($attributes, 'ek.payload.duration_ms', $payload['duration_ms']);
            }
        }

        $attributes = array_merge($attributes, $this->flattenPayload($payload));

        return $attributes;
    }

    /**
     * @param array<string, bool|int|float|string> $attributes
     */
    private function addAttribute(array &$attributes, string $key, mixed $value): void
    {
        if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            $attributes[$key] = $value;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, bool|int|float|string>
     */
    private function flattenPayload(array $payload): array
    {
        $attributes = [];

        foreach ($payload as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
                $attributes['ek.payload.' . $key] = $value;
                continue;
            }

            if (is_array($value)) {
                foreach ($value as $nestedKey => $nestedValue) {
                    if (is_bool($nestedValue) || is_int($nestedValue) || is_float($nestedValue) || is_string($nestedValue)) {
                        $attributes['ek.payload.' . $key . '.' . $nestedKey] = $nestedValue;
                    }
                }
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function enrichSpan(SpanInterface $span, string $eventName, array $payload): void
    {
        if ($payload !== []) {
            $span->addEvent($eventName,array_filter($payload,static fn($v)=>is_scalar($v)));
        } else {
            $span->addEvent($eventName);
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function mapSpanName(string $eventName, array $payload): string
    {
        $normalized = strtolower($eventName);

        return match ($normalized) {
            'engine.start', 'engine.started' => 'engine.start',
            'engine.choose', 'engine.transitioned' => 'engine.choose',
            'navigator.transition', 'edgeevaluation', 'edgeselected', 'nodeenter', 'statetransition', 'terminalreached', 'execkernel.navigate', 'execkernel.resolve_edge', 'execkernel.evaluate_conditions', 'execkernel.apply_time_rule' => 'navigator.transition',
            'condition.evaluate', 'conditioncheck', 'conditionresult' => 'condition.evaluate',
            'cyclebreaker.block', 'navigation.cycle.detected' => 'cyclebreaker.block',
            'payload.build' => 'payload.build',
            'engine.error', 'runtime.error_detected' => 'engine.error',
            'scheduler.tick', 'scheduler.dispatch_task' => $normalized,
            default => $eventName,
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function isTimeRule(array $payload): bool
    {
        $rule = $payload['rule'] ?? null;
        if (!is_string($rule)) {
            return false;
        }

        return in_array($rule, [
            'time_window',
            'session_age',
            'date_equals',
            'date_before',
            'date_after',
            'date_range',
            'absolute',
            'time_range',
            'time',
            'cron',
            'weekday',
        ], true);
    }

}
