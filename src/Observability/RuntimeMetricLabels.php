<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

/** Fixed label schema per built-in metric. No identifiers of individual operations. */
final class RuntimeMetricLabels
{
    private const DIMENSIONS=[
        RuntimeMetricNames::TRANSITION_COUNT=>['node_id','edge_id'],
        RuntimeMetricNames::NAVIGATION_SUCCESS=>['node_id','edge_id'],
        RuntimeMetricNames::NAVIGATION_BLOCKED=>['node_id','edge_id'],
        RuntimeMetricNames::NAVIGATION_ATTEMPTS=>['node_id','edge_id'],
        RuntimeMetricNames::TRANSITION_LATENCY_MS=>['edge_id'],
        RuntimeMetricNames::RENDER_LATENCY_MS=>['node_id'],
        RuntimeMetricNames::TERMINAL_REACHED=>['node_id'],
        RuntimeMetricNames::NODE_EXECUTION_TIME=>['node_id','edge_id'],
        RuntimeMetricNames::CONDITION_EVAL_TIME=>['edge_id','rule_type'],
        RuntimeMetricNames::PAYLOAD_BUILD_TIME=>['node_id'],
        RuntimeMetricNames::NODE_VISITS=>['node_id'],
        RuntimeMetricNames::NODE_TIME_SPENT_MS=>['node_id'],
        RuntimeMetricNames::EDGE_USAGE=>['edge_id','from_node','to_node'],
        RuntimeMetricNames::EDGE_BLOCKED=>['edge_id','rule_type'],
        RuntimeMetricNames::RULE_EVALUATIONS=>['edge_id','rule_type'],
        RuntimeMetricNames::RULE_BLOCKS=>['edge_id','rule_type'],
        RuntimeMetricNames::TIME_RULE_BLOCKS=>['rule','time_type'],
        RuntimeMetricNames::TIME_RULE_EVALUATIONS=>['rule','edge_id'],
        RuntimeMetricNames::TIME_RULE_BLOCKED=>['rule','edge_id'],
        RuntimeMetricNames::TIME_RULE_TYPE=>['rule'],
        RuntimeMetricNames::SESSION_STARTED=>['lang'],
        RuntimeMetricNames::SESSION_RESTORED=>['lang'],
        RuntimeMetricNames::SESSION_COMPLETED=>['terminal_node_id'],
        RuntimeMetricNames::SESSION_EXPIRATION_OBSERVED=>['reason'],
        RuntimeMetricNames::SESSION_ERRORS=>['error_code'],
        RuntimeMetricNames::SESSION_DURATION_SECONDS=>[],
        RuntimeMetricNames::SESSION_ACTIVE=>[],
        RuntimeMetricNames::CONCURRENCY_ERRORS=>['error_code'],
        RuntimeMetricNames::ENGINE_ERRORS=>['error_code'],
        RuntimeMetricNames::CYCLE_BREAKER_TRIGGERS=>['edge_id'],
        RuntimeMetricNames::INVALID_TRANSITIONS=>['node_id','edge_id'],
        RuntimeMetricNames::LOADER_LATENCY_SECONDS=>['loader'],
        RuntimeMetricNames::LOADER_NODES_TOTAL=>['loader'],
        RuntimeMetricNames::LOADER_EDGES_TOTAL=>['loader'],
        RuntimeMetricNames::LOADER_GRAPH_INVALID_TOTAL=>['loader','ek_code'],
        RuntimeMetricNames::LOADER_CHECKSUM_MISMATCH_TOTAL=>['loader'],
        RuntimeMetricNames::SCHEDULER_TICK=>['scheduler_instance_id'],
        RuntimeMetricNames::SCHEDULER_TASK=>['scheduler_instance_id'],
        RuntimeMetricNames::SCHEDULER_TASK_FAILED=>['scheduler_instance_id'],
        RuntimeMetricNames::SCHEDULER_LATENCY_SECONDS=>['scheduler_instance_id'],
    ];

    public static function graph(array $data):array
    {
        return [
            'graph_code'=>self::identifier($data['graph_code'] ?? null),
            'graph_version'=>self::identifier($data['graph_version'] ?? null),
        ];
    }

    public static function labels(string $name,array $data):?array
    {
        if (!array_key_exists($name,self::DIMENSIONS)) { return null; }
        $labels=self::graph($data);
        foreach (['graph_code','graph_version'] as $identity) {
            if (isset($data[$identity]) && $data[$identity]!=='' && $labels[$identity]==='') {
                return null; // invalid identity must not pollute the unknown bucket
            }
        }
        foreach (self::DIMENSIONS[$name] as $field) {
            $value=$data[$field] ?? null;
            if ($field==='node_id'||$field==='edge_id'||$field==='from_node'||$field==='to_node'||$field==='terminal_node_id') {
                $labels[$field]=is_int($value)?$value:'';
            } elseif ($field==='reason') {
                $labels[$field]=in_array($value,['ttl','idle_timeout','hard_deadline'],true)?$value:'unknown';
            } else {
                $labels[$field]=self::identifier($value);
            }
        }
        ksort($labels);
        return $labels;
    }

    private static function identifier(mixed $value):string
    {
        return is_string($value)&&strlen($value)<=128&&preg_match('//u',$value)===1
            && preg_match('/[\x00-\x1f\x7f]/',$value)!==1 ? $value:'';
    }
}
