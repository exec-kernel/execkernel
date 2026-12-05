<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Scheduler;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\SchedulerEvent;

final class SchedulerDispatcher implements SchedulerEventPublisherInterface
{
    private const LIFECYCLE_PREFIX = 'SCHED.LIFECYCLE.';
    private const TASK_PREFIX = 'SCHED.TASK.';
    private const ERROR_PREFIX = 'SCHED.ERROR.';
    private const BACKPRESSURE_PREFIX = 'SCHED.BACKPRESSURE.';
    private const THROTTLING_PREFIX = 'SCHED.THROTTLING.';

    public function __construct(private readonly FlowEventsDispatcher $dispatcher)
    {
    }

    public function publishLifecycleEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        $this->assertPrefixedEvent($event, self::LIFECYCLE_PREFIX, 'lifecycle');

        $this->dispatcher->dispatchSchedulerEvent($event, $flowId, $sessionId, $timestamp);
    }

    public function publishTaskEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        $this->assertPrefixedEvent($event, self::TASK_PREFIX, 'task');

        $this->dispatcher->dispatchSchedulerEvent($event, $flowId, $sessionId, $timestamp);
    }

    public function publishErrorEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        $this->assertPrefixedEvent($event, self::ERROR_PREFIX, 'error');

        $this->dispatcher->dispatchSchedulerEvent($event, $flowId, $sessionId, $timestamp);
    }

    public function publishTemporalEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void
    {
        if (!str_starts_with($event->eventType,'SCHED.TIME.') && $event->eventType!=='SCHED.CRON.TRIGGER_FIRED') {
            throw new \InvalidArgumentException('Scheduler event is not temporal.');
        }
        $this->dispatcher->dispatchSchedulerEvent($event,$flowId,$sessionId,$timestamp);
    }

    public function publishBackpressureEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        if (!str_starts_with($event->eventType, self::BACKPRESSURE_PREFIX)
            && !str_starts_with($event->eventType, self::THROTTLING_PREFIX)) {
            throw new \InvalidArgumentException(sprintf(
                'Scheduler event type "%s" is not backpressure/throttling.',
                $event->eventType
            ));
        }

        $this->dispatcher->dispatchSchedulerEvent($event, $flowId, $sessionId, $timestamp);
    }

    private function assertPrefixedEvent(SchedulerEvent $event, string $prefix, string $label): void
    {
        if (!str_starts_with($event->eventType, $prefix)) {
            throw new \InvalidArgumentException(sprintf(
                'Scheduler event type "%s" is not %s.',
                $event->eventType,
                $label
            ));
        }
    }
}
