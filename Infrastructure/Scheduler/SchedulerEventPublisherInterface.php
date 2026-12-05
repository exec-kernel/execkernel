<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Scheduler;

use ExecKernel\Domain\Engine\SchedulerEvent;

interface SchedulerEventPublisherInterface
{
    public function publishLifecycleEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;

    public function publishTaskEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;

    public function publishErrorEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;

    public function publishTemporalEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;

    public function publishBackpressureEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void;
}
