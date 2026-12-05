<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use ExecKernel\Domain\Engine\DateTimeEvaluator;

/**
 * Default export policy: operational metadata only. Never recursively walk
 * arbitrary business data or call user-defined string conversion.
 */
final class ObservationData
{
    private const IDS = [
        'flow_id','node_id','edge_id','node_from','node_to','from_node','to_node','from','to','current_node',
        'root_node_id','root_count','terminal_node_id','next_node','graph_id','trace_flags','event_sequence','observation_sequence','rule_index','http_status','status_code',
        'conditions_total','conditions_blocked','node_count','edge_count','nodes_count','edges_count','count','status','attempt','attempts',
        'created_at','updated_at','last_activity_at','observed_at','session_age','session_ttl','idle_age','idle_ttl','hard_expiration',
    ];
    private const NUMBERS = ['duration_ms','latency_ms','max_ms','elapsed_ms','size_bytes','max_bytes','payload_bytes','metric_value'];
    private const IDENTIFIERS = [
        'graph_code','graph_version','session_id','operation_id','operation_kind','observation_id','runtime_event_id',
        'event_id','canonical_event','event_phase','event_source','trace_id','span_id','correlation_id','traceId',
        'ek_code','error_code','severity','event','event_type','failed_event','rule','rule_type','exception','exception_class',
        'result','status','lang','channel','scheduler_instance_id','loader','method','metric_name',
    ];

    public static function fields(array $data): array
    {
        $out=[];
        foreach (self::IDS as $key) {
            $value=$data[$key] ?? null;
            if (is_int($value)) { $out[$key]=$value; }
        }
        foreach (self::NUMBERS as $key) {
            $value=$data[$key] ?? null;
            if ((is_int($value) || is_float($value)) && is_finite((float)$value)) { $out[$key]=$value; }
        }
        foreach (self::IDENTIFIERS as $key) {
            $value=$data[$key] ?? null;
            if (is_string($value) && $value!=='' && strlen($value)<=256
                && preg_match('//u',$value)===1 && preg_match('/[\x00-\x1f\x7f]/',$value)!==1) {
                $out[$key]=$value;
            }
        }
        foreach (['allowed','enabled','healthy','persisted','success','blocked','debug','terminal','result','trace_remote'] as $key) {
            if (is_bool($data[$key] ?? null)) { $out[$key]=$data[$key]; }
        }
        if (in_array($data['endpoint'] ?? null,[
            '/execkernel/session/start','/execkernel/session/next','/execkernel/session/resume','/execkernel/session/destroy',
        ],true)) { $out['endpoint']=$data['endpoint']; }
        // Reasons may be arbitrary plugin messages. Only known machine
        // reasons are safe by default.
        if (in_array($data['reason'] ?? null, [
            'ttl','idle_timeout','hard_deadline','session_expired','invalid_parameter','missing_parameter',
            'invalid_operator','invalid_rule_type','conflicting_aliases','inverted_range','session_age_inconsistent',
            'invalid_cron_expression','date_range_inconsistent','time_window_inconsistent','session_age_out_of_range',
            'condition_failed','context_value_mismatch','condition_evaluation_error','unknown_rule','invalid_timestamp',
        ],true)) {
            $out['reason']=$data['reason'];
        }
        foreach (['timestamp','ts','occurred_at','local_time'] as $key) {
            $value=$data[$key] ?? null;
            if (is_int($value)) { $out[$key]=$value; }
            elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?(?:Z|[+-]\d{2}:\d{2})$/D',$value)===1) {
                $out[$key]=$value;
            }
        }
        foreach (['ek_code','flow_id','graph_version','session_id','node_id','edge_id'] as $key) {
            if (array_key_exists($key,$data) && $data[$key]===null) { $out[$key]=null; }
        }
        if (is_array($data['languages'] ?? null) && array_is_list($data['languages']) && count($data['languages'])<=32) {
            $out['languages']=array_values(array_filter($data['languages'],static fn($lang)=>is_string($lang)
                && preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D',$lang)===1 && strlen($lang)<=32));
        }
        // Keep only fixed-shape state summaries, never history or context.
        foreach (['old_state','new_state','state','session'] as $key) {
            if (is_array($data[$key] ?? null)) {
                $state=array_intersect_key($data[$key],array_flip([
                    'node_id','current_node','graph_code','graph_version','flow_id','created_at','updated_at','last_activity_at',
                ]));
                $out[$key]=self::fields($state);
            }
        }
        return TraceIdentity::apply($out,$data);
    }

    public static function errorCode(mixed $code): string
    {
        if (!is_string($code) || preg_match('/^EK-[A-Z0-9]+(?:-[A-Z0-9]+)*$/D',strtoupper($code))!==1 || strlen($code)>96) {
            return 'EK-UNKNOWN';
        }
        return strtoupper($code);
    }

    public static function errorTimestamp(mixed $value): ?int
    {
        if (is_int($value)) { return $value; }
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$value)!==1) {
            return null;
        }
        return (new DateTimeEvaluator('UTC'))->toDateTime($value)?->getTimestamp();
    }
}
