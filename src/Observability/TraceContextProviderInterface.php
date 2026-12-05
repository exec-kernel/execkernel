<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Optional atomic capture of the active parent, without retaining vendor objects. */
interface TraceContextProviderInterface
{
    public function captureTraceContext():array;
}
