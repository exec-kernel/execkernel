<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;

/** Single projection of canonical runtime events, plus unique direct measurements. */
final class RuntimeMetricsListener implements RuntimeEventListenerInterface
{
    private static ?\WeakMap $shared=null;
    private MetricsAdapterInterface $collector;
    private MetricSeriesBudget $budget;
    private array $activeSessions=[];
    private array $activeCounts=[];
    private int $untrackedSessions=0;

    public function __construct(?MetricsAdapterInterface $collector=null,int $maxSeriesPerMetric=1024,
        private readonly int $maxTrackedSessions=4096)
    {
        if ($maxTrackedSessions<1) { throw new \InvalidArgumentException('Invalid tracked session limit.'); }
        $this->collector=$collector ?? new NullRuntimeMetricsCollector();
        $this->budget=new MetricSeriesBudget($maxSeriesPerMetric);
    }

    public static function install(FlowEventsDispatcher $dispatcher,MetricsAdapterInterface $collector):void
    {
        if ($collector instanceof NullRuntimeMetricsCollector || $dispatcher->metricProjection($collector)!==null) {
            return;
        }
        (new self($collector))->subscribe($dispatcher);
    }

    public function subscribe(FlowEventsDispatcher $dispatcher):void
    {
        self::$shared??=new \WeakMap();
        $existing=(self::$shared[$this->collector] ?? null)?->get();
        if ($existing!==null && $existing!==$this) {
            $existing->subscribe($dispatcher);
            return;
        }
        if (!$dispatcher->claimMetricProjection($this->collector,$this)) { return; }
        self::$shared[$this->collector]=\WeakReference::create($this);
        foreach ([
            'navigation.start','navigation.session.updated','navigation.end','payload.build',
            'runtime.session_started','runtime.session_resumed','runtime.session_finished','runtime.session_expired',
            'runtime.node_time_spent','terminal.reached','navigation.condition.pass','navigation.condition.fail',
            'navigation.cycle.detected','runtime.error_detected','runtime.fatal_error',
            'graph.load.complete','graph_checksum_mismatch','graph_invalid',
            'SCHED.CRON.TRIGGER_FIRED','SCHED.TASK.ENQUEUED','SCHED.ERROR.TASK_FAILED','SCHED.TASK.COMPLETED',
        ] as $name) {
            $dispatcher->on($name,fn(array $p)=>$this->project($name,$p));
        }
    }

    public function droppedSeries():int { return $this->budget->dropped(); }
    public function untrackedSessions():int { return $this->untrackedSessions; }
    public function trackedSessions():int { return count($this->activeSessions); }

    /** Measurement already prepared by the owner of the measured operation. */
    public function measure(string $name,float|int $value,array $data,bool $histogram=false):void
    {
        if (!is_finite((float)$value)||$value<0 || (!$histogram && !is_int($value))) { return; }
        $labels=RuntimeMetricLabels::labels($name,$data);
        if ($labels===null || !$this->budget->admits($name,$labels)) { return; }
        try {
            if ($histogram) { $this->collector->observeHistogram($name,(float)$value,$labels); }
            else { $this->collector->incrementCounter($name,$labels,$value); }
        } catch (\Throwable) {}
    }

    private function count(string $name,array $data,int $value=1):void
    {
        $this->measure($name,$value,$data);
    }

    private function duration(string $name,array $data,mixed $value,float $scale=1.0):void
    {
        if (is_int($value)||is_float($value)) {
            $this->measure($name,$value*$scale,$data,true);
        }
    }

    private function project(string $event,array $p):void
    {
        if (isset($p['canonical_event']) && $p['canonical_event']!==$event) { return; }
        $session=is_array($p['session'] ?? null)?$p['session']:[];
        $p['graph_code']??=$session['graph_code'] ?? null;
        $p['graph_version']??=$session['graph_version'] ?? null;
        $node=$p['node_id'] ?? $p['node'] ?? null;
        $edge=$p['edge_id'] ?? $p['edge'] ?? null;
        $node=is_int($node)?$node:null;
        $edge=is_int($edge)?$edge:null;
        switch ($event) {
            case 'navigation.start':
                if (is_int($p['selected_edge'] ?? null)) {
                    $this->count(RuntimeMetricNames::NAVIGATION_ATTEMPTS,array_replace($p,[
                        'node_id'=>$p['current_node'] ?? null,'edge_id'=>$p['selected_edge'],
                    ]));
                }
                break;
            case 'navigation.session.updated':
                if ($edge===null || !is_int($p['from_node'] ?? null) || !is_int($p['to_node'] ?? null)) { break; }
                $transition=array_replace($p,['node_id'=>$p['from_node'],'edge_id'=>$edge]);
                $this->count(RuntimeMetricNames::TRANSITION_COUNT,$transition);
                $this->count(RuntimeMetricNames::NAVIGATION_SUCCESS,$transition);
                $this->count(RuntimeMetricNames::EDGE_USAGE,$transition);
                $this->count(RuntimeMetricNames::NODE_VISITS,array_replace($p,['node_id'=>$p['to_node']]));
                if (is_bool($p['terminal'] ?? null)) { $this->track($p,!$p['terminal']); }
                break;
            case 'navigation.end':
                if ($edge!==null) {
                    $this->duration(RuntimeMetricNames::TRANSITION_LATENCY_MS,$p+['edge_id'=>$edge],$p['latency_ms'] ?? null);
                    $this->duration(RuntimeMetricNames::NODE_EXECUTION_TIME,array_replace($p,[
                        'edge_id'=>$edge,'node_id'=>$p['from_node'] ?? null,
                    ]),$p['latency_ms'] ?? null);
                }
                break;
            case 'payload.build':
                if ($node!==null) {
                    $this->duration(RuntimeMetricNames::RENDER_LATENCY_MS,$p+['node_id'=>$node],$p['duration_ms'] ?? null);
                    $this->duration(RuntimeMetricNames::PAYLOAD_BUILD_TIME,$p+['node_id'=>$node],$p['duration_ms'] ?? null);
                }
                break;
            case 'runtime.session_started':
                $this->count(RuntimeMetricNames::SESSION_STARTED,$p);
                if ($node!==null) { $this->count(RuntimeMetricNames::NODE_VISITS,$p+['node_id'=>$node]); }
                $this->track($p,($p['payload_type'] ?? null)!=='terminal');
                break;
            case 'runtime.session_resumed':
                $this->count(RuntimeMetricNames::SESSION_RESTORED,$p);
                $this->track($p,($p['payload_type'] ?? null)==='node');
                break;
            case 'runtime.session_finished':
                if ($node!==null) {
                    $this->count(RuntimeMetricNames::SESSION_COMPLETED,$p+['terminal_node_id'=>$node]);
                }
                $this->track($p,false);
                $created=$session['created_at'] ?? null;
                $updated=$session['updated_at'] ?? null;
                if (is_int($created)&&is_int($updated)&&$updated>=$created) {
                    $this->duration(RuntimeMetricNames::SESSION_DURATION_SECONDS,$p,$updated-$created);
                }
                break;
            case 'runtime.session_expired':
                $this->count(RuntimeMetricNames::SESSION_EXPIRATION_OBSERVED,$p);
                $this->track($p,false);
                break;
            case 'runtime.node_time_spent':
                if ($node!==null) {
                    $this->duration(RuntimeMetricNames::NODE_TIME_SPENT_MS,$p+['node_id'=>$node],
                        $p['duration_ms'] ?? $p['time_spent_ms'] ?? null);
                }
                break;
            case 'terminal.reached':
                if ($node!==null) { $this->count(RuntimeMetricNames::TERMINAL_REACHED,$p+['node_id'=>$node]); }
                break;
            case 'navigation.condition.pass':
            case 'navigation.condition.fail':
                $rule=$p['rule'] ?? null;
                if ($edge===null || !is_string($rule) || $rule==='') { break; }
                $blocked=$event==='navigation.condition.fail';
                $labels=array_replace($p,['node_id'=>$node,'edge_id'=>$edge,'rule_type'=>$rule]);
                $this->count(RuntimeMetricNames::RULE_EVALUATIONS,$labels);
                if ($blocked) {
                    $this->count(RuntimeMetricNames::RULE_BLOCKS,$labels);
                    if (in_array($p['operation_kind'] ?? null,['choose','navigate'],true)) {
                        $this->count(RuntimeMetricNames::EDGE_BLOCKED,$labels);
                        $this->count(RuntimeMetricNames::NAVIGATION_BLOCKED,$labels);
                    }
                }
                $family=match($rule) {
                    'time_window','time_range'=>'window','session_age'=>'age','weekday'=>'weekday',
                    'absolute','date_equals','date_before','date_after','date_range','time','cron'=>'absolute',
                    default=>null,
                };
                if ($family!==null) {
                    $time=array_replace($labels,['rule'=>$rule,'time_type'=>$family]);
                    $this->count(RuntimeMetricNames::TIME_RULE_EVALUATIONS,$time);
                    $this->count(RuntimeMetricNames::TIME_RULE_TYPE,array_replace($time,['rule'=>$family]));
                    if ($blocked) {
                        $this->count(RuntimeMetricNames::TIME_RULE_BLOCKED,$time);
                        $this->count(RuntimeMetricNames::TIME_RULE_BLOCKS,$time);
                    }
                }
                break;
            case 'navigation.cycle.detected':
                if ($edge!==null) { $this->count(RuntimeMetricNames::CYCLE_BREAKER_TRIGGERS,$p+['edge_id'=>$edge]); }
                break;
            case 'runtime.error_detected':
            case 'runtime.fatal_error':
                $error=is_array($p['error'] ?? null)?$p['error']:[];
                $code=ObservationData::errorCode($error['ek_code'] ?? null);
                $this->count(RuntimeMetricNames::ENGINE_ERRORS,$p+['error_code'=>$code]);
                if (is_string($p['session_id'] ?? null) && $p['session_id']!=='') {
                    $this->count(RuntimeMetricNames::SESSION_ERRORS,$p+['error_code'=>$code]);
                }
                break;
            case 'graph.load.complete':
                $this->duration(RuntimeMetricNames::LOADER_LATENCY_SECONDS,$p,$p['duration_ms'] ?? null,0.001);
                foreach (['nodes_count'=>RuntimeMetricNames::LOADER_NODES_TOTAL,'edges_count'=>RuntimeMetricNames::LOADER_EDGES_TOTAL] as $key=>$name) {
                    if (is_int($p[$key] ?? null)&&$p[$key]>=0) { $this->count($name,$p,$p[$key]); }
                }
                break;
            case 'graph_checksum_mismatch':
                $this->count(RuntimeMetricNames::LOADER_CHECKSUM_MISMATCH_TOTAL,$p);
                break;
            case 'graph_invalid':
                $this->count(RuntimeMetricNames::LOADER_GRAPH_INVALID_TOTAL,$p);
                break;
            default:
                if (($p['event_source'] ?? null)!=='scheduler') { break; }
                $context=is_array($p['context'] ?? null)?$p['context']:[];
                if ($event==='SCHED.CRON.TRIGGER_FIRED') {
                    $this->count(RuntimeMetricNames::SCHEDULER_TICK,$p);
                } elseif ($event==='SCHED.TASK.ENQUEUED') {
                    $this->count(RuntimeMetricNames::SCHEDULER_TASK,$p);
                } elseif ($event==='SCHED.ERROR.TASK_FAILED') {
                    $this->count(RuntimeMetricNames::SCHEDULER_TASK_FAILED,$p);
                }
                $this->duration(RuntimeMetricNames::SCHEDULER_LATENCY_SECONDS,$p,
                    $context['duration_ms'] ?? $context['latency_ms'] ?? null,0.001);
        }
    }

    /** Gauge = distinct sessions observed active in this listener, not a store census. */
    private function track(array $p,bool $active):void
    {
        $graph=RuntimeMetricLabels::graph($p);
        $sid=$p['session_id'] ?? null;
        if ($graph['graph_code']==='' || !is_string($sid) || $sid==='' || strlen($sid)>256) { return; }
        $key=hash('sha256',serialize([$graph['graph_code'],$sid]));
        $labels=RuntimeMetricLabels::labels(RuntimeMetricNames::SESSION_ACTIVE,$p);
        if ($labels===null) { return; }
        $bucket=serialize($labels);
        $old=$this->activeSessions[$key] ?? null;
        if ($old!==null && (!$active || $old!==$bucket)) {
            unset($this->activeSessions[$key]);
            $this->activeCounts[$old]--;
            $this->gauge(unserialize($old,['allowed_classes'=>false]),$this->activeCounts[$old]);
            if ($this->activeCounts[$old]===0) { unset($this->activeCounts[$old]); }
        }
        if (!$active) {
            if ($old===null) { $this->gauge($labels,$this->activeCounts[$bucket] ?? 0); }
            return;
        }
        if ($old===$bucket) { return; }
        if (count($this->activeSessions)>=$this->maxTrackedSessions || !$this->budget->admits(RuntimeMetricNames::SESSION_ACTIVE,$labels)) {
            if ($this->untrackedSessions<PHP_INT_MAX) { ++$this->untrackedSessions; }
            return;
        }
        $this->activeSessions[$key]=$bucket;
        $this->activeCounts[$bucket]=($this->activeCounts[$bucket] ?? 0)+1;
        $this->gauge($labels,$this->activeCounts[$bucket]);
    }

    private function gauge(array $labels,int $value):void
    {
        if (!$this->budget->admits(RuntimeMetricNames::SESSION_ACTIVE,$labels)) { return; }
        try { $this->collector->setGauge(RuntimeMetricNames::SESSION_ACTIVE,(float)$value,$labels); }
        catch (\Throwable) {}
    }
}
