<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\TerminalOutput;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bootstrap.php';

final class GraphTest extends TestCase
{
    public function testGraphIndexesNodesEdgesAndOutputs(): void
    {
        $nodes = [
            1 => new Node(1, false),
            2 => new Node(2, true),
        ];

        $edgesFrom = [
            1 => [new Edge(10, 1, 2)],
        ];

        $labelsByEdge = [
            10 => [
                'es' => new EdgeLabel(10, 'es', 'Continuar'),
            ],
        ];

        $metadataByNode = [
            1 => ['es' => new Metadata(1, 1, 'es', 'Inicio')],
            2 => ['es' => new Metadata(2, 2, 'es', 'Fin')],
        ];

        $outputsByNode = [
            2 => [new TerminalOutput(type: 'redirect', url: 'https://example.com')],
        ];

        $conditionsByEdge = [
            10 => [
                new Condition('context_value', ['key' => 'age', 'operator' => '>=', 'value' => 18]),
            ],
        ];

        $graph = new Graph(
            rootNodeId: 1,
            graphCode: '1',
            graphId: 1,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: $conditionsByEdge,
            defaultLang: 'es',
            allowedLangs: ['es'],
        );

        self::assertSame('1', $graph->graphCode);
        self::assertArrayHasKey(1, $graph->nodesById);
        self::assertArrayHasKey(2, $graph->nodesById);
        self::assertSame('Inicio', $graph->metadataByNode[1]['es']->title);
        self::assertSame('Continuar', $graph->labelsByEdge[10]['es']->text);

        self::assertCount(1, $graph->edgesFrom[1]);
        self::assertSame(10, $graph->edgesFrom[1][0]->id);
        self::assertSame(2, $graph->edgesFrom[1][0]->toNode);
        self::assertSame(10, $graph->edgesById[10]->id);

        self::assertTrue($graph->nodesById[2]->isTerminal);
        self::assertCount(1, $graph->outputsByNode[2]);
        self::assertSame('redirect', $graph->outputsByNode[2][0]->type);

        self::assertSame('context_value', $graph->conditionsByEdge[10][0]->rule);
    }

    public function testGraphEnsuresEmptyIndexesForMissingEntries(): void
    {
        $nodes = [
            1 => new Node(1, false),
            2 => new Node(2, true),
        ];

        $edgesFrom = [
            1 => [new Edge(11, 1, 2)],
        ];

        $graph = new Graph(
            rootNodeId: 1,
            graphCode: '2',
            graphId: 2,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
        );

        self::assertArrayHasKey(2, $graph->edgesFrom);
        self::assertSame([], $graph->edgesFrom[2]);
        self::assertSame([], $graph->metadataByNode[1]);
        self::assertSame([], $graph->outputsByNode[1]);
        self::assertSame([], $graph->labelsByEdge[11]);
        self::assertSame([], $graph->conditionsByEdge[11]);
    }

    public function testGraphStoresVersionMetadata(): void
    {
        $nodes = [
            1 => new Node(1, false),
            2 => new Node(2, true),
        ];

        $graph = new Graph(
            rootNodeId: 1,
            graphCode: '3',
            graphId: 3,
            nodesById: $nodes,
            edgesFrom: [1 => [new Edge(10, 1, 2)]],
            graphVersion: '1.2.3',
            dslVersion: '2.0',
            schemaVersion: '1.1',
        );

        self::assertSame('1.2.3', $graph->graphVersion);
        self::assertSame('2.0', $graph->dslVersion);
        self::assertSame('1.1', $graph->schemaVersion);
    }
}
