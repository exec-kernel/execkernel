<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Optional, data-minimal reporting of failed observation delivery. */
final class ObservationFailureReporter
{
    private ?\Closure $observer;
    private bool $reporting=false;

    public function __construct(?callable $observer=null)
    {
        $this->observer=$observer===null?null:\Closure::fromCallable($observer);
    }

    public function isReporting():bool { return $this->reporting; }

    public function report(string $channel,string $stage,\Throwable $failure):void
    {
        if ($this->observer===null || $this->reporting) { return; }
        $this->reporting=true;
        try {
            ($this->observer)(['channel'=>$channel,'stage'=>$stage,'exception'=>$failure::class]);
        } catch (\Throwable) {
            // Failure reporting must not itself require another observation.
        } finally {
            $this->reporting=false;
        }
    }
}
