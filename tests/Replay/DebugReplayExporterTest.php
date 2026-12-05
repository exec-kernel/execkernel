<?php

declare(strict_types=1);

use ExecKernel\Replay\DebugReplayExporter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Runtime/bootstrap.php';
require_once __DIR__ . '/../../src/Replay/DebugReplayExporter.php';

final class DebugReplayExporterTest extends TestCase
{
    public function testExportsFullReplayPayload(): void
    {
        $exporter = new DebugReplayExporter();
        $payload = $this->buildReplayPayload();

        $export = $exporter->export($payload);

        self::assertSame('1.0', $export['version']);
        self::assertSame('engine-1.2.3', $export['engine_version']);
        self::assertSame('graph-main', $export['graph_code']);
        self::assertSame(42, $export['flow_id']);
        self::assertSame(1700000000, $export['session']['initial_min_state']['timestamp']);
        self::assertCount(2, $export['session']['steps']);
        self::assertSame('context_value', $export['session']['steps'][0]['evaluated_conditions'][0]['rule']);
        self::assertSame(3, $export['session']['final']['node_id']);
    }

    public function testExportsPartialReplayByStepAndRange(): void
    {
        $exporter = new DebugReplayExporter();
        $payload = $this->buildReplayPayload();

        $singleStepExport = $exporter->export($payload, step: 1);
        self::assertCount(1, $singleStepExport['session']['steps']);
        self::assertSame(1, $singleStepExport['session']['steps'][0]['step_number']);

        $rangeExport = $exporter->export($payload, rangeStart: 0, rangeEnd: 1);
        self::assertCount(2, $rangeExport['session']['steps']);
        self::assertSame(0, $rangeExport['session']['steps'][0]['step_number']);
        self::assertSame(1, $rangeExport['session']['steps'][1]['step_number']);
    }

    public function testNormalizesIsoTimestampsAndConsistentAliases(): void
    {
        $exporter = new DebugReplayExporter();
        $payload = $this->buildReplayPayload();
        $payload['graph_code'] = 'graph-root';
        $payload['flow_id'] = '128';
        $payload['session']['graph_code'] = 'graph-root';
        $payload['session']['flow_id'] = 128;
        $payload['session']['initial_min_state']['timestamp'] = '2024-01-01T00:00:00+00:00';
        $payload['session']['steps'][0]['timestamp'] = '2024-01-01T00:00:10Z';
        $payload['session']['steps'][1]['timestamp'] = '2024-01-01T00:00:11Z';

        $export = $exporter->export($payload);

        self::assertSame('graph-root', $export['graph_code']);
        self::assertSame('graph-root', $export['session']['graph_code']);
        self::assertSame(128, $export['flow_id']);
        self::assertSame(1704067200, $export['session']['initial_min_state']['timestamp']);
        self::assertSame(1704067210, $export['session']['steps'][0]['timestamp']);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReplayPayload(): array
    {
        return [
            'version' => '1.0',
            'engine_version' => 'engine-1.2.3',
            'graph_code' => 'graph-main',
            'flow_id' => 42,
            'graph_version' => '2025-01-01',
            'session' => [
                'session_id' => 'session-123',
                'graph_code' => 'graph-main',
                'flow_id' => 42,
                'initial_min_state' => [
                    'node_id' => 1,
                    'context' => ['status' => 'new'],
                    'timestamp' => 1700000000,
                ],
                'steps' => [
                    [
                        'step_number' => 0,
                        'node_before' => 1,
                        'available_edges' => [10],
                        'evaluated_conditions' => [
                            [
                                'edge_id' => 10,
                                'rule' => 'context_value',
                                'rule_class' => 'ContextValueRule',
                                'result' => true,
                                'details' => ['key' => 'status', 'value' => 'new'],
                            ],
                        ],
                        'selected_edge' => 10,
                        'edge_block_reason' => null,
                        'node_after' => 2,
                        'context_diff' => ['status' => 'updated'],
                        'timestamp' => 1700000001,
                    ],
                    [
                        'step_number' => 1,
                        'node_before' => 2,
                        'available_edges' => [20],
                        'evaluated_conditions' => [
                            [
                                'edge_id' => 20,
                                'rule' => 'visited_node',
                                'rule_class' => 'VisitedNodeRule',
                                'result' => true,
                                'details' => ['node_id' => 1],
                            ],
                        ],
                        'selected_edge' => 20,
                        'edge_block_reason' => null,
                        'node_after' => 3,
                        'context_diff' => ['status' => 'done'],
                        'timestamp' => 1700000002,
                    ],
                ],
                'final' => [
                    'node_id' => 3,
                    'outputs' => [
                        ['type' => 'redirect', 'url' => 'https://example.com/done'],
                    ],
                ],
            ],
        ];
    }
}
