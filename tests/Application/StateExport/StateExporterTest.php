<?php

declare(strict_types=1);

use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../Runtime/bootstrap.php';
require_once __DIR__ . '/../../../src/Application/StateExport/StateExporter.php';

final class StateExporterTest extends TestCase
{
    public function testExportsFullStateWithMetadataAndAvailableEdges(): void
    {
        $graph = $this->buildGraph(withMetadata: true, graphVersion: '2025.03', dslVersion: '1.0', schemaVersion: '1.0');
        $state = $this->buildSessionState(graphVersion: '2025.03-state', dslVersion: '1.0-state');

        $exporter = new StateExporter(
            timeSnapshot: [
                'mode' => 'fixed',
                'timestamp' => '2024-02-01T00:00:00+00:00',
                'seed' => 'seed-1',
            ],
            engineVersion: '0.14.0',
            sessionId: 'session-xyz',
        );

        $export = $exporter->export($graph, $state, 'es');

        self::assertSame('1.0.0', $export['export_version']);
        self::assertSame('graph-main', $export['graph_code']);
        self::assertSame(7, $export['flow_id']);
        self::assertSame('session-xyz', $export['session_id']);
        self::assertSame([10, 11], $export['current']['available_edges']);
        self::assertSame('Nodo inicial', $export['current']['metadata']['title']);
        self::assertSame('0.14.0', $export['versions']['engine_version']);
        self::assertSame('2025.03-state', $export['versions']['graph_version']);
        self::assertSame('1.0-state', $export['versions']['dsl_version']);
        self::assertSame('1.0', $export['versions']['schema_version']);
        self::assertSame(1706745600, $export['time_snapshot']['timestamp']);
    }

    public function testMapsHistoryAndNormalizesTimestamps(): void
    {
        $graph = $this->buildGraph(withMetadata: true);
        $state = $this->buildSessionState();

        $timeline = [
            ['event' => 'enter', 'node' => 1, 'ts' => '2024-01-01T00:00:00+00:00'],
            ['event' => 'edge', 'edge' => 10, 'ts' => '2024-01-01T00:00:10Z'],
        ];

        $contextPolicy = [
            'locked_keys' => ['region'],
            'expires_at' => '2024-01-01T01:00:00+00:00',
        ];

        $exporter = new StateExporter(
            timeline: $timeline,
            contextPolicy: $contextPolicy,
        );

        $export = $exporter->export($graph, $state, 'es');

        self::assertSame([1, 2], $export['history']['visited_nodes']);
        self::assertSame([10], $export['history']['used_edges']);
        self::assertSame(1704067200, $export['history']['timeline'][0]['ts']);
        self::assertSame(1704067210, $export['history']['timeline'][1]['ts']);
        self::assertSame(1704070800, $export['context_policy']['expires_at']);
    }

    public function testExportsMinimalStateWithoutOptionalBlocks(): void
    {
        $graph = $this->buildGraph(withMetadata: false);
        $state = $this->buildSessionState();

        $exporter = new StateExporter();
        $export = $exporter->export($graph, $state, 'es');

        self::assertArrayHasKey('current', $export);
        self::assertArrayHasKey('history', $export);
        self::assertArrayHasKey('context', $export);
        self::assertSame([10, 11], $export['current']['available_edges']);
        self::assertArrayNotHasKey('metadata', $export['current']);
        self::assertArrayNotHasKey('versions', $export);
        self::assertArrayNotHasKey('time_snapshot', $export);
        self::assertArrayNotHasKey('context_policy', $export);
    }

    private function buildGraph(
        bool $withMetadata,
        ?string $graphVersion = null,
        ?string $dslVersion = null,
        ?string $schemaVersion = null,
    ): Graph {
        $nodes = [
            new Node(1, false),
            new Node(2, false),
            new Node(3, true),
        ];

        $edgesFrom = [
            1 => [
                new Edge(10, 1, 2),
                new Edge(11, 1, 3),
            ],
            2 => [new Edge(12, 2, 3)],
        ];

        $metadataByNode = [];
        if ($withMetadata) {
            $metadataByNode = [
                1 => [
                    'es' => new Metadata(1, 1, 'es', 'Nodo inicial', 'Subtitulo', 'Descripcion'),
                ],
            ];
        }

        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-main',
            graphId: 7,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            labelsByEdge: [],
            metadataByNode: $metadataByNode,
            outputsByNode: [],
            conditionsByEdge: [],
            defaultLang: 'es',
            allowedLangs: ['es'],
            graphWebhooks: [],
            webhooksByNode: [],
            webhooksByEdge: [],
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            schemaVersion: $schemaVersion,
        );
    }

    private function buildSessionState(
        ?string $graphVersion = null,
        ?string $dslVersion = null,
    ): SessionState {
        return new SessionState(
            graphCode: 'graph-main',
            currentNodeId: 1,
            context: new Context(['region' => 'madrid']),
            history: new History([10], [1, 2]),
            createdAt: 1704067200,
            updatedAt: 1704067205,
            lastTransitionAt: 1704067205,
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            flowId: 7,
        );
    }
}
