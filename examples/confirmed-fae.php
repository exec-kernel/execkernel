<?php

declare(strict_types=1);

use ExecKernel\Application\Analytics\FlowAnalyticsEvent;

/**
 * Illustrative adapter projection, NOT registered or called by the engine.
 * Pass a confirmed result notification (after persistence if applicable)
 * and a pseudonym resolved by the consumer for its actual session ID.
 * An event-phase flag alone does not establish persistence.
 */
function exampleConfirmedFae(string $name, array $event, string $pseudonym): ?FlowAnalyticsEvent
{
    if (($event['event_phase'] ?? null) !== 'result'
        || ($event['canonical_event'] ?? null) !== $name
        || !is_string($event['session_id'] ?? null)
        || $event['session_id'] === ''
        || !is_int($event['flow_id'] ?? null)
        || !is_int($event['timestamp'] ?? null)
        || !is_string($event['graph_code'] ?? null)
        || $event['graph_code'] === ''
    ) {
        return null;
    }

    $edge = null;
    switch ($name) {
        case 'session.created':
            $type = 'flow_start';
            $node = $event['session']['current_node'] ?? null;
            break;
        case 'engine.transitioned':
            $type = 'edge_selected';
            $node = $event['from_node'] ?? null;
            $edge = $event['edge'] ?? null;
            if (!is_int($edge)) {
                return null;
            }
            break;
        case 'terminal.reached':
            $type = 'flow_end';
            $node = $event['node'] ?? null;
            break;
        default:
            return null;
    }

    if (!is_int($node)) {
        return null;
    }

    return new FlowAnalyticsEvent(
        sessionId: $pseudonym,
        flowId: $event['flow_id'],
        eventType: $type,
        nodeId: $node,
        edgeId: $edge,
        context: [],
        metadata: ['graphCode' => $event['graph_code']],
        timestamp: (new DateTimeImmutable('@' . $event['timestamp'])),
    );
}
