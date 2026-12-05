<?php

declare(strict_types=1);

use ExecKernel\Application\ExecKernelFacade;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel as RuntimeExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../src/Application/ExecKernelFacade.php';

final class ExecKernelFacadeIntegrationTest extends TestCase
{
    public function testStartReturnsEngineResultWithInitialPayload(): void
    {
        $graph = $this->buildGraph();
        $facade = $this->buildFacade($graph);

        $result = $facade->start($graph->graphCode, new Context(['lang' => 'es']));

        self::assertSame('node', $result->payload['type']);
        self::assertSame(1, $result->state->currentNodeId);
        self::assertSame([], $result->state->history->edges());
        self::assertSame([1], $result->state->history->nodes());
    }

    public function testNextNavigatesAndReturnsUpdatedStateAndPayload(): void
    {
        $graph = $this->buildGraph();
        $facade = $this->buildFacade($graph);

        $start = $facade->start($graph->graphCode);
        $result = $facade->next($graph->graphCode, $start->state, 10);

        self::assertSame('terminal', $result->payload['type']);
        self::assertSame(2, $result->state->currentNodeId);
        self::assertSame([10], $result->state->history->edges());
        self::assertSame([1, 2], $result->state->history->nodes());
    }

    public function testResumeBuildsPayloadFromExistingState(): void
    {
        $graph = $this->buildGraph();
        $facade = $this->buildFacade($graph);
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['foo' => 'bar']), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: $graph->graphId);

        $result = $facade->resume($graph->graphCode, $state);

        self::assertSame('node', $result->payload['type']);
        self::assertSame(1, $result->state->currentNodeId);
        self::assertSame(['foo' => 'bar'], $result->state->context->all());
        self::assertSame([], $result->state->history->edges());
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

        $outputsByNode = [
            2 => [
                new TerminalOutput(nodeId: 2, type: 'redirect', url: 'https://example.com'),
            ],
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: $nodes,
            edgesFrom: $edgesFrom,
            outputsByNode: $outputsByNode,
        );
    }

    private function buildFacade(Graph $graph): ExecKernelFacade
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $conditionEvaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($conditionEvaluator, $cycleBreaker, $dispatcher);
        $payloadBuilder = new PayloadBuilder();

        $engine = new RuntimeExecKernel($navigator, $payloadBuilder, $dispatcher);

        $loader = new class($graph) implements GraphLoaderInterface {
            public function __construct(private Graph $graph)
            {
            }

            public function load(string|int $graphCode): Graph
            {
                return $this->graph;
            }
        };

        return new ExecKernelFacade($engine, $loader);
    }
}
