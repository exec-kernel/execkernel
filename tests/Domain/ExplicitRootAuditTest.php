<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Graph\{Graph, Node, Edge};
use ExecKernel\Exception\{ExecKernelException, GraphValidationException, CycleBreakerViolationException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\{SchemaImporter, MermaidImporter};
use ExecKernel\Infrastructure\Loader\{ArrayGraphLoader, DslGraphLoader, GraphChecksumCalculator, JsonGraphLoader, LocalGraphLoader};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplicitRootAuditTest extends TestCase
{
    private static function payload(): array
    {
        return [
            'graph_code' => 'root-audit',
            'graph_id' => 21,
            'root_node_id' => 20,
            'nodes' => [
                ['id' => 10, 'is_terminal' => false],
                ['id' => 30, 'is_terminal' => true],
                ['id' => 20, 'is_terminal' => false],
            ],
            'edges' => [
                ['id' => 101, 'from' => 20, 'to' => 10],
                ['id' => 102, 'from' => 10, 'to' => 20],
                ['id' => 103, 'from' => 20, 'to' => 30],
            ],
            'labels' => [
                ['edge_id' => 101, 'lang' => 'es', 'text' => 'Explore'],
                ['edge_id' => 102, 'lang' => 'es', 'text' => 'Return'],
                ['edge_id' => 103, 'lang' => 'es', 'text' => 'Finish'],
            ],
            'outputs' => [['node_id' => 30, 'type' => 'content', 'label' => 'Finish', 'content' => 'Done']],
            'default_lang' => 'es',
        ];
    }

    public static function invalidRoots(): iterable
    {
        $payload = self::payload();
        unset($payload['root_node_id']);
        yield 'absent' => [$payload];
        foreach ([null, '20', true, 999, 30, [10, 20]] as $value) {
            $payload = self::payload();
            $payload['root_node_id'] = $value;
            yield [ $payload ];
        }
        $payload = self::payload();
        $payload['nodes'][] = ['id' => 99, 'is_terminal' => true];
        yield 'unreachable terminal in flexible mode' => [$payload];
    }

    #[DataProvider('invalidRoots')]
    public function testInvalidRootOrReachabilityRejected(array $payload): void
    {
        $this->expectException(ExecKernelException::class);
        (new ArrayGraphLoader($payload))->load('root-audit');
    }

    public function testDirectGraphCannotBypassDeclaredRootOrReachability(): void
    {
        foreach ([999, 30] as $root) {
            try {
                new Graph('root-audit', [new Node(20), new Node(30, true)], $root);
                self::fail('Invalid declared root accepted.');
            } catch (GraphValidationException $e) {
                self::assertContains($e->ekCode, ['EK-GRAPH-001', 'EK-GRAPH-020']);
            }
        }
        $this->expectException(GraphValidationException::class);
        new Graph('root-audit', [new Node(20), new Node(30, true)], 20);
    }

    public function testRootIsNotSmallestOrFirstAndCycleBreakerStillWorks(): void
    {
        $p = self::payload();
        $graph = (new ArrayGraphLoader($p))->load('root-audit');
        self::assertSame(20, $graph->rootNodeId);
        self::assertSame(10, array_key_first($graph->nodesById));
        $engine = (new ExecKernelFactory())->build(timeProvider: FixedTimeProvider::fromTimestamp(1700000000));
        $state = $engine->start($graph, 'es')->state;
        self::assertSame(20, $state->currentNodeId);
        self::assertSame([20], $state->history->nodes());
        $state = $engine->choose($graph, $state, 101, 'es')->state;
        self::assertSame(10, $engine->resume($graph, $state, 'es')->state->currentNodeId);
        $state = $engine->choose($graph, $state, 102, 'es')->state;
        self::assertSame(20, $state->currentNodeId);
        self::assertSame([20,10,20], $state->history->nodes());
        $before = $state->toArray();
        try {
            $engine->choose($graph, $state, 101, 'es');
            self::fail('Previously used edge must stay blocked on return to root.');
        } catch (CycleBreakerViolationException $e) {
            self::assertSame('EK-SEC-CYC-001', $e->ekCode);
            self::assertSame($before, $state->toArray());
        }
        $final = $engine->choose($graph, $state, 103, 'es');
        self::assertSame(30, $final->state->currentNodeId);
        self::assertSame('terminal', $final->payload['type']);
        self::assertSame([101,102,103], $final->state->history->edges());
    }

    public function testJsonLocalAndChecksumCarryTheDeclaredRoot(): void
    {
        $p = self::payload();
        $graph = (new ArrayGraphLoader($p))->load('root-audit');
        $other = $p;
        $other['root_node_id'] = 10;
        $otherGraph = (new ArrayGraphLoader($other))->load('root-audit');
        self::assertNotSame(GraphChecksumCalculator::calculate($graph), GraphChecksumCalculator::calculate($otherGraph));
        self::assertSame(20, (new LocalGraphLoader(['root-audit' => $p]))->load('root-audit')->rootNodeId);
        $p['rootNodeId'] = $p['root_node_id'];
        unset($p['root_node_id']);
        $loaded = (new JsonGraphLoader())->load(json_encode($p, JSON_THROW_ON_ERROR));
        self::assertSame(20, $loaded->rootNodeId);
        self::assertSame(GraphChecksumCalculator::calculate($graph), GraphChecksumCalculator::calculate($loaded));
    }

    public function testSchemaAndCanonicalDslHonorRootWithIncomingEdges(): void
    {
        $schema = [
            'graph' => ['code' => 'root-audit', 'startNode' => 20],
            'nodes' => [['id'=>10], ['id'=>20], ['id'=>30,'type'=>'terminal']],
            'edges' => [['id'=>1,'from'=>20,'to'=>10], ['id'=>2,'from'=>10,'to'=>20], ['id'=>3,'from'=>20,'to'=>30]],
            'terminals' => [['nodeId'=>30,'type'=>'redirect','url'=>'https://example.test/end','label'=>'Finish']],
        ];
        self::assertSame(20, (new SchemaImporter())->importJson($schema)->rootNodeId);
        $dsl = <<<'DSL'
flow root-audit {
  nodes { node 10 {} node 20 root {} node 30 terminal {} }
  edges { edge 1: 20 -> 10 {} edge 2: 10 -> 20 {} edge 3: 20 -> 30 {} }
  terminals { terminal 30 { output redirect { value "https://example.test/end" label "Finish" } } }
}
DSL;
        self::assertSame(20, (new DslGraphLoader())->load($dsl)->rootNodeId);
        foreach ([str_replace('node 30 terminal', 'node 30 root terminal', str_replace('node 20 root','node 20',$dsl)), str_replace('node 10 {}', 'node 10 root {}', $dsl), str_replace('node 20 root','node 20',$dsl)] as $invalid) {
            try {
                (new DslGraphLoader())->load($invalid);
                self::fail('Invalid DSL root accepted.');
            } catch (ExecKernelException $e) {
                self::assertNotEmpty($e->ekCode);
            }
        }
        unset($schema['graph']['startNode']);
        $this->expectException(ExecKernelException::class);
        (new SchemaImporter())->importJson($schema);
    }

    public function testMermaidDoesNotInferFirstNode(): void
    {
        $diagram = <<<'MERMAID'
flowchart TD
%% flow: root-audit
%% lang: es
%% root: B
%% terminal: C
%% terminal_output: C type=url lang=es value="https://example.test/end" label="Finish"
A[Explore]
B[Start]
C((End))
B -->|Explore| A
A -->|Return| B
B -->|Finish| C
MERMAID;
        $importer = new MermaidImporter(engineVersion: '1.0.0', generateDsl: true);
        $p = $importer->import($diagram);
        self::assertSame($p['mermaid_id_map']['B'], $p['root_node_id']);
        self::assertNotSame($p['mermaid_id_map']['A'], $p['root_node_id']);
        self::assertSame($p['root_node_id'], (new ArrayGraphLoader($p))->load('root-audit')->rootNodeId);
        self::assertStringContainsString('node ' . $p['root_node_id'] . ' root', $p['dsl']);
        foreach ([str_replace("%% root: B\n", '', $diagram), str_replace('%% root: B', "%% root: B\n%% root: A", $diagram), str_replace('%% root: B','%% root: C',$diagram)] as $invalid) {
            try {
                $importer->import($invalid);
                self::fail('Invalid Mermaid root accepted.');
            } catch (ExecKernelException $e) {
                self::assertNotEmpty($e->ekCode);
            }
        }
    }

    public function testJsonRejectsRepeatedRootDeclarationsBeforeDecodingLosesThem(): void
    {
        $json = json_encode(self::payload(), JSON_THROW_ON_ERROR);
        $loader = new JsonGraphLoader();
        foreach (['"root_node_id":20,', '"rootNodeId":20,', '"root\u005fnode_id":10,'] as $duplicate) {
            try {
                $loader->load('{' . $duplicate . substr($json, 1));
                self::fail('Repeated root declaration accepted.');
            } catch (ExecKernelException $e) {
                self::assertSame('multiple_roots', $e->context['reason']);
            }
        }
        $p = self::payload();
        $p['metadata'] = [['node_id'=>20,'lang'=>'es','title'=>'{"root_node_id":10}', 'extras'=>['root_node_id'=>10]]];
        self::assertSame(20, $loader->load(json_encode($p, JSON_THROW_ON_ERROR))->rootNodeId);
    }
}
