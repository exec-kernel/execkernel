<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Optimizer\OptimizerReport;
use ExecKernel\Optimizer\OptimizerRulePluginInterface;
use ExecKernel\Optimizer\OptimizerRunner;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class OptimizerPluginTest extends TestCase
{
    public function testPluginFindingsAreIncludedInReport(): void
    {
        $graph = new Graph(
            rootNodeId: 1,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: [
                new Node(1, false),
                new Node(2, true),
            ],
            edgesFrom: [
                1 => [new Edge(10, 1, 2)],
            ],
        );

        $plugin = new class implements OptimizerRulePluginInterface {
            public function analyze(Graph $graph): array
            {
                return [
                    [
                        'code' => 'PLUGIN-SEM-001',
                        'severity' => OptimizerReport::SEVERITY_ERROR,
                        'message' => 'Plugin detected a semantic issue.',
                        'category' => 'semantic',
                    ],
                ];
            }
        };

        $runner = new OptimizerRunner(plugins: [$plugin]);
        $report = $runner->run($graph);

        $codes = array_column($report->semantic(), 'code');
        self::assertContains('PLUGIN-SEM-001', $codes);
        self::assertSame(1, $runner->statusCode($report));
    }

    public function testPluginFatalFindingForcesFatalStatus(): void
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
        );

        $plugin = new class implements OptimizerRulePluginInterface {
            public function analyze(Graph $graph): array
            {
                return [
                    [
                        'code' => 'PLUGIN-STR-999',
                        'severity' => OptimizerReport::SEVERITY_FATAL,
                        'message' => 'Plugin detected a fatal structural issue.',
                        'category' => 'structure',
                    ],
                ];
            }
        };

        $runner = new OptimizerRunner(plugins: [$plugin]);
        $report = $runner->run($graph);

        $codes = array_column($report->structure(), 'code');
        self::assertContains('PLUGIN-STR-999', $codes);
        self::assertSame(2, $runner->statusCode($report, OptimizerRunner::MODE_PERMISSIVE));
    }
}
