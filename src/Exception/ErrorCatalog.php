<?php

declare(strict_types=1);

namespace ExecKernel\Exception;

final class ErrorCatalog
{
    /**
     * @return array<string, array{message: string, severity: string, hint?: string}>
     */
    public static function get(): array
    {
        return [
            'EK-API-001' => [
                'message' => 'Invalid request.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-002' => [
                'message' => 'Missing required parameter.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-003' => [
                'message' => 'Unauthorized.',
                'severity' => 'BLOCKER',
            ],
            'EK-API-004' => [
                'message' => 'Flow not found.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-001' => [
                'message' => 'Incomplete or inconsistent session data for replay.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-002' => [
                'message' => 'Incompatible engine version for replay.',
                'severity' => 'BLOCKER',
            ],
            'EK-REPLAY-003' => [
                'message' => 'Non-deterministic rule detected during replay.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-VERSION-100' => [
                'message' => 'Incompatible SDK/API version.',
                'severity' => 'BLOCKER',
            ],
            'EK-VALID-001' => [
                'message' => 'General validation error.',
                'severity' => 'FATAL',
            ],
            'EK-VALID-002' => [
                'message' => 'Inconsistent graph structure.',
                'severity' => 'FATAL',
            ],
            'EK-VALID-003' => [
                'message' => 'Strict validation failed.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-001' => [
                'message' => 'The graph has no root node.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-002' => [
                'message' => 'The graph has multiple root nodes.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-003' => [
                'message' => 'Duplicate node in the graph.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-004' => [
                'message' => 'Duplicate edge in the graph.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-005' => [
                'message' => 'Duplicate edge between nodes.',
                'severity' => 'FATAL',
            ],
            'EK-CYCLE-002' => [
                'message' => 'Direct self-loop detected in the graph.',
                'severity' => 'BLOCKER',
            ],
            'EK-CYCLE-003' => [
                'message' => 'Infinite loop risk detected.',
                'severity' => 'BLOCKER',
            ],
            'EK-GRAPH-006' => [
                'message' => 'Edge points to a nonexistent node.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-007' => [
                'message' => 'Terminal node has outgoing edges.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-008' => [
                'message' => 'Node is unreachable from the root.',
                'severity' => 'FATAL',
            ],
            'EK-GRAPH-060' => [
                'message' => 'Graph or DSL version is incompatible with the engine.',
                'severity' => 'FATAL',
            ],
            'EK-SELECT-001' => [
                'message' => 'Invalid edge selection for the current state.',
                'severity' => 'BLOCKER',
            ],
            'EK-SELECT-002' => [
                'message' => 'Target node does not match.',
                'severity' => 'BLOCKER',
            ],
            'EK-SELECT-003' => [
                'message' => 'No edge selected.',
                'severity' => 'BLOCKER',
            ],
            'EK-RULE-001' => [
                'message' => 'Unknown rule type.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-002' => [
                'message' => 'Malformed rule.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-003' => [
                'message' => 'Edge conditions not satisfied.',
                'severity' => 'BLOCKER',
            ],
            'EK-RULE-004' => [
                'message' => 'Condition references a nonexistent edge.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-006' => [
                'message' => 'Rule circuit breaker is open.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-021' => [
                'message' => 'Sandbox execution failed.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-RULE-022' => [
                'message' => 'Sandbox returned an invalid value.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-FATAL-003' => [
                'message' => 'Sandbox unavailable.',
                'severity' => 'FATAL',
            ],
            'EK-CYCLE-001' => [
                'message' => 'This edge has already been used in the session.',
                'severity' => 'BLOCKER',
            ],
            'EK-META-001' => [
                'message' => 'Duplicate metadata for the node and language.',
                'severity' => 'WARNING',
            ],
            'EK-META-002' => [
                'message' => 'Duplicate label for the edge and language.',
                'severity' => 'WARNING',
            ],
            'EK-META-003' => [
                'message' => 'Unrecognized language.',
                'severity' => 'WARNING',
            ],
            'EK-META-004' => [
                'message' => 'Required metadata unavailable.',
                'severity' => 'WARNING',
            ],
            'EK-WARN-033' => [
                'message' => 'Deprecated element detected during export or import.',
                'severity' => 'WARNING',
            ],
            'EK-OUTPUT-001' => [
                'message' => 'Non-terminal node has defined outputs.',
                'severity' => 'FATAL',
            ],
            'EK-OUTPUT-002' => [
                'message' => 'Invalid or undefined output.',
                'severity' => 'FATAL',
            ],
            'EK-SESSION-001' => [
                'message' => 'Session not found.',
                'severity' => 'BLOCKER',
            ],
            'EK-SESSION-002' => [
                'message' => 'Session state is corrupted.',
                'severity' => 'FATAL',
            ],
            'EK-SESSION-003' => [
                'message' => 'Context key unavailable.',
                'severity' => 'BLOCKER',
            ],
            'EK-STATE-004' => [
                'message' => 'Cannot continue from a terminal node.',
                'severity' => 'BLOCKER',
            ],
            'EK-STATE-007' => [
                'message' => 'SessionState persistence conflict.',
                'severity' => 'BLOCKER',
            ],
            'EK-LOADER-001' => [
                'message' => 'Invalid ArrayGraphLoader.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-002' => [
                'message' => 'SQL loader query failed.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-003' => [
                'message' => 'Broken or incompatible SQL schema.',
                'severity' => 'FATAL',
            ],
            'EK-LOADER-004' => [
                'message' => 'Importer or DSL parsing error.',
                'severity' => 'FATAL',
            ],
            'EK-DSL-001' => [
                'message' => 'Invalid Time DSL syntax.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-002' => [
                'message' => 'Invalid Time DSL block header.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-003' => [
                'message' => 'Unclosed Time DSL block.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-004' => [
                'message' => 'Cannot combine cron with time window rules.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-005' => [
                'message' => 'Cron does not support additional rules.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-006' => [
                'message' => 'Invalid date range in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-007' => [
                'message' => 'Invalid time range in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-008' => [
                'message' => 'Invalid weekday in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-009' => [
                'message' => 'Invalid session age range in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-010' => [
                'message' => 'Unknown Time DSL expression.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-011' => [
                'message' => 'Invalid date in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-012' => [
                'message' => 'Invalid time in Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-DSL-013' => [
                'message' => 'Unknown edge for Time DSL.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-IMPORT-001' => [
                'message' => 'Node lacks a valid ID in the schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-002' => [
                'message' => 'Edge points to a nonexistent node in the schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-003' => [
                'message' => 'Unsupported rule type in the schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-004' => [
                'message' => 'Invalid terminal output in the schema.',
                'severity' => 'FATAL',
            ],
            'EK-IMPORT-005' => [
                'message' => 'Malformed JSON schema.',
                'severity' => 'FATAL',
            ],
            'EK-PERF-001' => [
                'message' => 'Node execution time exceeded.',
                'severity' => 'BLOCKER',
            ],
            'EK-PERF-002' => [
                'message' => 'Custom rule exceeded its time budget.',
                'severity' => 'BLOCKER',
            ],
            'EK-PERF-003' => [
                'message' => 'Payload exceeds the allowed size.',
                'severity' => 'BLOCKER',
            ],
            'EK-LOCK-001' => [
                'message' => 'Could not acquire the session lock.',
                'severity' => 'BLOCKER',
            ],
            'EK-RACE-001' => [
                'message' => 'Concurrent navigation detected.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-NAV-001' => [
                'message' => 'Invalid edge for the current node.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-NAV-002' => [
                'message' => 'Edge blocked by security conditions.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-CYC-001' => [
                'message' => 'Edge repeated in the session.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-CON-001' => [
                'message' => 'Invalid or failed rule.',
                'severity' => 'RULE_FAILURE',
            ],
            'EK-SEC-CTX-001' => [
                'message' => 'Invalid or forbidden context key.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-LOD-001' => [
                'message' => 'Invalid or corrupted graph structure.',
                'severity' => 'FATAL',
            ],
            'EK-SEC-SES-001' => [
                'message' => 'Session integrity check failed.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-001' => [
                'message' => 'Edge forbidden by the security policy.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-002' => [
                'message' => 'Maximum allowed depth exceeded.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-003' => [
                'message' => 'Allowed transition limit exceeded.',
                'severity' => 'BLOCKER',
            ],
            'EK-SEC-POL-004' => [
                'message' => 'Session size exceeds the allowed limit.',
                'severity' => 'BLOCKER',
            ],
            'EK-SYS-001' => [
                'message' => 'Unexpected error.',
                'severity' => 'FATAL',
            ],
            'EK-SYS-002' => [
                'message' => 'External dependency failure.',
                'severity' => 'FATAL',
            ],
            'EK-SYS-003' => [
                'message' => 'Serialization error.',
                'severity' => 'FATAL',
            ],
        ];
    }
}
