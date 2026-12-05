<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Graph\DeclarativeArray;

final class FlowEventsDispatcher implements SchedulerEventDispatcherInterface
{
    private const EVENT_ALIASES = [
        'navigation.next_node.resolved' => ['navigator.transition'],
        'navigation.condition.pass' => ['condition.evaluate'],
        'navigation.condition.fail' => ['condition.evaluate'],
        'navigation.cycle.detected' => ['cyclebreaker.block'],
        'SCHED.LIFECYCLE.START' => ['scheduler_started'],
        'SCHED.LIFECYCLE.STOP' => ['scheduler_stopped'],
        'SCHED.CRON.TRIGGER_FIRED' => ['cron_trigger_fired'],
        'SCHED.TASK.ENQUEUED' => ['task_scheduled'],
        'SCHED.TASK.COMPLETED' => ['task_completed'],
        'SCHED.ERROR.TASK_FAILED' => ['task_failed'],
    ];

    // These notifications assert a completed logical result, not a durable
    // write. Never release them from a failed operation.
    private const RESULT_EVENTS = [
        'engine.started', 'engine.transitioned',
        'navigation.next_node.resolved', 'navigation.session.updated', 'navigation.end',
        'session.serialized', 'session.created', 'session.restored',
        'runtime.session_started', 'runtime.node_visited', 'runtime.session_resumed',
        'terminal.reached', 'engine.terminal.reached', 'runtime.session_finished',
    ];

    private ?array $operation = null;
    private array $pending = [];
    private array $pendingObservations = [];
    private bool $deliveringMonitors=false;
    private bool $deliveringMonitorOutput=false;
    private ?RuntimeMonitorFactory $monitorFactory=null;
    private ?\ExecKernel\Observability\TraceAdapterInterface $traceSource=null;
    private array $metricProjections = [];
    private array $graphListeners = [];
    private ?\Closure $failureObserver = null;
    private bool $reportingFailure = false;

    private bool $registeringSubscriptions=false;
    private \WeakMap $attachedRuntimeListeners;
    private array $attachedIntegrationKeys=[];

    private ?EventBridgeInterface $eventBridge;

    /**
     * @var array<string, list<callable>>
     */
    private array $listeners = [];

    /**
     * @var array<string, array<int, list<callable>>>
     */
    private array $flowListeners = [];

    /**
     * @var array<string, array<string, list<callable>>>
     */
    private array $sessionListeners = [];

    /**
     * @var array<int, array{event: string, payload: array<string, mixed>, flow_id: int|null, session_id: string|null, timestamp: int|null}>
     */
    private array $capturedEvents = [];

    /**
     * @var list<RuntimeMonitorInterface>
     */
    private array $monitors = [];

    private bool $capturing = false;

    public function __construct(?EventBridgeInterface $eventBridge = null)
    {
        $this->eventBridge = $eventBridge;
        $this->attachedRuntimeListeners=new \WeakMap();
    }

    public function setEventBridge(EventBridgeInterface $eventBridge): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        $this->eventBridge = $eventBridge;
    }

    public function registerSubscriptions(callable $register): void
    {
        if ($this->hasOperation() || $this->registeringSubscriptions) {
            throw new \LogicException('Cannot register subscriptions during an operation or nested registration.');
        }
        $before=[$this->listeners,$this->graphListeners,$this->flowListeners,$this->sessionListeners,
            $this->monitors,$this->eventBridge,$this->failureObserver,$this->attachedIntegrationKeys,
            $this->capturing,$this->capturedEvents,$this->metricProjections,$this->monitorFactory];
        $this->registeringSubscriptions=true;
        try {
            $register();
        } catch (\Throwable $failure) {
            [$this->listeners,$this->graphListeners,$this->flowListeners,$this->sessionListeners,
                $this->monitors,$this->eventBridge,$this->failureObserver,$this->attachedIntegrationKeys,
                $this->capturing,$this->capturedEvents,$this->metricProjections,$this->monitorFactory]=$before;
            throw $failure;
        } finally {
            $this->registeringSubscriptions=false;
        }
    }

    public function attachRuntimeListener(RuntimeEventListenerInterface $listener): void
    {
        if (isset($this->attachedRuntimeListeners[$listener])) {
            return;
        }
        $this->registerSubscriptions(fn()=> $listener->subscribe($this));
        $this->attachedRuntimeListeners[$listener]=true;
    }

    /** A named integration may have exactly one owner per dispatcher. */
    public function claimIntegration(string $key,RuntimeEventListenerInterface $owner): bool
    {
        if ($this->hasOperation() || trim($key)==='') {
            throw new \LogicException('Cannot claim integration during runtime or with an empty key.');
        }
        if (isset($this->attachedIntegrationKeys[$key])) {
            if ($this->attachedIntegrationKeys[$key]!==$owner) {
                throw new \InvalidArgumentException('Runtime integration key already attached.');
            }
            return false;
        }
        $this->attachedIntegrationKeys[$key]=$owner;
        return true;
    }

    public function metricProjection(\ExecKernel\Observability\MetricsAdapterInterface $collector): ?\ExecKernel\Observability\RuntimeMetricsListener
    {
        return $this->metricProjections[spl_object_id($collector)] ?? null;
    }

    public function claimMetricProjection(\ExecKernel\Observability\MetricsAdapterInterface $collector,
        \ExecKernel\Observability\RuntimeMetricsListener $projection): bool
    {
        if ($this->hasOperation()) { throw new \LogicException('Cannot register metrics during runtime.'); }
        $key=spl_object_id($collector);
        if (isset($this->metricProjections[$key])) { return false; }
        $this->metricProjections[$key]=$projection;
        return true;
    }

    public function on(string $event, callable $listener): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        $this->listeners[$event][] = $listener;
    }

    public function onFlow(string $event, int $flowId, callable $listener): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        $this->flowListeners[$event][$flowId][] = $listener;
    }

    public function onGraph(string $event, string $graphCode, callable $listener): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        if (trim($graphCode) === '') {
            throw new \InvalidArgumentException('Graph code cannot be empty.');
        }
        $this->graphListeners[$event][$graphCode][] = $listener;
    }

    /** Failure reports carry only the channel, event and exception class. */
    public function onDeliveryFailure(?callable $observer): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        $this->failureObserver = $observer === null ? null : \Closure::fromCallable($observer);
    }

    public function hasOperation(): bool
    {
        return $this->operation !== null;
    }

    /** @internal Bind the resolved revision before emitting operation events. */
    public function bindOperationGraphRevision(string $graphCode, ?string $graphVersion): void
    {
        if ($this->operation === null) return;
        if ($this->operation['graph_code'] !== $graphCode
            || $this->operation['sequence'] !== 0 || $this->operation['observation_sequence'] !== 0) {
            throw new \LogicException('Graph revision must be resolved before operation events.');
        }
        $this->operation['graph_version']=$graphVersion;
    }

    public function configureTraceSource(\ExecKernel\Observability\TraceAdapterInterface $adapter):void
    {
        if ($this->hasOperation()) { throw new \LogicException('Cannot configure tracing during runtime.'); }
        if ($this->traceSource===null && !$adapter instanceof \ExecKernel\Observability\NullTraceEmitter) {
            $this->traceSource=$adapter;
        }
    }

    public function traceIdentity():array
    {
        if ($this->operation!==null) { return $this->operation['trace_identity']; }
        return \ExecKernel\Observability\TraceIdentity::capture($this->traceSource);
    }

    /**
     * Buffer an operation's observations in their original order. On failure,
     * retain diagnostics but never publish result events. Detach before
     * delivering, so a listener cannot append to the completed operation.
     * @return array{mixed,RuntimeEventBatch}
     */
    public function collectOperation(string $kind, string $graphCode, ?string $sessionId, int $timestamp,
        callable $run, ?string $operationId = null, ?string $graphVersion = null): array
    {
        if ($this->operation !== null || $this->registeringSubscriptions) {
            throw new \LogicException('Nested runtime operations or operations during registration are not supported.');
        }
        $id = $operationId ?? bin2hex(random_bytes(16));
        if (trim($id) === '') {
            throw new \InvalidArgumentException('Operation ID cannot be empty.');
        }
        $this->operation = [
            'operation_id'=>$id, 'operation_kind'=>$kind, 'graph_code'=>$graphCode, 'graph_version'=>$graphVersion,
            'session_id'=>$sessionId, 'timestamp'=>$timestamp, 'sequence'=>0, 'observation_sequence'=>0,
            'trace_identity'=>\ExecKernel\Observability\TraceIdentity::capture($this->traceSource),
        ];
        $this->pending = [];
        $this->pendingObservations = [];
        try {
            $result = $run();
        } catch (\Throwable $failure) {
            $diagnostics = array_values(array_filter($this->pending, static fn(array $e): bool =>
                $e['payload']['event_phase'] !== 'result'));
            $observations=array_values(array_filter($this->pendingObservations,static fn(array $entry)=>$entry['phase']!=='result'));
            $outcome=$this->monitorOutcome(false);
            $this->operation = null;
            $this->pending = [];
            $this->pendingObservations = [];
            $this->deliverObservations($observations);
            $this->deliverBatch($diagnostics);
            $this->notifyRuntimeMonitors('runtime.operation.outcome',$outcome);
            throw $failure;
        }
        $events = $this->pending;
        $observations=$this->pendingObservations;
        $outcome=$this->monitorOutcome(true);
        $this->operation = null;
        $this->pending = [];
        $this->pendingObservations = [];
        return [$result, new RuntimeEventBatch($id,$events,function(array $rows)use($observations,$outcome):void {
            $this->deliverObservations($observations);
            $this->deliverBatch($rows);
            $this->notifyRuntimeMonitors('runtime.operation.outcome',$outcome);
        },function():void {
            if ($this->hasOperation()||$this->registeringSubscriptions) {
                throw new \LogicException('Cannot publish a deferred batch during runtime calculation or registration.');
            }
        })];
    }

    /**
     * Private observation sidecar; not a business event, and never included
     * in RuntimeEventBatch.events or delivered to integration listeners.
     * The caller prepares the minimal record before retaining it.
     */
    public function observe(string $channel,string $phase,array $data,callable $sink): void
    {
        if (!in_array($phase,['diagnostic','result'],true)) {
            throw new \InvalidArgumentException('Invalid observation phase.');
        }
        // The caller owns record structure (e.g. safe nested trace payload).
        // Snapshot severs references; malformed records never reach a sink.
        try {
            $data=DeclarativeArray::snapshot($data);
            $data['event_phase']=$phase;
            if ($this->operation!==null) {
                $scope=$this->operation;
                $sequence=++$this->operation['observation_sequence'];
                foreach (['graph_code','graph_version','session_id','operation_id','operation_kind','timestamp'] as $key) {
                    $data[$key]=$scope[$key];
                }
                $data=\ExecKernel\Observability\TraceIdentity::apply($data,$scope['trace_identity']);
                $data['observation_sequence']=$sequence;
                $data['observation_id']=hash('sha256',serialize([
                    $scope['graph_code'],$scope['session_id'],$scope['operation_id'],'observation',$sequence,
                ]));
            }
            $record=\ExecKernel\Observability\ObservationData::fields($data);
            if ($channel==='trace') {
                $record['payload']=\ExecKernel\Observability\ObservationData::fields(
                    is_array($data['payload'] ?? null) ? $data['payload'] : []);
            } elseif ($channel==='error') {
                $record=\ExecKernel\Observability\ErrorTelemetrySanitizer::sanitizeEvent($data);
            }
            $entry=['channel'=>$channel,'phase'=>$phase,'data'=>$record,'sink'=>$sink];
            if ($this->operation!==null) {
                $this->pendingObservations[]=$entry;
                return;
            }
            $this->deliverObservations([$entry]);
        } catch (\Throwable $failure) {
            $this->reportDeliveryFailure($channel,'observation',$failure);
        }
    }

    private function monitorOutcome(bool $success):array
    {
        $scope=$this->operation;
        return array_intersect_key($scope,array_flip(['graph_code','graph_version','operation_kind','operation_id','timestamp']))
            +['success'=>$success,'canonical_event'=>'runtime.operation.outcome','event_phase'=>$success?'result':'diagnostic'];
    }

    private function notifyRuntimeMonitors(string $event,array $payload):void
    {
        if ($this->deliveringMonitors || $this->monitors===[]) { return; }
        $this->deliveringMonitors=true;
        try {
            foreach ($this->monitors as $monitor) {
                try { $monitor->onEvent($event,$payload); }
                catch (\Throwable $failure) { $this->reportDeliveryFailure('monitor',$event,$failure); }
            }
        } finally { $this->deliveringMonitors=false; }
    }

    private function deliverObservations(array $entries): void
    {
        foreach ($entries as $entry) {
            try {
                ($entry['sink'])($entry['data']);
            } catch (\Throwable $failure) {
                $this->reportDeliveryFailure($entry['channel'],'observation',$failure);
            }
        }
    }

    private function deliverBatch(array $events): void
    {
        foreach ($events as $row) {
            $this->deliver($row);
        }
    }

    public function onSession(string $event, string $sessionId, callable $listener): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        $this->sessionListeners[$event][$sessionId][] = $listener;
    }

    public function claimMonitorFactory(RuntimeMonitorFactory $factory):void
    {
        if (!$this->registeringSubscriptions) {
            throw new \LogicException('Monitor set must be registered atomically.');
        }
        if ($this->monitorFactory!==null&&$this->monitorFactory!==$factory) {
            throw new \InvalidArgumentException('A configured monitor set is already installed.');
        }
        $this->monitorFactory=$factory;
    }

    public function addMonitor(RuntimeMonitorInterface $monitor): void
    {
        if ($this->hasOperation()) {
            throw new \LogicException('Cannot alter subscriptions during a runtime operation.');
        }
        if (!in_array($monitor,$this->monitors,true)) { $this->monitors[] = $monitor; }
    }

    public function startCapture(): void
    {
        $this->capturing = true;
        $this->capturedEvents = [];
    }

    /**
     * @return array<int, array{event: string, payload: array<string, mixed>, flow_id: int|null, session_id: string|null, timestamp: int|null}>
     */
    public function stopCapture(): array
    {
        $captured = $this->capturedEvents;
        $this->capturing = false;
        $this->capturedEvents = [];

        return $captured;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function dispatch(
        string $event,
        array $payload = [],
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
        bool $notifyMonitors = true,
    ): void {
        if ($event==='runtime.operation.outcome') { throw new \InvalidArgumentException('Operation outcomes are private monitor observations.'); }
        if (str_starts_with($event,'SCHED.') || in_array($event,[
            'scheduler_started','scheduler_stopped','cron_trigger_fired','task_scheduled','task_completed','task_failed',
        ],true)) {
            throw new \InvalidArgumentException('Scheduler events require the typed external publisher.');
        }
        $this->dispatchRecord($event,$payload,$flowId,$sessionId,$timestamp,$notifyMonitors);
    }

    private function dispatchRecord(
        string $event,
        array $payload = [],
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
        bool $notifyMonitors = true,
    ): void {
        if ($this->registeringSubscriptions) {
            throw new \LogicException('Cannot emit events during subscription registration.');
        }
        $payload = $this->enrichPayload($payload, $flowId, $sessionId, $timestamp);
        $flowId = $this->resolveFlowId($payload, $flowId);
        $sessionId = $this->resolveSessionId($payload, $sessionId);
        $timestamp = $timestamp ?? (is_int($payload['timestamp'] ?? null) ? $payload['timestamp'] : null);

        if ($this->operation !== null) {
            $scope = $this->operation;
            $sequence = ++$this->operation['sequence'];
            $sessionId = $scope['session_id'];
            $timestamp = $scope['timestamp'];
            $payload['graph_code'] = $scope['graph_code'];
            $payload['graph_version'] = $scope['graph_version'];
            $payload['operation_id'] = $scope['operation_id'];
            $payload['operation_kind'] = $scope['operation_kind'];
            $payload['event_sequence'] = $sequence;
            $payload['runtime_event_id'] = hash('sha256', serialize([
                $scope['graph_code'], $scope['session_id'], $scope['operation_id'], $sequence,
            ]));
            $payload['event_phase'] = in_array($event,self::RESULT_EVENTS,true) ? 'result' : 'diagnostic';
            $payload['canonical_event'] = $event;
            $payload['session_id'] = $sessionId;
            $payload['timestamp'] = $timestamp;
        }
        if ($flowId !== null) {
            $payload['flow_id'] = $flowId;
        }

        // Copy scalars and arrays recursively, severing PHP references. Do not
        // expose arbitrary mutable objects to observers or retain them in batches.
        try {
            $payload = DeclarativeArray::snapshot($payload);
        } catch (\Throwable $failure) {
            $this->reportDeliveryFailure('payload',$event,$failure);
            return;
        }
        $row = [
            'event'=>$event, 'payload'=>$payload, 'flow_id'=>$flowId,
            'session_id'=>$sessionId, 'timestamp'=>$timestamp, 'notify_monitors'=>$notifyMonitors,
        ];
        if ($this->operation !== null) {
            $this->pending[] = $row;
            return;
        }
        $this->deliver($row);
    }

    private function deliver(array $row, bool $alias = false): void
    {
        $event=$row['event'];
        $payload=$row['payload'];
        $flowId=$row['flow_id'];
        $sessionId=$row['session_id'];
        $timestamp=$row['timestamp'];
        $notifyMonitors=$row['notify_monitors'];
        if ($this->capturing) {
            $captured=$row;
            unset($captured['notify_monitors']);
            $this->capturedEvents[]=$captured;
        }
        $this->notifyListeners($this->listeners[$event] ?? [],$payload,$event,'global');
        if (is_string($payload['graph_code'] ?? null)) {
            $this->notifyListeners($this->graphListeners[$event][$payload['graph_code']] ?? [],$payload,$event,'graph');
        }
        if ($flowId !== null) {
            $this->notifyListeners($this->flowListeners[$event][$flowId] ?? [],$payload,$event,'flow');
        }
        if ($sessionId !== null) {
            $this->notifyListeners($this->sessionListeners[$event][$sessionId] ?? [],$payload,$event,'session');
        }
        if ($notifyMonitors && !$alias) {
            $this->notifyRuntimeMonitors($event,$payload);
        }
        if (!$alias) {
            $this->publishBridgeEvents($event,$payload,$sessionId,$timestamp);
            foreach (self::EVENT_ALIASES[$event] ?? [] as $name) {
                $aliasRow=$row;
                $aliasRow['event']=$name;
                $this->deliver($aliasRow,true);
            }
        }
    }

    private function reportDeliveryFailure(string $channel,string $event,\Throwable $failure): void
    {
        if ($this->failureObserver === null || $this->reportingFailure) {
            return;
        }
        $this->reportingFailure = true;
        try {
            ($this->failureObserver)(['channel'=>$channel,'event'=>$event,'exception'=>$failure::class]);
        } catch (\Throwable) {
            // Reporting failures cannot affect results or recursively report.
        } finally {
            $this->reportingFailure = false;
        }
    }

    /**
     * Observers cannot abort navigation or affect later observers by modifying
     * the local array argument by reference. This is not a sandbox for objects
     * or external code; canonical event data and reporting are audited separately.
     * @param list<callable> $listeners
     * @param array<string, mixed> $payload
     */
    private function notifyListeners(array $listeners, array $payload,string $event,string $channel): void
    {
        foreach ($listeners as $listener) {
            try {
                $listenerPayload = $payload;
                $listener($listenerPayload);
            } catch (\Throwable $failure) {
                $this->reportDeliveryFailure($channel,$event,$failure);
            }
        }
    }

    public function dispatchSchedulerEvent(
        SchedulerEvent $event,
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        if ($this->hasOperation()) {
            throw new \LogicException('External scheduler facts cannot be published during a runtime operation.');
        }
        if ($timestamp!==null && $timestamp!==$event->timestamp) {
            throw new \InvalidArgumentException('Scheduler timestamp conflicts with occurred_at.');
        }
        $context=$event->context;
        $contextSession=$context['session_id'] ?? null;
        if ($sessionId!==null && (trim($sessionId)==='' || trim($sessionId)!==$sessionId
            || ($contextSession!==null && $contextSession!==$sessionId))) {
            throw new \InvalidArgumentException('Scheduler session correlation is inconsistent.');
        }
        $payload=$event->toArray()+[
            'event_source'=>'scheduler',
            'event_phase'=>'external',
            'canonical_event'=>$event->eventType,
        ];
        $graphCode=$context['graph_code'] ?? $context['flow_code'] ?? null;
        if ($graphCode!==null) {
            $payload['graph_code']=$graphCode;
        }
        $this->dispatchRecord($event->eventType,$payload,$flowId,$sessionId ?? $contextSession,$event->timestamp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function dispatchMonitorEvent(
        string $event,
        array $payload = [],
        ?int $flowId = null,
        ?string $sessionId = null,
        ?int $timestamp = null,
    ): void {
        if (!str_starts_with($event,'EK:monitor.')) {
            throw new \InvalidArgumentException('Monitor sinks publish diagnostics only.');
        }
        if ($this->deliveringMonitorOutput) { return; }
        $this->deliveringMonitorOutput=true;
        try {
            $this->dispatch($event,$payload,$flowId,$sessionId,$timestamp,false);
        } finally { $this->deliveringMonitorOutput=false; }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function enrichPayload(
        array $payload,
        ?int $flowId,
        ?string $sessionId,
        ?int $timestamp,
    ): array {
        if ($flowId !== null && !array_key_exists('flow_id', $payload)) {
            $payload['flow_id'] = $flowId;
        }

        if ($sessionId !== null && !array_key_exists('session_id', $payload)) {
            $payload['session_id'] = $sessionId;
        }

        if ($timestamp !== null && !array_key_exists('timestamp', $payload)) {
            $payload['timestamp'] = $timestamp;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveFlowId(array $payload, ?int $flowId): ?int
    {
        if ($flowId !== null) {
            return $flowId;
        }

        $payloadFlowId = $payload['flow_id'] ?? null;
        if (is_int($payloadFlowId)) {
            return $payloadFlowId;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveSessionId(array $payload, ?string $sessionId): ?string
    {
        if ($sessionId !== null && $sessionId !== '') {
            return $sessionId;
        }

        $payloadSessionId = $payload['session_id'] ?? null;
        if (is_string($payloadSessionId) && $payloadSessionId !== '') {
            return $payloadSessionId;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function publishBridgeEvents(
        string $event,
        array $payload,
        ?string $sessionId,
        ?int $timestamp,
    ): void {
        if (!$this->eventBridge instanceof EventBridgeInterface) {
            return;
        }

        if ($sessionId === null || $timestamp === null) {
            return;
        }

        try {
            $events = $this->buildBridgeEvents($event, $payload, $sessionId, $timestamp);
        } catch (\Throwable $failure) {
            $this->reportDeliveryFailure('bridge_mapping',$event,$failure);
            return;
        }

        foreach ($events as $bridgeEvent) {
            try {
                $this->eventBridge->publish(new ExecKernelEvent(
                    $bridgeEvent->type,$bridgeEvent->data,$timestamp,$sessionId,
                    graphCode:$payload['graph_code'] ?? null,
                    flowId:$this->resolveFlowId($payload,null),
                    operationId:$payload['operation_id'] ?? null,
                    eventId:isset($payload['runtime_event_id'])
                        ? $payload['runtime_event_id'].':'.$bridgeEvent->type->value : null,
                    phase:$payload['event_phase'] ?? null,
                    sequence:$payload['event_sequence'] ?? null,
                ));
            } catch (\Throwable $failure) {
                $this->reportDeliveryFailure('bridge',$event,$failure);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<ExecKernelEvent>
     */
    private function buildBridgeEvents(
        string $event,
        array $payload,
        string $sessionId,
        int $timestamp,
    ): array {
        $events = [];

        switch ($event) {
            case 'runtime.session_started':
            case 'runtime.node_visited':
            case 'runtime.session_resumed':
                $session = $payload['session'] ?? null;
                $sessionNodeId = is_array($session) ? ($session['current_node'] ?? null) : null;
                $nodeId = $payload['node'] ?? $sessionNodeId;
                if (is_int($nodeId)) {
                    $events[] = new ExecKernelEvent(
                        ($event === 'runtime.session_resumed' ? ExecKernelEventType::SESSION_RESUMED : ExecKernelEventType::NODE_ENTER),
                        [
                            'node_id' => (int) $nodeId,
                            'available_edges' => $this->sanitizeEdgeList($payload['available_edges'] ?? []),
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'navigation.edge.validated':
                $edgeId = $payload['edge'] ?? null;
                $sourceNodeId = $payload['from_node'] ?? null;
                $targetNodeId = $payload['to_node'] ?? null;
                if ($this->areNumeric([$edgeId, $sourceNodeId, $targetNodeId])) {
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::EDGE_EVALUATED,
                        [
                            'edge_id' => (int) $edgeId,
                            'source_node_id' => (int) $sourceNodeId,
                            'target_node_id' => (int) $targetNodeId,
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'navigation.condition.pass':
                $edgeId = $payload['edge'] ?? null;
                $rule = $payload['rule'] ?? null;
                if ($this->isNumeric($edgeId) && is_string($rule)) {
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::CONDITION_CHECK,
                        [
                            'edge_id' => (int) $edgeId,
                            'rule' => $rule,
                            'result' => true,
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'navigation.condition.fail':
                $edgeId = $payload['edge'] ?? null;
                $rule = $payload['rule'] ?? null;
                $reason = $payload['reason'] ?? null;
                if ($this->isNumeric($edgeId) && is_string($rule)) {
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::CONDITION_CHECK,
                        [
                            'edge_id' => (int) $edgeId,
                            'rule' => $rule,
                            'result' => false,
                        ],
                        $timestamp,
                        $sessionId,
                    );
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::CONDITION_FAILED,
                        [
                            'edge_id' => (int) $edgeId,
                            'rule' => $rule,
                            'reason' => is_string($reason) ? $reason : null,
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'payload.build':
                $payloadType = $payload['payload_type'] ?? null;
                $durationMs = $payload['duration_ms'] ?? null;
                $events[] = new ExecKernelEvent(
                    ExecKernelEventType::PAYLOAD_BUILT,
                    [
                        'payload_type' => is_string($payloadType) ? $payloadType : null,
                        'duration_ms' => is_float($durationMs) || is_int($durationMs) ? (float) $durationMs : null,
                    ],
                    $timestamp,
                    $sessionId,
                );
                break;
            case 'navigation.session.updated':
                $session = $payload['session'] ?? null;
                if (is_array($session)) {
                    if (is_int($payload['edge'] ?? null)) {
                        $events[] = new ExecKernelEvent(
                            ExecKernelEventType::EDGE_SELECTED,
                            ['edge_id'=>$payload['edge']],
                            $timestamp,$sessionId,
                        );
                    }
                    $history = $session['history']['edges'] ?? [];
                    $context = $session['context'] ?? [];
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::SESSION_UPDATED,
                        [
                            'history' => $this->sanitizeEdgeList($history),
                            'context' => is_array($context) ? $context : [],
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'terminal.reached':
                $nodeId = $payload['node'] ?? null;
                $outputs = $payload['outputs'] ?? [];
                if ($this->isNumeric($nodeId)) {
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::TERMINAL_REACHED,
                        [
                            'node_id' => (int) $nodeId,
                            'outputs' => is_array($outputs) ? $outputs : [],
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
            case 'runtime.error_detected':
            case 'runtime.fatal_error':
                $error = $payload['error'] ?? [];
                if (is_array($error)) {
                    $events[] = new ExecKernelEvent(
                        ExecKernelEventType::ENGINE_ERROR,
                        [
                            'exception' => $this->resolveErrorException($payload, $error),
                            'message' => $error['message'] ?? null,
                            'context' => is_array($error['context'] ?? null) ? $error['context'] : [],
                        ],
                        $timestamp,
                        $sessionId,
                    );
                }
                break;
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $error
     */
    private function resolveErrorException(array $payload, array $error): string
    {
        $explicit = $payload['exception'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        $contextException = $error['context']['exception'] ?? null;
        if (is_string($contextException) && $contextException !== '') {
            return $contextException;
        }

        $code = $error['ek_code'] ?? null;
        if (is_string($code) && $code !== '') {
            return $code;
        }

        return 'unknown';
    }

    /**
     * @param array<int, mixed> $values
     */
    private function areNumeric(array $values): bool
    {
        foreach ($values as $value) {
            if (!$this->isNumeric($value)) {
                return false;
            }
        }

        return true;
    }

    private function isNumeric(mixed $value): bool
    {
        return is_int($value);
    }

    /**
     * @param array<int, mixed> $edges
     * @return array<int, int>
     */
    private function sanitizeEdgeList(mixed $edges): array
    {
        $result = [];
        if (!is_array($edges)) {
            return $result;
        }
        foreach ($edges as $edge) {
            if ($this->isNumeric($edge)) {
                $result[] = (int) $edge;
            }
        }

        return $result;
    }
}
