<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Graph\DeclarativeArray;

final class SchedulerEvent
{
    public const SEVERITY_INFO = 'info';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_ERROR = 'error';
    public const SEVERITY_CRITICAL = 'critical';

    public const TYPES = [
        'SCHED.LIFECYCLE.START','SCHED.LIFECYCLE.STOP','SCHED.LIFECYCLE.RESTART','SCHED.LIFECYCLE.HEARTBEAT',
        'SCHED.TASK.ENQUEUED','SCHED.TASK.DISPATCHED','SCHED.TASK.COMPLETED','SCHED.TASK.RETRIED',
        'SCHED.TASK.TIMEOUT','SCHED.TASK.DROPPED',
        'SCHED.ERROR.TASK_FAILED','SCHED.ERROR.INTERNAL','SCHED.ERROR.BACKEND_UNAVAILABLE',
        'SCHED.TIME.WINDOW_OPENED','SCHED.TIME.WINDOW_CLOSED','SCHED.TIME.SESSION_EXPIRED',
        'SCHED.CRON.TRIGGER_FIRED',
        'SCHED.BACKPRESSURE.APPLIED','SCHED.BACKPRESSURE.RELEASED','SCHED.THROTTLING.APPLIED',
    ];

    public readonly string $occurredAt;
    public readonly array $context;
    public readonly int $timestamp;

    /** External scheduler facts, supplied by the actual worker. */
    public function __construct(
        public readonly string $eventType,
        public readonly string $eventId,
        string $occurredAt,
        public readonly string $schedulerInstanceId,
        public readonly string $severity,
        array $context = [],
    ) {
        if (!in_array($eventType,self::TYPES,true)) {
            throw new \InvalidArgumentException('Unknown scheduler event type.');
        }
        self::assertIdentifier($eventId);
        self::assertIdentifier($schedulerInstanceId);
        if (!in_array($severity,[self::SEVERITY_INFO,self::SEVERITY_WARNING,self::SEVERITY_ERROR,self::SEVERITY_CRITICAL],true)) {
            throw new \InvalidArgumentException('Invalid scheduler severity.');
        }
        $instant=self::instant($occurredAt);
        $this->occurredAt=$instant->format('Y-m-d\\TH:i:s\\Z');
        $this->timestamp=$instant->getTimestamp();
        $context=DeclarativeArray::snapshot($context);
        foreach (['session_id','flow_code','graph_code','task_id','window_id','trigger_id'] as $field) {
            if (isset($context[$field])) {
                self::assertIdentifier($context[$field]);
            }
        }
        foreach (['node_id','edge_id'] as $field) {
            if (isset($context[$field]) && !is_int($context[$field])) {
                throw new \InvalidArgumentException('Scheduler graph IDs must be integers.');
            }
        }
        if (isset($context['flow_code'],$context['graph_code']) && $context['flow_code']!==$context['graph_code']) {
            throw new \InvalidArgumentException('Conflicting scheduler graph codes.');
        }
        if ($eventType==='SCHED.CRON.TRIGGER_FIRED') {
            self::assertIdentifier($context['trigger_id'] ?? null);
            $scheduled=self::instant($context['scheduled_for'] ?? null);
            if ($scheduled->getTimestamp()>$this->timestamp) {
                throw new \InvalidArgumentException('Cron trigger precedes its scheduled instant.');
            }
            $context['scheduled_for']=$scheduled->format('Y-m-d\\TH:i:s\\Z');
        }
        if (in_array($eventType,['SCHED.TIME.WINDOW_OPENED','SCHED.TIME.WINDOW_CLOSED'],true)) {
            foreach (['from','to'] as $field) {
                if (isset($context[$field])) {
                    $context[$field]=self::instant($context[$field])->format('Y-m-d\\TH:i:s\\Z');
                }
            }
            if (isset($context['from'],$context['to']) && $context['from']>$context['to']) {
                throw new \InvalidArgumentException('Inverted scheduler window.');
            }
        }
        if ($eventType==='SCHED.TIME.SESSION_EXPIRED') {
            self::assertIdentifier($context['session_id'] ?? null);
            self::assertIdentifier($context['graph_code'] ?? $context['flow_code'] ?? null);
            self::assertIdentifier($context['reason'] ?? null);
            $expired=self::instant($context['expired_at'] ?? null);
            if ($expired->getTimestamp()>$this->timestamp) {
                throw new \InvalidArgumentException('Scheduler expiry is in the future.');
            }
            $context['expired_at']=$expired->format('Y-m-d\\TH:i:s\\Z');
        }
        $this->context=$context;
    }

    private static function assertIdentifier(mixed $value): void
    {
        if (!is_string($value) || trim($value)==='' || trim($value)!==$value) {
            throw new \InvalidArgumentException('Invalid scheduler identifier.');
        }
    }

    private static function instant(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:Z|[+-]\\d{2}:\\d{2})$/D',$value)!==1) {
            throw new \InvalidArgumentException('Scheduler timestamp requires an explicit ISO-8601 instant.');
        }
        $parsed=(new DateTimeEvaluator('UTC'))->toDateTime($value);
        if ($parsed===null || !DateTimeEvaluator::isValidCalendarDate($parsed->format('Y-m-d'))) {
            throw new \InvalidArgumentException('Invalid scheduler timestamp.');
        }
        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'event_type' => $this->eventType,
            'event_id' => $this->eventId,
            'occurred_at' => $this->occurredAt,
            'scheduler_instance_id' => $this->schedulerInstanceId,
            'severity' => $this->severity,
            'context' => $this->context,
        ];
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.LIFECYCLE.START",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "version" => "1.0.0"
     *   ]
     * ]
     */
    public static function lifecycleStart(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $version,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.LIFECYCLE.START',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'version' => $version,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.LIFECYCLE.STOP",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "reason" => "graceful_shutdown"
     *   ]
     * ]
     */
    public static function lifecycleStop(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $reason,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.LIFECYCLE.STOP',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'reason' => $reason,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.LIFECYCLE.RESTART",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "reason" => "manual"
     *   ]
     * ]
     */
    public static function lifecycleRestart(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $reason,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.LIFECYCLE.RESTART',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'reason' => $reason,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.LIFECYCLE.HEARTBEAT",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "uptime_seconds" => 3600,
     *     "queued_tasks" => 128
     *   ]
     * ]
     */
    public static function lifecycleHeartbeat(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        int $uptimeSeconds,
        int $queuedTasks,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.LIFECYCLE.HEARTBEAT',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'uptime_seconds' => $uptimeSeconds,
                'queued_tasks' => $queuedTasks,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.ENQUEUED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "session_id" => "sess-uuid-1",
     *     "flow_code" => "dgt-assistant-v1",
     *     "node_id" => 12,
     *     "edge_id" => 34,
     *     "run_at" => "2025-01-10T08:00:00Z",
     *     "task_type" => "notify_user"
     *   ]
     * ]
     */
    public static function taskEnqueued(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        ?string $sessionId,
        ?string $flowCode,
        ?int $nodeId,
        ?int $edgeId,
        string $runAt,
        string $taskType,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.TASK.ENQUEUED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'session_id' => $sessionId,
                'flow_code' => $flowCode,
                'node_id' => $nodeId,
                'edge_id' => $edgeId,
                'run_at' => $runAt,
                'task_type' => $taskType,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.DISPATCHED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "session_id" => "sess-uuid-1",
     *     "flow_code" => "dgt-assistant-v1",
     *     "node_id" => 12,
     *     "edge_id" => 34
     *   ]
     * ]
     */
    public static function taskDispatched(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        ?string $sessionId,
        ?string $flowCode,
        ?int $nodeId,
        ?int $edgeId,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.TASK.DISPATCHED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'session_id' => $sessionId,
                'flow_code' => $flowCode,
                'node_id' => $nodeId,
                'edge_id' => $edgeId,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.COMPLETED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "duration_ms" => 120,
     *     "result" => "ok"
     *   ]
     * ]
     */
    public static function taskCompleted(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        int $durationMs,
        string $result,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.TASK.COMPLETED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'duration_ms' => $durationMs,
                'result' => $result,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.RETRIED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "warning",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "retry" => 2,
     *     "max_retries" => 5,
     *     "reason" => "temporary_network_error"
     *   ]
     * ]
     */
    public static function taskRetried(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        int $retry,
        int $maxRetries,
        string $reason,
        string $severity = self::SEVERITY_WARNING,
    ): self {
        return new self(
            'SCHED.TASK.RETRIED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'retry' => $retry,
                'max_retries' => $maxRetries,
                'reason' => $reason,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.TIMEOUT",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "warning",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "timeout_ms" => 5000
     *   ]
     * ]
     */
    public static function taskTimeout(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        int $timeoutMs,
        string $severity = self::SEVERITY_WARNING,
    ): self {
        return new self(
            'SCHED.TASK.TIMEOUT',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'timeout_ms' => $timeoutMs,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TASK.DROPPED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "warning",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "reason" => "ttl_exceeded"
     *   ]
     * ]
     */
    public static function taskDropped(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        string $reason,
        string $severity = self::SEVERITY_WARNING,
    ): self {
        return new self(
            'SCHED.TASK.DROPPED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'task_id' => $taskId,
                'reason' => $reason,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.ERROR.TASK_FAILED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "error",
     *   "context" => [
     *     "task_id" => "task-uuid-1",
     *     "session_id" => "sess-uuid-1",
     *     "error_code" => "SCHED-TASK-ERR-001",
     *     "message" => "HTTP 500 calling notification service",
     *     "retry" => 3,
     *     "max_retries" => 3
     *   ]
     * ]
     */
    public static function errorTaskFailed(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $taskId,
        ?string $sessionId,
        string $errorCode,
        string $message,
        int $retry,
        int $maxRetries,
        array $metadata = [],
        string $severity = self::SEVERITY_ERROR,
    ): self {
        $context = [
            'task_id' => $taskId,
            'session_id' => $sessionId,
            'error_code' => $errorCode,
            'message' => $message,
            'retry' => $retry,
            'max_retries' => $maxRetries,
        ];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.ERROR.TASK_FAILED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.ERROR.INTERNAL",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "error",
     *   "context" => [
     *     "metadata" => { "...": "..." }
     *   ]
     * ]
     */
    public static function errorInternal(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        array $metadata = [],
        string $severity = self::SEVERITY_ERROR,
    ): self {
        $context = [];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.ERROR.INTERNAL',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.ERROR.BACKEND_UNAVAILABLE",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "error",
     *   "context" => [
     *     "metadata" => { "...": "..." }
     *   ]
     * ]
     */
    public static function errorBackendUnavailable(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        array $metadata = [],
        string $severity = self::SEVERITY_ERROR,
    ): self {
        $context = [];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.ERROR.BACKEND_UNAVAILABLE',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    public static function cronTriggerFired(
        string $eventId,string $occurredAt,string $schedulerInstanceId,
        string $triggerId,string $scheduledFor,?string $flowCode=null,?string $sessionId=null,
        array $metadata=[],
    ): self {
        return new self('SCHED.CRON.TRIGGER_FIRED',$eventId,$occurredAt,$schedulerInstanceId,self::SEVERITY_INFO,[
            'trigger_id'=>$triggerId,'scheduled_for'=>$scheduledFor,
            'flow_code'=>$flowCode,'session_id'=>$sessionId,'metadata'=>$metadata,
        ]);
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TIME.WINDOW_OPENED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "flow_code" => "dgt-assistant-v1",
     *     "node_id" => 25,
     *     "edge_id" => 77,
     *     "window_id" => "time-win-2025-01",
     *     "from" => "2025-01-10T08:00:00Z",
     *     "to" => "2025-01-10T14:00:00Z"
     *   ]
     * ]
     */
    public static function timeWindowOpened(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        ?string $flowCode,
        ?int $nodeId,
        ?int $edgeId,
        ?string $windowId,
        ?string $from,
        ?string $to,
        array $metadata = [],
        string $severity = self::SEVERITY_INFO,
    ): self {
        $context = [
            'flow_code' => $flowCode,
            'node_id' => $nodeId,
            'edge_id' => $edgeId,
            'window_id' => $windowId,
            'from' => $from,
            'to' => $to,
        ];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.TIME.WINDOW_OPENED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TIME.WINDOW_CLOSED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "flow_code" => "dgt-assistant-v1",
     *     "node_id" => 25,
     *     "edge_id" => 77,
     *     "window_id" => "time-win-2025-01",
     *     "from" => "2025-01-10T08:00:00Z",
     *     "to" => "2025-01-10T14:00:00Z"
     *   ]
     * ]
     */
    public static function timeWindowClosed(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        ?string $flowCode,
        ?int $nodeId,
        ?int $edgeId,
        ?string $windowId,
        ?string $from,
        ?string $to,
        array $metadata = [],
        string $severity = self::SEVERITY_INFO,
    ): self {
        $context = [
            'flow_code' => $flowCode,
            'node_id' => $nodeId,
            'edge_id' => $edgeId,
            'window_id' => $windowId,
            'from' => $from,
            'to' => $to,
        ];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.TIME.WINDOW_CLOSED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.TIME.SESSION_EXPIRED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "session_id" => "sess-uuid-1",
     *     "flow_code" => "dgt-assistant-v1",
     *     "expired_at" => "2025-01-11T10:00:00Z",
     *     "reason" => "idle_timeout",
     *     "metadata" => {
     *       "session_age" => 120,
     *       "session_ttl" => 100,
     *       "idle_age" => 50,
     *       "idle_ttl" => 60,
     *       "hard_expiration" => 0
     *     }
     *   ]
     * ]
     */
    public static function sessionExpired(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        ?string $sessionId,
        ?string $flowCode,
        string $expiredAt,
        string $reason,
        array $metadata = [],
        string $severity = self::SEVERITY_INFO,
    ): self {
        $context = [
            'session_id' => $sessionId,
            'flow_code' => $flowCode,
            'expired_at' => $expiredAt,
            'reason' => $reason,
        ];

        if ($metadata !== []) {
            $context['metadata'] = $metadata;
        }

        return new self(
            'SCHED.TIME.SESSION_EXPIRED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            $context,
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.BACKPRESSURE.APPLIED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "warning",
     *   "context" => [
     *     "reason" => "queue_depth",
     *     "queued_tasks" => 10000,
     *     "limit" => 8000,
     *     "action" => "delay_new_tasks"
     *   ]
     * ]
     */
    public static function backpressureApplied(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $reason,
        int $queuedTasks,
        int $limit,
        string $action,
        string $severity = self::SEVERITY_WARNING,
    ): self {
        return new self(
            'SCHED.BACKPRESSURE.APPLIED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'reason' => $reason,
                'queued_tasks' => $queuedTasks,
                'limit' => $limit,
                'action' => $action,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.BACKPRESSURE.RELEASED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "info",
     *   "context" => [
     *     "queued_tasks" => 120
     *   ]
     * ]
     */
    public static function backpressureReleased(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        int $queuedTasks,
        string $severity = self::SEVERITY_INFO,
    ): self {
        return new self(
            'SCHED.BACKPRESSURE.RELEASED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'queued_tasks' => $queuedTasks,
            ],
        );
    }

    /**
     * Payload esperado:
     * [
     *   "event_type" => "SCHED.THROTTLING.APPLIED",
     *   "event_id" => "uuid",
     *   "occurred_at" => "ISO-8601",
     *   "scheduler_instance_id" => "string",
     *   "severity" => "warning",
     *   "context" => [
     *     "reason" => "flow_limit",
     *     "limit" => 100
     *   ]
     * ]
     */
    public static function throttlingApplied(
        string $eventId,
        string $occurredAt,
        string $schedulerInstanceId,
        string $reason,
        int $limit,
        string $severity = self::SEVERITY_WARNING,
    ): self {
        return new self(
            'SCHED.THROTTLING.APPLIED',
            $eventId,
            $occurredAt,
            $schedulerInstanceId,
            $severity,
            [
                'reason' => $reason,
                'limit' => $limit,
            ],
        );
    }
}
