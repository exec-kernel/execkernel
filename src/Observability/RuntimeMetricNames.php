<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

final class RuntimeMetricNames
{
    public const TRANSITION_COUNT = 'ek_navigation_total';
    public const NAVIGATION_SUCCESS = 'ek_navigation_success_total';
    public const NAVIGATION_ATTEMPTS = 'ek_navigation_attempts_total';
    public const NAVIGATION_BLOCKED = 'ek_navigation_blocked_total';
    public const TRANSITION_LATENCY_MS = 'ek_navigation_latency_ms';
    public const RENDER_LATENCY_MS = 'ek_render_latency_ms';
    public const TERMINAL_REACHED = 'ek_terminal_reached_total';
    public const NODE_EXECUTION_TIME = 'node_execution_time';
    public const CONDITION_EVAL_TIME = 'condition_eval_time';
    public const PAYLOAD_BUILD_TIME = 'payload_build_time';
    public const SESSION_WRITE_TIME = 'session_write_time';
    public const SESSION_READ_TIME = 'session_read_time';

    public const NODE_VISITS = 'ek_graph_node_visits_total';
    public const NODE_TIME_SPENT_MS = 'ek_graph_node_time_spent_ms';
    public const EDGE_USAGE = 'ek_graph_edge_usage_total';
    public const EDGE_BLOCKED = 'ek_graph_edge_blocked_total';

    public const RULE_EVALUATIONS = 'ek_rule_evaluations_total';
    public const RULE_BLOCKS = 'ek_rule_blocks_total';
    public const TIME_RULE_BLOCKS = 'ek_time_rule_blocks_total';
    public const TIME_RULE_EVALUATIONS = 'ek_time_rule_evaluations_total';
    public const TIME_RULE_BLOCKED = 'ek_time_rule_blocked_total';
    public const TIME_RULE_TYPE = 'ek_time_rule_type_total';

    public const SESSION_STARTED = 'ek_session_started_total';
    public const SESSION_RESTORED = 'ek_session_resumed_total';
    public const SESSION_COMPLETED = 'ek_session_finished_total';
    public const SESSION_EXPIRATION_OBSERVED = 'ek_session_expiration_observed_total';
    public const SESSION_ERRORS = 'ek_session_errors_total';
    public const SESSION_DURATION_SECONDS = 'ek_session_duration_seconds';
    public const SESSION_ACTIVE = 'ek_session_active_total';
    public const CONCURRENCY_ERRORS = 'ek_concurrency_errors_total';

    public const ENGINE_ERRORS = 'ek_engine_errors_total';
    public const CYCLE_BREAKER_TRIGGERS = 'ek_cycles_blocked_total';
    public const INVALID_TRANSITIONS = 'ek_invalid_transitions_total';

    public const LOADER_LATENCY_SECONDS = 'ek_graph_load_seconds';
    public const LOADER_NODES_TOTAL = 'ek_graph_nodes_total';
    public const LOADER_EDGES_TOTAL = 'ek_graph_edges_total';
    public const LOADER_GRAPH_INVALID_TOTAL = 'ek_graph_invalid_total';
    public const LOADER_CHECKSUM_MISMATCH_TOTAL = 'ek_graph_checksum_mismatch_total';

    public const SCHEDULER_TICK = 'ek_scheduler_tick_total';
    public const SCHEDULER_TASK = 'ek_scheduler_task_total';
    public const SCHEDULER_TASK_FAILED = 'ek_scheduler_task_failed_total';
    public const SCHEDULER_LATENCY_SECONDS = 'ek_scheduler_latency_seconds';
}
