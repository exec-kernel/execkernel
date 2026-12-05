<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class ErrorTelemetryEventBuilder
{
    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function build(
        string $ekCode,
        string $message,
        array $context = [],
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
        ?string $traceId = null,
        ?string $spanId = null,
        ?TraceAdapterInterface $traceAdapter = null,
    ): array {
        $event = [
            'event_type' => 'execkernel.error',
            'error_code' => $ekCode,
            'severity' => ErrorTelemetrySeverityMapper::resolve($ekCode),
            'message' => 'ExecKernel error',
        ];

        if ($flowId !== null) {
            $event['flow_id'] = $flowId;
        }

        if ($sessionId !== null && $sessionId !== '') {
            $event['session_id'] = $sessionId;
        }

        $edgeId = self::extractInt($context, ['edge_id', 'edgeId']);
        if ($edgeId !== null) {
            $event['edge_id'] = $edgeId;
        }

        $nodeId = self::extractInt($context, ['node_id', 'nodeId']);
        if ($nodeId !== null) {
            $event['node_id'] = $nodeId;
        }

        $safeContext=[];
        if ($context !== []) {
            $safeContext=ErrorTelemetrySanitizer::sanitizeContext($context);
            if ($safeContext!==[]) { $event['context']=$safeContext; }
        }

        $resolvedTimestamp = $timestamp ?? time();
        $event['timestamp'] = $resolvedTimestamp;

        // Exception context is not a trusted source of a trace parent.
        $identity=$traceId!==null || $spanId!==null
            ? TraceIdentity::fields(['trace_id'=>$traceId,'span_id'=>$spanId])
            : TraceIdentity::capture(SafeTraceAdapter::wrap($traceAdapter));
        $event=TraceIdentity::apply($event,$identity);
        foreach (['graph_code','graph_version','operation_id'] as $key) {
            if (isset($safeContext[$key])) { $event[$key]=$safeContext[$key]; }
        }

        return ErrorTelemetrySanitizer::sanitizeEvent($event);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<int, string> $keys
     */
    private static function extractInt(array $context, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $context)) {
                continue;
            }

            $value = $context[$key];
            if (is_int($value)) {
                return $value;
            }

        }

        return null;
    }

}
