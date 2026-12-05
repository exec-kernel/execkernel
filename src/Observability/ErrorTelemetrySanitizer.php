<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class ErrorTelemetrySanitizer
{
    public static function sanitizeEvent(array $event): array
    {
        $data=ObservationData::fields($event);
        $data['event_type']='execkernel.error';
        $data['error_code']=ObservationData::errorCode($event['error_code'] ?? null);
        $data['message']='ExecKernel error';
        $data['severity']=ErrorTelemetrySeverityMapper::normalize($event['severity'] ?? null)
            ?? ErrorTelemetrySeverityMapper::resolve($data['error_code']);
        unset($data['timestamp']);
        $timestamp=ObservationData::errorTimestamp($event['timestamp'] ?? null);
        if ($timestamp!==null) { $data['timestamp']=$timestamp; }
        $data=TraceIdentity::apply($data,$event);
        $context=self::sanitizeContext(is_array($event['context'] ?? null)?$event['context']:[]);
        if ($context!==[]) { $data['context']=$context; }
        return $data;
    }

    public static function sanitizeContext(array $context): array
    {
        return TraceIdentity::apply(ObservationData::fields($context),[]);
    }

}
