<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Security\TransitionRateLimit;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\ForbiddenEdgePolicyException;
use ExecKernel\Exception\InvalidEdgeException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\MaxDepthExceededException;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Exception\TransitionRateLimitExceededException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class NavigatorTest extends TestCase
{
    private function buildNavigator(FlowEventsDispatcher $dispatcher, ?FlowSecurityPolicy $policy = null): Navigator
    {
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);

        return new Navigator(
            $evaluator,
            $cycleBreaker,
            $dispatcher,
            securityPolicy: $policy,
        );
    }

    public function testNavigatesToNextNode(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);
        $nextState = $navigator->navigate($graph, $state, 10);

        self::assertSame(2, $nextState->currentNodeId);
        self::assertSame([10], $nextState->history->edges());
        self::assertSame([1, 2], $nextState->history->nodes());
    }

    public function testThrowsWhenEdgeMissing(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        try {
            $navigator->navigate($graph, $state, 999);
            self::fail('Expected InvalidEdgeException to be thrown.');
        } catch (InvalidEdgeException $exception) {
            self::assertSame('EK-SEC-NAV-001', $exception->ekCode);
        }
    }

    public function testThrowsWhenEdgeNotAllowed(): void
    {
        $graph = $this->buildGraph([
            ['id' => 20, 'from' => 2, 'to' => 3],
        ]);
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        try {
            $navigator->navigate($graph, $state, 20);
            self::fail('Expected InvalidEdgeException to be thrown.');
        } catch (InvalidEdgeException $exception) {
            self::assertSame('EK-SEC-NAV-001', $exception->ekCode);
        }
    }

    public function testThrowsWhenConditionBlocks(): void
    {
        $graph = $this->buildGraph([], [
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 16]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        try {
            $navigator->navigate($graph, $state, 10);
            self::fail('Expected ForbiddenEdgeException to be thrown.');
        } catch (ForbiddenEdgeException $exception) {
            self::assertSame('EK-SEC-NAV-002', $exception->ekCode);
            self::assertSame('context_value', $exception->rule);
            self::assertSame('context_value_failed', $exception->reason);
        }
    }

    public function testThrowsWhenEdgeReused(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([10], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        try {
            $navigator->navigate($graph, $state, 10);
            self::fail('Expected CycleBreakerViolationException to be thrown.');
        } catch (CycleBreakerViolationException $exception) {
            self::assertSame('EK-SEC-CYC-001', $exception->ekCode);
        }
    }

    public function testAppliesContextUpdates(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 16]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $updates = new Context(['age' => 18, 'city' => 'Madrid']);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        $nextState = $navigator->navigate($graph, $state, 10, $updates);

        self::assertSame(['age' => 18, 'city' => 'Madrid'], $nextState->context->all());
        self::assertSame(['age' => 16], $state->context->all());
    }

    public function testRejectsForbiddenEdgeByPolicy(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher, new FlowSecurityPolicy(forbiddenEdges: [10]));

        $this->expectException(ForbiddenEdgePolicyException::class);

        $navigator->navigate($graph, $state, 10);
    }

    public function testRejectsWhenMaxDepthReached(): void
    {
        $graph = $this->buildGraph([
            ['id' => 20, 'from' => 2, 'to' => 3],
        ]);
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 2, new Context(), new History([10], [1, 2]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher, new FlowSecurityPolicy(maxDepth: 1));

        $this->expectException(MaxDepthExceededException::class);

        $navigator->navigate($graph, $state, 20);
    }

    public function testRejectsWhenRateLimitExceeded(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000030;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), 1700000000, 1700000000, 1700000000, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher, new FlowSecurityPolicy(
            transitionRateLimit: new TransitionRateLimit(1, 60),
        ));

        $this->expectException(TransitionRateLimitExceededException::class);

        $navigator->navigate($graph, $state, 10, null, null, $timestamp);
    }

    public function testThrowsWhenCurrentNodeMissing(): void
    {
        $graph = $this->buildGraph();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 999, new Context(), new History([], [999]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        try {
            $navigator->navigate($graph, $state, 10);
            self::fail('Expected InvalidGraphStructureException to be thrown.');
        } catch (InvalidGraphStructureException $exception) {
            self::assertSame('EK-SEC-LOD-001', $exception->ekCode);
        }
    }

    public function testNavigatesFromZeroNodeId(): void
    {
        $graph = $this->buildGraphWithZeroNodeId();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 0, new Context(), new History([], [0]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $navigator = $this->buildNavigator(new FlowEventsDispatcher());
        $next = $navigator->navigate($graph, $state, 10);
        self::assertSame(2, $next->currentNodeId);
        self::assertSame([0, 2], $next->history->nodes());
        self::assertSame([10], $next->history->edges());
    }

    public function testNavigatesToTerminalWithoutOutputs(): void
    {
        $graph = $this->buildGraphWithoutTerminalOutputs();
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher = new FlowEventsDispatcher();
        $navigator = $this->buildNavigator($dispatcher);

        $result = $navigator->navigate($graph, $state, 10);
        self::assertSame(2, $result->currentNodeId);
        self::assertSame([1, 2], $result->history->nodes());
    }

    /**
     * @param array<int, array<string, mixed>> $extraEdges
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $extraEdges = [], array $conditions = []): Graph
    {
        $node2Terminal = true;
        foreach ($extraEdges as $edge) {
            if (($edge['from'] ?? null) === 2) {
                $node2Terminal = false;
                break;
            }
        }

        $outputs = [
            ['node_id' => 3, 'type' => 'redirect', 'url' => 'https://example.com/finish', 'label' => 'Finalizar'],
        ];

        if ($node2Terminal) {
            $outputs[] = ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com/next', 'label' => 'Continuar'];
        }

        $payload = [
            'graph_id' => 1,
            'graph_code' => 'graph-1',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => $node2Terminal],
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => array_merge([
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 30, 'from' => 1, 'to' => 3],
            ], $extraEdges),
            'conditions' => $conditions,
            'outputs' => $outputs,
        ];

        return (new ArrayGraphLoader($payload))->load('graph-1');
    }

    private function buildGraphWithZeroNodeId(): Graph
    {
        return new Graph(
            rootNodeId: 0,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: [
                new Node(0, false),
                new Node(2, true),
            ],
            edgesFrom: [
                0 => [
                    new Edge(10, 0, 2),
                ],
            ],
        );
    }

    private function buildGraphWithoutTerminalOutputs(): Graph
    {
        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: [
                new Node(1, false),
                new Node(2, true),
            ],
            edgesFrom: [
                1 => [
                    new Edge(10, 1, 2),
                ],
            ],
        );
    }
}
