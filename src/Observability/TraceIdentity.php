<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Only actual, valid W3C identifiers; operation IDs are a separate correlation. */
final class TraceIdentity
{
    public static function fields(array $data):array
    {
        $trace=$data['trace_id'] ?? null;
        if (!is_string($trace) || preg_match('/^[0-9a-f]{32}$/D',$trace)!==1 || $trace===str_repeat('0',32)) {
            return [];
        }
        $out=['trace_id'=>$trace];
        $span=$data['span_id'] ?? null;
        if (is_string($span) && preg_match('/^[0-9a-f]{16}$/D',$span)===1 && $span!==str_repeat('0',16)) {
            $out['span_id']=$span;
            if (is_int($data['trace_flags'] ?? null) && $data['trace_flags']>=0 && $data['trace_flags']<=255) {
                $out['trace_flags']=$data['trace_flags'];
            }
            if (is_bool($data['trace_remote'] ?? null)) {
                $out['trace_remote']=$data['trace_remote'];
            }
        }
        return $out;
    }

    public static function capture(?TraceAdapterInterface $adapter):array
    {
        if ($adapter===null || $adapter instanceof NullTraceEmitter) { return []; }
        try {
            if ($adapter instanceof TraceContextProviderInterface) {
                return self::fields($adapter->captureTraceContext());
            }
            return self::fields([
                'trace_id'=>$adapter->getCurrentTraceId(),
                'span_id'=>$adapter->getCurrentSpanId(),
            ]);
        } catch (\Throwable) {
            return [];
        }
    }

    public static function apply(array $data,array $identity):array
    {
        unset($data['trace_id'],$data['span_id'],$data['traceId'],$data['spanId'],$data['trace_flags'],$data['trace_remote']);
        return $data+self::fields($identity);
    }
}
