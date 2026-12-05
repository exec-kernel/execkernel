<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

final class OpenTelemetryParent
{
    public static function fromRecord(array $record):ContextInterface
    {
        $identity=TraceIdentity::fields($record);
        if (!isset($identity['trace_id'],$identity['span_id'])) {
            return Context::getRoot();
        }
        // Never use the ambient span at delivery time. Rebuild only the
        // captured trace context, deliberately excluding baggage/tracestate.
        $flags=$identity['trace_flags'] ?? TraceFlags::DEFAULT;
        $parent=($identity['trace_remote'] ?? false)
            ? SpanContext::createFromRemoteParent($identity['trace_id'],$identity['span_id'],$flags)
            : SpanContext::create($identity['trace_id'],$identity['span_id'],$flags);
        return Span::wrap($parent)->storeInContext(Context::getRoot());
    }
}
