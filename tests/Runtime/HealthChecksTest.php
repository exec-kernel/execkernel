<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Observability\GraphHealthCheck;
use ExecKernel\Observability\HealthCheckRegistry;
use ExecKernel\Observability\HealthReport;
use ExecKernel\Observability\LoaderHealthCheck;
use ExecKernel\Observability\SchedulerHealthCheck;
use ExecKernel\Observability\SessionPersistenceHealthCheck;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/Observability/HealthCheckInterface.php';
require_once __DIR__ . '/../../src/Observability/HealthReport.php';
require_once __DIR__ . '/../../src/Observability/HealthCheckRegistry.php';
require_once __DIR__ . '/../../src/Observability/LoaderHealthCheck.php';
require_once __DIR__ . '/../../src/Observability/GraphHealthCheck.php';
require_once __DIR__ . '/../../src/Observability/SchedulerHealthCheck.php';
require_once __DIR__ . '/../../src/Observability/SessionPersistenceHealthCheck.php';

final class HealthChecksTest extends TestCase
{
    public function testRegistryAggregatesHealthReports(): void
    {
        $graph = $this->buildGraph();
        $registry = new HealthCheckRegistry();

        $registry->register(new GraphHealthCheck($graph));
        $registry->register(new SchedulerHealthCheck(static fn (): bool => false));

        $report = $registry->run();

        self::assertFalse($report->healthy);
        self::assertSame(2, $report->details['total_checks']);
        self::assertSame(1, $report->details['failed_checks']);
        self::assertCount(2, $report->checks);
        self::assertSame('scheduler:scheduler_inactive', $report->reasons[0]);
    }

    public function testLoaderHealthCheckReportsLoaderState(): void
    {
        $graph = $this->buildGraph();

        $loader = new class($graph) implements GraphLoaderInterface {
            public function __construct(private Graph $graph)
            {
            }

            public function load(string|int $graphCode): Graph
            {
                return $this->graph;
            }
        };

        $check = new LoaderHealthCheck($loader, 1);
        $report = $check->check();

        self::assertTrue($report->healthy);
        self::assertSame(1, $report->details['graph_id']);
    }

    public function testGraphHealthCheckAcceptsExplicitRootWithIncomingEdges(): void
    {
        $nodes = [new Node(1, false), new Node(2, false), new Node(3, true)];
        $edges = [
            1 => [new Edge(10, 1, 2)],
            2 => [new Edge(20, 2, 1), new Edge(21, 2, 3)],
        ];

        $graph = new Graph(
            rootNodeId: 1,
            graphCode: 'graph-2',
            graphId: 2,
            nodesById: $nodes,
            edgesFrom: $edges,
        );
        $check = new GraphHealthCheck($graph);
        $report = $check->check();

        self::assertTrue($report->healthy);
        self::assertSame(1, $report->details['root_node_id']);
        self::assertSame(3, $report->details['node_count']);
    }

    public function testOptionalHealthChecksReportNotConfigured(): void
    {
        $schedulerCheck = new SchedulerHealthCheck();
        $sessionCheck = new SessionPersistenceHealthCheck();

        $schedulerReport = $schedulerCheck->check();
        $sessionReport = $sessionCheck->check();

        self::assertTrue($schedulerReport->healthy);
        self::assertSame('not_configured', $schedulerReport->details['status']);
        self::assertTrue($sessionReport->healthy);
        self::assertSame('not_configured', $sessionReport->details['status']);
    }

    public function testSessionPersistenceCheckReportsFailure(): void
    {
        $check = new SessionPersistenceHealthCheck(static fn (): bool => false);
        $report = $check->check();

        self::assertFalse($report->healthy);
        self::assertSame(['session_persistence_unavailable'], $report->reasons);
    }

    private function buildGraph(): Graph
    {
        $nodes = [
            new Node(1, false),
            new Node(2, true),
        ];

        $edgesFrom = [
            1 => [new Edge(10, 1, 2)],
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
        );
    }
}
