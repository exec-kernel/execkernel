<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Observability\ObservationData;

/** A separate diagnostic namespace; never feeds canonical business counters. */
final class FlowEventsMonitorTelemetrySink implements MonitorTelemetrySinkInterface
{
    public function __construct(private readonly FlowEventsDispatcher $dispatcher) {}

    private static function safe(array $data):array
    {
        $result=ObservationData::fields($data);
        // No individual session/operation/trace IDs in monitor aggregation.
        foreach (['session_id','operation_id','observation_id','runtime_event_id','trace_id','span_id','trace_flags','trace_remote','flow_id','state','old_state','new_state','session'] as $key) {
            unset($result[$key]);
        }
        foreach (['percentile','type','scope'] as $key) {
            $value=$data[$key]??null;
            if (is_string($value)&&strlen($value)<=32&&preg_match('/^[a-z0-9_.-]+$/D',$value)===1) { $result[$key]=$value; }
        }
        foreach (['node_a','node_b','visits','cycles','repetitions','window_seconds','interval_seconds','samples',
            'resolved_stays','resolved_starts','completed','evaluations','blocks','error_count','total_count'] as $key) {
            if (is_int($data[$key]??null)) { $result[$key]=$data[$key]; }
        }
        foreach (['baseline_ms','threshold_ms','percentile_ms','block_ratio','expiry_ratio','baseline_ratio','observed_completion_ratio',
            'baseline_rate','error_rate','average_declared_conditions'] as $key) {
            $value=$data[$key]??null;
            if ((is_int($value)||is_float($value))&&is_finite((float)$value)) { $result[$key]=$value; }
        }
        if (is_array($data['nodes']??null)&&array_is_list($data['nodes'])&&count($data['nodes'])<=8
            &&count(array_filter($data['nodes'],'is_int'))===count($data['nodes'])) { $result['nodes']=$data['nodes']; }
        return $result;
    }

    public function emitEvent(string $eventName,array $payload=[]):void
    {
        if (preg_match('/^EK:monitor\.[a-z0-9_.-]{1,80}$/D',$eventName)!==1) { return; }
        try { $this->dispatcher->dispatchMonitorEvent($eventName,self::safe($payload)); } catch (\Throwable) {}
    }

    public function recordMetric(string $metricName,float|int $value,array $labels=[]):void
    {
        if (preg_match('/^ek_monitor_[a-z0-9_]{1,80}$/D',$metricName)!==1||!is_finite((float)$value)) { return; }
        $raw=$labels;
        $labels=array_intersect_key(self::safe($raw),array_flip(['graph_code','graph_version','event','node_id','edge_id','rule',
            'percentile','type','node_a','node_b']));
        foreach (['graph_version','node_id','edge_id'] as $field) {
            if (($raw[$field]??null)==='') { $labels[$field]=''; }
        }
        // Empty dimension is explicit, not silently a different schema.
        ksort($labels);
        $this->emitRawMetric($metricName,$value,$labels);
    }

    private function emitRawMetric(string $name,float|int $value,array $labels):void
    {
        try {
            $this->dispatcher->dispatchMonitorEvent('EK:monitor.metric',[
                'name'=>$name,'value'=>$value,'labels'=>$labels,
            ]+array_intersect_key($labels,array_flip(['graph_code','graph_version'])));
        } catch (\Throwable) {}
    }

    public function log(string $level,string $message,array $context=[]):void
    {
        if (!in_array($level,['debug','info','notice','warning','error','critical','alert','emergency'],true)) { return; }
        try {
            $this->dispatcher->dispatchMonitorEvent('EK:monitor.log',[
                'level'=>$level,'message'=>'Monitor observation','context'=>self::safe($context),
            ]);
        } catch (\Throwable) {}
    }
}
