<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use PHPUnit\Framework\TestCase;

final class SessionPersistenceSerializerTest extends TestCase
{
    public function testRoundTripPreservesSessionStateAndMetadata(): void
    {
        $serializer = new SessionStatePersistenceSerializer();
        $state = new SessionState(
            'graph-xyz',
            7,
            new Context(['lang' => 'es', 'visited' => true]),
            new History([3, 4], [1, 7]),
            1700000000,
            1700000010,
            1700000010,
            '1.2.0',
            '2.0.0',
            flowId: 101,
        );

        $payload = $serializer->serialize(
            $state,
            graphCode: 'graph-xyz',
            engineVersion: '0.14.0',
            timeSnapshot: ['mode' => 'fixed', 'timestamp' => 1700000000],
        );

        self::assertSame('graph-xyz', $payload['graph_code']);
        self::assertSame(101, $payload['flow_id']);
        self::assertSame('0.14.0', $payload['engine_version']);
        self::assertSame(['mode' => 'fixed', 'timestamp' => 1700000000], $payload['time_snapshot']);
        self::assertSame([3, 4], $payload['history']['edges']);
        self::assertSame([1, 7], $payload['history']['nodes']);

        $rehydrated = $serializer->deserialize($payload);

        self::assertSame($state->flowId, $rehydrated->flowId);
        self::assertSame($state->currentNodeId, $rehydrated->currentNodeId);
        self::assertSame($state->context->all(), $rehydrated->context->all());
        self::assertSame($state->history->edges(), $rehydrated->history->edges());
        self::assertSame($state->history->nodes(), $rehydrated->history->nodes());
        self::assertSame($state->createdAt, $rehydrated->createdAt);
        self::assertSame($state->updatedAt, $rehydrated->updatedAt);
        self::assertSame($state->lastTransitionAt, $rehydrated->lastTransitionAt);
        self::assertSame($state->graphVersion, $rehydrated->graphVersion);
        self::assertSame($state->dslVersion, $rehydrated->dslVersion);
    }

    public function testNormalizeIso8601Timestamps(): void
    {
        $serializer = new SessionStatePersistenceSerializer();
        $payload = [
            'graph_code' => 'graph-iso',
            'flow_id' => 12,
            'current_node' => 4,
            'context' => [],
            'history' => ['edges' => [], 'nodes' => []],
            'created_at' => '2024-03-01T10:15:30+02:00',
            'updated_at' => '2024-03-01T10:15:50+02:00',
            'last_transition_at' => '2024-03-01T10:15:45+02:00',
        ];

        $state = $serializer->deserialize($payload);

        self::assertSame(1709280930, $state->createdAt);
        self::assertSame(1709280950, $state->updatedAt);
        self::assertSame(1709280945, $state->lastTransitionAt);
    }

    public function testGraphCodePrecedenceOverFlowId(): void
    {
        $serializer = new SessionStatePersistenceSerializer();
        $payload = [
            'graph_code' => 'graph-primary',
            'flow_id' => 999,
            'current_node' => 1,
            'context' => [],
            'history' => ['edges' => [], 'nodes' => []],
            'created_at' => 1,
            'updated_at' => 1,
            'last_transition_at' => 1,
        ];

        $normalized = $serializer->normalize($payload);

        self::assertSame('graph-primary', $normalized['graph_code']);
        self::assertSame(999, $normalized['flow_id']);
    }
}
