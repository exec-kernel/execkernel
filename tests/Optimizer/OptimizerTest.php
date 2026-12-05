<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Optimizer\GraphScanner;
use ExecKernel\Optimizer\OptimizerReport;
use ExecKernel\Optimizer\RulesInspector;
use ExecKernel\Optimizer\Simulator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class OptimizerTest extends TestCase
{
    public function testGraphScannerDetectsNodeWithoutEdges(): void
    {
        $raw = new RawGraphData(
            graphCode: 'graph-1', rootNodeId: 1,
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
                ['id' => 3, 'is_terminal' => false],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 1, 'to' => 3],
            ],
            labels: [], metadata: [], outputs: [], conditions: [],
        );
        $findings = (new GraphScanner())->scanRaw($raw);
        self::assertContains(OptimizerReport::CODE_STR_NO_OUTGOING_EDGES, array_column($findings, 'code'));
    }

    public function testGraphScannerDetectsDanglingEdgesFromRawGraph(): void
    {
        $data = new RawGraphData(
            'test-graph',
            1,
            [
                ['id' => 1, 'is_terminal' => false],
            ],
            [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            [],
            [],
            [],
            []
        );

        $scanner = new GraphScanner();
        $findings = $scanner->scanRaw($data);

        $codes = array_column($findings, 'code');
        self::assertContains(OptimizerReport::CODE_STR_DANGLING_EDGE, $codes);
    }

    public function testRulesInspectorFindsContradictoryRules(): void
    {
        $graph = new Graph(
            rootNodeId: 1,
            graphCode: 'graph-2',
            graphId: 2,
            nodesById: [
                new Node(1, false),
                new Node(2, true),
            ],
            edgesFrom: [
                1 => [new Edge(20, 1, 2)],
            ],
            conditionsByEdge: [
                20 => [
                    new Condition('context_value', ['key' => 'age', 'operator' => '==', 'value' => 18]),
                    new Condition('context_value', ['key' => 'age', 'operator' => '==', 'value' => 21]),
                ],
            ],
        );

        $inspector = new RulesInspector();
        $findings = $inspector->inspect($graph);

        $codes = array_column($findings, 'code');
        self::assertContains(OptimizerReport::CODE_SEM_CONTRADICTORY_RULES, $codes);
    }

    public function testSimulatorCountsPaths(): void
    {
        $graph = new Graph(
            rootNodeId: 1,
            graphCode: 'graph-3',
            graphId: 3,
            nodesById: [
                new Node(1, false),
                new Node(2, true),
                new Node(3, true),
            ],
            edgesFrom: [
                1 => [
                    new Edge(30, 1, 2),
                    new Edge(31, 1, 3),
                ],
            ],
        );

        $simulator = new Simulator();
        $result = $simulator->simulate($graph, 10);

        self::assertSame(2, $result['paths']);
        self::assertSame(1, $result['terminal_hits'][2]);
        self::assertSame(1, $result['terminal_hits'][3]);
    }

    public function testSimulatorFlagsHighAbandonment(): void
    {
        $graph = new Graph(
            rootNodeId: 1,
            graphCode: 'graph-4',
            graphId: 4,
            nodesById: [
                new Node(1, false),
                new Node(2, false),
                new Node(3, true),
            ],
            edgesFrom: [
                1 => [
                    new Edge(40, 1, 2),
                ],
                2 => [new Edge(41, 2, 1), new Edge(42, 2, 3)],
            ],
        );

        $simulator = new Simulator();
        $result = $simulator->simulate($graph, 10, 0.4);

        self::assertSame([3 => 1], $result['terminal_hits']);
        self::assertSame([1 => 1], $result['abandonment_hits']);
        $codes = array_column($result['findings'], 'code');
        self::assertContains(OptimizerReport::CODE_DYN_HIGH_ABANDONMENT, $codes);
    }
}
