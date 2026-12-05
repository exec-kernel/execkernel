<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class SchedulerDispatcherTest extends TestCase
{
    public function testLifecycleEventsAreDispatchedWithExpectedPayload(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $scheduler = new SchedulerDispatcher($dispatcher);
        $dispatcher->startCapture();

        $start = SchedulerEvent::lifecycleStart('evt-start', '2025-01-01T10:00:00Z', 'sched-1', '1.0.0');
        $stop = SchedulerEvent::lifecycleStop('evt-stop', '2025-01-01T12:00:00Z', 'sched-1', 'graceful_shutdown');
        $restart = SchedulerEvent::lifecycleRestart('evt-restart', '2025-01-01T13:00:00Z', 'sched-1', 'manual');
        $heartbeat = SchedulerEvent::lifecycleHeartbeat('evt-heartbeat', '2025-01-01T14:00:00Z', 'sched-1', 3600, 128);

        $scheduler->publishLifecycleEvent($start);
        $scheduler->publishLifecycleEvent($stop);
        $scheduler->publishLifecycleEvent($restart);
        $scheduler->publishLifecycleEvent($heartbeat);

        $captured = $this->filterSchedulerEvents($dispatcher->stopCapture());

        self::assertCount(4, $captured);
        $this->assertCapturedEvent($captured[0], $start);
        $this->assertCapturedEvent($captured[1], $stop);
        $this->assertCapturedEvent($captured[2], $restart);
        $this->assertCapturedEvent($captured[3], $heartbeat);
    }

    public function testTaskEventsAreDispatchedWithExpectedPayload(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $scheduler = new SchedulerDispatcher($dispatcher);
        $dispatcher->startCapture();

        $enqueued = SchedulerEvent::taskEnqueued(
            'evt-enqueued',
            '2025-01-02T08:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'flow-1',
            12,
            34,
            '2025-01-02T09:00:00Z',
            'notify_user'
        );
        $dispatched = SchedulerEvent::taskDispatched(
            'evt-dispatched',
            '2025-01-02T09:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'flow-1',
            12,
            34
        );
        $completed = SchedulerEvent::taskCompleted(
            'evt-completed',
            '2025-01-02T09:02:00Z',
            'sched-1',
            'task-1',
            120,
            'ok'
        );
        $retried = SchedulerEvent::taskRetried(
            'evt-retried',
            '2025-01-02T09:03:00Z',
            'sched-1',
            'task-1',
            2,
            5,
            'temporary_network_error'
        );
        $timeout = SchedulerEvent::taskTimeout(
            'evt-timeout',
            '2025-01-02T09:04:00Z',
            'sched-1',
            'task-1',
            5000
        );
        $dropped = SchedulerEvent::taskDropped(
            'evt-dropped',
            '2025-01-02T09:05:00Z',
            'sched-1',
            'task-1',
            'ttl_exceeded'
        );

        $scheduler->publishTaskEvent($enqueued);
        $scheduler->publishTaskEvent($dispatched);
        $scheduler->publishTaskEvent($completed);
        $scheduler->publishTaskEvent($retried);
        $scheduler->publishTaskEvent($timeout);
        $scheduler->publishTaskEvent($dropped);

        $captured = $this->filterSchedulerEvents($dispatcher->stopCapture());

        self::assertCount(6, $captured);
        $this->assertCapturedEvent($captured[0], $enqueued);
        $this->assertCapturedEvent($captured[1], $dispatched);
        $this->assertCapturedEvent($captured[2], $completed);
        $this->assertCapturedEvent($captured[3], $retried);
        $this->assertCapturedEvent($captured[4], $timeout);
        $this->assertCapturedEvent($captured[5], $dropped);
    }

    public function testBackpressureAndThrottlingEventsAreDispatchedWithExpectedPayload(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $scheduler = new SchedulerDispatcher($dispatcher);
        $dispatcher->startCapture();

        $applied = SchedulerEvent::backpressureApplied(
            'evt-backpressure-applied',
            '2025-01-03T10:00:00Z',
            'sched-1',
            'queue_depth',
            10000,
            8000,
            'delay_new_tasks'
        );
        $released = SchedulerEvent::backpressureReleased(
            'evt-backpressure-released',
            '2025-01-03T10:05:00Z',
            'sched-1',
            120
        );
        $throttling = SchedulerEvent::throttlingApplied(
            'evt-throttling-applied',
            '2025-01-03T10:06:00Z',
            'sched-1',
            'flow_limit',
            100
        );

        $scheduler->publishBackpressureEvent($applied);
        $scheduler->publishBackpressureEvent($released);
        $scheduler->publishBackpressureEvent($throttling);

        $captured = $dispatcher->stopCapture();

        self::assertCount(3, $captured);
        $this->assertCapturedEvent($captured[0], $applied);
        $this->assertCapturedEvent($captured[1], $released);
        $this->assertCapturedEvent($captured[2], $throttling);
    }

    public function testErrorEventsAreDispatchedWithExpectedPayload(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $scheduler = new SchedulerDispatcher($dispatcher);
        $dispatcher->startCapture();

        $taskFailed = SchedulerEvent::errorTaskFailed(
            'evt-error-task-failed',
            '2025-01-04T10:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'SCHED-TASK-ERR-001',
            'HTTP 500 calling notification service',
            3,
            3
        );
        $internal = SchedulerEvent::errorInternal(
            'evt-error-internal',
            '2025-01-04T10:05:00Z',
            'sched-1',
            ['exception' => 'RuntimeException']
        );
        $backendUnavailable = SchedulerEvent::errorBackendUnavailable(
            'evt-error-backend',
            '2025-01-04T10:10:00Z',
            'sched-1',
            ['service' => 'redis']
        );

        $scheduler->publishErrorEvent($taskFailed);
        $scheduler->publishErrorEvent($internal);
        $scheduler->publishErrorEvent($backendUnavailable);

        $captured = $this->filterSchedulerEvents($dispatcher->stopCapture());

        self::assertCount(3, $captured);
        $this->assertCapturedEvent($captured[0], $taskFailed);
        $this->assertCapturedEvent($captured[1], $internal);
        $this->assertCapturedEvent($captured[2], $backendUnavailable);
    }

    public function testErrorEventsRejectNonErrorPrefix(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $scheduler = new SchedulerDispatcher($dispatcher);

        $event = SchedulerEvent::taskDispatched(
            'evt-dispatched',
            '2025-01-05T09:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'flow-1',
            12,
            34
        );

        $this->expectException(\InvalidArgumentException::class);
        $scheduler->publishErrorEvent($event);
    }

    public function testSchedulerEventsEmitCanonicalAliases(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $dispatcher->startCapture();

        $start = SchedulerEvent::lifecycleStart('evt-start', '2025-01-01T10:00:00Z', 'sched-1', '1.0.0');
        $stop = SchedulerEvent::lifecycleStop('evt-stop', '2025-01-01T12:00:00Z', 'sched-1', 'graceful_shutdown');
        $enqueued = SchedulerEvent::taskEnqueued(
            'evt-enqueued',
            '2025-01-02T08:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'flow-1',
            12,
            34,
            '2025-01-02T09:00:00Z',
            'notify_user'
        );
        $completed = SchedulerEvent::taskCompleted(
            'evt-completed',
            '2025-01-02T09:02:00Z',
            'sched-1',
            'task-1',
            120,
            'ok'
        );
        $failed = SchedulerEvent::errorTaskFailed(
            'evt-error-task-failed',
            '2025-01-04T10:00:00Z',
            'sched-1',
            'task-1',
            'sess-1',
            'SCHED-TASK-ERR-001',
            'HTTP 500 calling notification service',
            3,
            3
        );
        $windowOpened = SchedulerEvent::timeWindowOpened(
            'evt-window',
            '2025-01-03T08:00:00Z',
            'sched-1',
            'flow-1',
            12,
            34,
            'win-1',
            '2025-01-03T08:00:00Z',
            '2025-01-03T10:00:00Z'
        );

        $dispatcher->dispatchSchedulerEvent($start);
        $dispatcher->dispatchSchedulerEvent($stop);
        $dispatcher->dispatchSchedulerEvent($enqueued);
        $dispatcher->dispatchSchedulerEvent($completed);
        $dispatcher->dispatchSchedulerEvent($failed);
        $dispatcher->dispatchSchedulerEvent($windowOpened);
        $dispatcher->dispatchSchedulerEvent(SchedulerEvent::cronTriggerFired(
            'evt-cron','2025-01-03T08:00:00Z','sched-1','job-1','2025-01-03T08:00:00Z'
        ));

        $captured = $dispatcher->stopCapture();

        $this->assertAliasEventCaptured($captured, 'SCHED.LIFECYCLE.START', 'scheduler_started');
        $this->assertAliasEventCaptured($captured, 'SCHED.LIFECYCLE.STOP', 'scheduler_stopped');
        $this->assertAliasEventCaptured($captured, 'SCHED.TASK.ENQUEUED', 'task_scheduled');
        $this->assertAliasEventCaptured($captured, 'SCHED.TASK.COMPLETED', 'task_completed');
        $this->assertAliasEventCaptured($captured, 'SCHED.ERROR.TASK_FAILED', 'task_failed');
        $this->assertAliasEventCaptured($captured, 'SCHED.CRON.TRIGGER_FIRED', 'cron_trigger_fired');
    }

    /**
     * @param array{event: string, payload: array<string, mixed>} $captured
     */
    private function assertCapturedEvent(array $captured, SchedulerEvent $event): void
    {
        self::assertSame($event->eventType, $captured['event']);
        $payload = $captured['payload'];

        self::assertSame($event->eventType, $payload['event_type'] ?? null);
        self::assertSame($event->eventId, $payload['event_id'] ?? null);
        self::assertSame($event->occurredAt, $payload['occurred_at'] ?? null);
        self::assertSame($event->schedulerInstanceId, $payload['scheduler_instance_id'] ?? null);
        self::assertSame($event->severity, $payload['severity'] ?? null);
        self::assertSame($event->context, $payload['context'] ?? null);
    }

    /**
     * @param array<int, array{event: string, payload: array<string, mixed>}> $captured
     */
    private function assertAliasEventCaptured(array $captured, string $source, string $alias): void
    {
        $sourceEvents = array_values(array_filter(
            $captured,
            static fn (array $event): bool => $event['event'] === $source,
        ));
        $aliasEvents = array_values(array_filter(
            $captured,
            static fn (array $event): bool => $event['event'] === $alias,
        ));

        self::assertCount(1, $sourceEvents);
        self::assertCount(1, $aliasEvents);
        self::assertSame($sourceEvents[0]['payload'], $aliasEvents[0]['payload']);
    }

    /**
     * @param array<int, array{event: string, payload: array<string, mixed>}> $captured
     * @return array<int, array{event: string, payload: array<string, mixed>}>
     */
    private function filterSchedulerEvents(array $captured): array
    {
        return array_values(array_filter(
            $captured,
            static fn (array $event): bool => str_starts_with($event['event'], 'SCHED.'),
        ));
    }
}
