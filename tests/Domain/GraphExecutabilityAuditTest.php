<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Graph\{Edge, Graph, Node};
use ExecKernel\Domain\Session\{Context, SessionState};
use ExecKernel\Exception\{ExecKernelException, GraphValidationException, CycleBreakerViolationException, ForbiddenEdgeException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\{MermaidImporter, SchemaImporter};
use ExecKernel\Infrastructure\Loader\{ArrayGraphLoader, DslGraphLoader, JsonGraphLoader};
use ExecKernel\Infrastructure\Validation\{GraphValidationPipeline, RawGraphData};
use ExecKernel\Optimizer\Simulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphExecutabilityAuditTest extends TestCase
{
    private static function payload(array $nodes, array $connections): array
    {
        $p = [
            'graph_code' => 'executable-audit', 'graph_id' => 42, 'root_node_id' => 1,
            'default_lang' => 'es', 'allowed_langs' => ['es'],
            'nodes' => [], 'edges' => [], 'labels' => [], 'metadata' => [], 'conditions' => [], 'outputs' => [],
        ];
        foreach ($nodes as $id => $terminal) {
            $p['nodes'][] = ['id' => $id, 'is_terminal' => $terminal];
            $p['metadata'][] = ['id' => $id, 'node_id' => $id, 'lang' => 'es', 'title' => "Node $id"];
        }
        foreach ($connections as $id => [$from, $to]) {
            $p['edges'][] = ['id' => $id, 'from' => $from, 'to' => $to];
            $p['labels'][] = ['edge_id' => $id, 'lang' => 'es', 'text' => "Edge $id"];
        }
        return $p;
    }

    private static function raw(array $p): RawGraphData
    {
        return new RawGraphData(
            graphCode: $p['graph_code'], rootNodeId: $p['root_node_id'],
            nodes: $p['nodes'], edges: $p['edges'], labels: $p['labels'], metadata: $p['metadata'],
            outputs: $p['outputs'], conditions: $p['conditions'],
            defaultLang: 'es', allowedLangs: ['es'],
        );
    }

    public static function invalidTopologies(): iterable
    {
        yield 'no terminal in cycle' => [self::payload([1=>false, 2=>false], [10=>[1,2], 11=>[2,1]]), 'EK-GRAPH-051'];
        yield 'terminal plus nonterminal sink' => [self::payload([1=>false, 2=>true, 3=>false], [10=>[1,2], 11=>[1,3]]), 'EK-GRAPH-020'];
        yield 'cycle with exit to nonterminal sink' => [self::payload([1=>false, 2=>true, 3=>false, 4=>false, 5=>false], [10=>[1,2], 11=>[1,3], 12=>[3,4], 13=>[4,3], 14=>[4,5]]), 'EK-GRAPH-020'];
        yield 'reachable closed SCC despite another terminal' => [self::payload([1=>false, 2=>true, 3=>false, 4=>false], [10=>[1,2], 11=>[1,3], 12=>[3,4], 13=>[4,3]]), 'EK-GRAPH-051'];
        yield 'unreachable terminal' => [self::payload([1=>false, 2=>true, 3=>true], [10=>[1,2]]), 'EK-GRAPH-050'];
        yield 'terminal with outgoing edge' => [self::payload([1=>false, 2=>true, 3=>true], [10=>[1,2], 11=>[2,3]]), 'EK-GRAPH-021'];
    }

    #[DataProvider('invalidTopologies')]
    public function testInvalidTopologyRejectedByRawPipelineAndDirectGraph(array $p, string $code): void
    {
        foreach ([false, true] as $strict) {
            try {
                GraphValidationPipeline::default(engineVersion: '1.0.0', strict: $strict)->validate(self::raw($p));
                self::fail('Invalid raw graph accepted in ' . ($strict ? 'strict' : 'flexible') . ' mode.');
            } catch (GraphValidationException $e) {
                self::assertSame($code, $e->ekCode);
            }
        }
        foreach ([false, true] as $strict) {
            $p['strict_validation'] = $strict;
            try {
                (new ArrayGraphLoader($p))->load('executable-audit');
                self::fail('Invalid array graph loaded.');
            } catch (ExecKernelException $e) {
                self::assertNotEmpty($e->ekCode);
            }
        }
        $nodes = array_map(fn (array $n) => new Node($n['id'], $n['is_terminal']), $p['nodes']);
        $edges = [];
        foreach ($p['edges'] as $e) {
            $edges[$e['from']][] = new Edge($e['id'], $e['from'], $e['to']);
        }
        try {
            new Graph('executable-audit', $nodes, 1, edgesFrom: $edges);
            self::fail('Invalid graph constructed directly.');
        } catch (GraphValidationException $e) {
            self::assertSame($code, $e->ekCode);
        }
    }

    private function engine(): \ExecKernel\Domain\Engine\ExecKernel
    {
        return (new ExecKernelFactory())->build(timeProvider: FixedTimeProvider::fromTimestamp(1700000000));
    }

    public function testTerminalWithNoOutputsFinishesAndResumesWithEmptyList(): void
    {
        $p = self::payload([1=>false, 2=>true], [10=>[1,2]]);
        $p['strict_validation'] = true;
        $g = (new ArrayGraphLoader($p))->load('executable-audit');
        self::assertSame([], $g->outputsByNode[2]);
        $engine = $this->engine();
        $finished = [];
        $reached = [];
        $engine->on('runtime.session_finished', function (array $event) use (&$finished) { $finished[] = $event; });
        $engine->on('terminal.reached', function (array $event) use (&$reached) { $reached[] = $event; });
        $start = $engine->start($g, 'es');
        $end = $engine->choose($g, $start->state, 10, 'es');
        self::assertSame('terminal', $end->payload['type']);
        self::assertSame([], $end->payload['outputs']);
        self::assertSame(2, $end->state->currentNodeId);
        self::assertSame([1,2], $end->state->history->nodes());
        self::assertCount(1, $finished);
        self::assertCount(1, $reached);
        self::assertSame([], $reached[0]['outputs']);
        $restored = $engine->resume($g, SessionState::fromArray($end->state->toArray()), 'es');
        self::assertSame('terminal', $restored->payload['type']);
        self::assertSame([], $restored->payload['outputs']);
    }

    public function testValidGraphCanBeBlockedByContextWithoutBecomingTerminal(): void
    {
        $p = self::payload([1=>false, 2=>true], [10=>[1,2]]);
        $p['conditions'] = [['edge_id'=>10,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]];
        $p['strict_validation'] = true;
        $g = (new ArrayGraphLoader($p))->load('executable-audit');
        $engine = $this->engine();
        $completed = 0;
        $engine->on('runtime.session_finished', function () use (&$completed) { ++$completed; });
        $start = $engine->start($g, 'es', new Context(['age'=>16]));
        self::assertSame('node', $start->payload['type']);
        $before = $start->state->toArray();
        try {
            $engine->choose($g, $start->state, 10, 'es');
            self::fail('Condition should block the only edge.');
        } catch (ForbiddenEdgeException $e) {
            self::assertSame('EK-SEC-NAV-002', $e->ekCode);
            self::assertSame($before, $start->state->toArray());
        }
        self::assertSame('node', $engine->resume($g, $start->state, 'es')->payload['type']);
        self::assertSame(0, $completed);
    }

    public function testValidCycleCanExhaustItsHistoryWithoutBecomingTerminal(): void
    {
        $p = self::payload([1=>false, 2=>false, 3=>true], [10=>[1,2], 11=>[2,1], 12=>[2,3]]);
        $g = (new ArrayGraphLoader($p))->load('executable-audit');
        $engine = $this->engine();
        $completed = 0;
        $engine->on('runtime.session_finished', function () use (&$completed) { ++$completed; });
        $start = $engine->start($g, 'es');
        $step = $engine->choose($g, $start->state, 10, 'es');
        $return = $engine->choose($g, $step->state, 11, 'es');
        self::assertSame(1, $return->state->currentNodeId);
        self::assertSame('node', $return->payload['type']);
        self::assertSame([10,11], $return->state->history->edges());
        $before = $return->state->toArray();
        try {
            $engine->choose($g, $return->state, 10, 'es');
            self::fail('Used edge cannot be selected again.');
        } catch (CycleBreakerViolationException $e) {
            self::assertSame('EK-SEC-CYC-001', $e->ekCode);
            self::assertSame($before, $return->state->toArray());
        }
        self::assertSame(0, $completed);
        $simulation = (new Simulator())->simulate($g);
        self::assertSame([3=>1], $simulation['terminal_hits']);
        self::assertSame([1=>1], $simulation['abandonment_hits']);
    }

    public function testTerminalWithoutOutputsAcrossFormats(): void
    {
        $p = self::payload([1=>false, 2=>true], [10=>[1,2]]);
        $json = (new JsonGraphLoader())->load(json_encode($p, JSON_THROW_ON_ERROR));
        $schema = (new SchemaImporter())->importJson([
            'graph'=>['code'=>'executable-audit', 'startNode'=>1],
            'nodes'=>[['id'=>1],['id'=>2,'type'=>'terminal']],
            'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'terminals'=>[],
        ]);
        $dsl = (new DslGraphLoader())->load("flow executable-audit { nodes { node 1 root {} node 2 terminal {} } edges { edge 1: 1 -> 2 {} } }");
        $mermaidPayload = (new MermaidImporter(engineVersion: '1.0.0'))->import("flowchart TD\n%% flow: executable-audit\n%% lang: es\n%% root: A\n%% terminal: B\nA[Start] -->|Finish| B[End]");
        $mermaid = (new ArrayGraphLoader($mermaidPayload))->load('executable-audit');
        foreach ([$json,$schema,$dsl,$mermaid] as $g) {
            self::assertTrue($g->nodesById[2]->isTerminal);
            self::assertSame([], $g->outputsByNode[2]);
        }
    }
}
