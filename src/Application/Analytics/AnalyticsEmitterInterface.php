<?php

declare(strict_types=1);

namespace ExecKernel\Application\Analytics;

/**
 * Emits Flow Analytics Events to external integrations.
 */
interface AnalyticsEmitterInterface
{
    /**
     * Emits an analytics event to the configured sink.
     */
    public function emit(FlowAnalyticsEvent $event): void;
}
