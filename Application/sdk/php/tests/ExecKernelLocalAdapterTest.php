<?php

declare(strict_types=1);

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\NullStopwatch;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use PHPUnit\Framework\TestCase;

final class ExecKernelLocalAdapterTest extends TestCase
{
    public function testLocalAdapterSupportsStartNavigateResumeAndDestroy(): void
    {
        $graph = $this->buildGraph();
        $loader = new StubGraphLoader($graph);
        $store = new StubSessionStore();
        $engine = $this->buildEngine();
        $adapter = new ExecKernelLocalAdapter($engine, $loader, $store, fn (): string => 'session-1');
        $client = new ExecKernelLocalClient($adapter);

        $started = $client->start('1', ['channel' => 'web'], 'es');

        $this->assertSame('session-1', $started->sessionId);
        $this->assertSame(1, $started->nodeId);
        $this->assertFalse($started->isTerminal);

        $next = $client->navigate($started, 10);

        $this->assertSame('session-1', $next->sessionId);
        $this->assertSame(2, $next->nodeId);
        $this->assertTrue($next->isTerminal);

        $resumed = $client->resume('session-1', 'es');

        $this->assertSame(2, $resumed->nodeId);
        $this->assertTrue($resumed->isTerminal);

        $this->assertTrue($client->destroy('session-1'));
        $this->assertNull($store->load('session-1'));
    }

    private function buildEngine(): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $stopwatch = new NullStopwatch();
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, stopwatch: $stopwatch);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($evaluator, $cycleBreaker, $dispatcher, $stopwatch);

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            timeProvider: $timeProvider,
        );
    }

    private function buildGraph(): Graph
    {
        $nodes = [
            1 => new Node(1, false),
            2 => new Node(2, true),
        ];
        $edges = [
            1 => [new Edge(10, 1, 2)],
        ];
        $labels = [
            10 => [
                'es' => new EdgeLabel(10, 'es', 'Continuar'),
            ],
        ];
        $metadata = [
            1 => [
                'es' => new Metadata(1, 1, 'es', 'Inicio'),
            ],
            2 => [
                'es' => new Metadata(2, 2, 'es', 'Fin'),
            ],
        ];
        $outputs = [
            2 => [
                new TerminalOutput(2, 'content', null, 'Final', null, 'es', 'Ok'),
            ],
        ];

        return new Graph(
            rootNodeId: 1,
            graphCode: 'graph-1',
            graphId: 1,
            nodesById: $nodes,
            edgesFrom: $edges,
            labelsByEdge: $labels,
            metadataByNode: $metadata,
            outputsByNode: $outputs,
            conditionsByEdge: [],
            defaultLang: 'es',
        );
    }
}

final class StubGraphLoader implements GraphLoaderInterface
{
    public function __construct(private Graph $graph)
    {
    }

    public function load(string|int $graphCode): Graph
    {
        return $this->graph;
    }
}

final class StubSessionStore implements SessionStoreInterface
{
    /**
     * @var array<string, SessionState>
     */
    private array $sessions = [];

    public function save(string $sessionId, SessionState $state): SessionPersistenceResult
    {
        $this->sessions[$sessionId] = $state;

        return SessionPersistenceResult::persisted($state);
    }

    public function load(string $sessionId): ?SessionState
    {
        return $this->sessions[$sessionId] ?? null;
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }
}
