<?php

declare(strict_types=1);

use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Fixtures/SqlGraphFixture.php';

final class GraphConstructionAuditTest extends TestCase
{
    private static function payload(): array
    {
        return [
            'graph_id' => 7, 'graph_code' => 'construction',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 20, 'from' => 2, 'to' => 3],
            ],
            'labels' => [['edge_id' => 10, 'lang' => 'es', 'text' => 'Next']],
            'metadata' => [['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Start']],
            'conditions' => [],
            'outputs' => [['node_id' => 3, 'type' => 'content', 'label' => 'End', 'content' => 'Done']],
        ];
    }

    public static function invalidPayloads(): iterable
    {
        $p = self::payload();
        $p['nodes'][1]['is_terminal'] = 1;
        yield 'integer terminal with outgoing edge' => [$p];
        $p = self::payload();
        $p['nodes'][1]['is_terminal'] = 'false';
        yield 'string terminal' => [$p];
        $p = self::payload();
        $p['metadata'][0]['title'] = '';
        yield 'empty metadata title' => [$p];
        $p = self::payload();
        $p['metadata'][0]['lang'] = 'es-es';
        yield 'malformed metadata language' => [$p];
        $p = self::payload();
        $p['dsl_version'] = 999;
        yield 'malformed version type' => [$p];
        $p = self::payload();
        $p['allowed_langs'] = 'es';
        yield 'malformed language list' => [$p];
        $p = self::payload();
        unset($p['graph_code'], $p['graph_id']);
        yield 'missing graph identity' => [$p];
        $p = self::payload();
        $p['labels'][0]['extras'] = 'discarded value';
        yield 'malformed label extras' => [$p];
        $p = self::payload();
        $p['metadata'][0]['subtitle'] = 42;
        yield 'malformed metadata subtitle' => [$p];
    }

    #[DataProvider('invalidPayloads')]
    public function testMalformedPayloadCannotBecomeExecutable(array $payload): void
    {
        $this->expectException(ExecKernelException::class);
        (new ArrayGraphLoader($payload))->load($payload['graph_code'] ?? '');
    }

    public function testLabelPresentationFieldsArePreserved(): void
    {
        $p = self::payload();
        $p['labels'][0]['description'] = 'More information';
        $p['labels'][0]['extras'] = ['icon' => 'arrow', 'nested' => ['n' => 1]];
        $g = (new ArrayGraphLoader($p))->load('construction');
        self::assertSame('More information', $g->labelsByEdge[10]['es']->description);
        self::assertSame($p['labels'][0]['extras'], $g->labelsByEdge[10]['es']->extras);
    }

    public function testDocumentedCanonicalJsonFormat(): void
    {
        // Graph spec §10.1 uses camelCase and metadata without a persistence ID.
        $canonical = [
            'graphCode' => 'construction', 'graphId' => 7,
            'defaultLang' => 'es', 'allowedLangs' => ['es'],
            'rootNodeId' => 1,
            'nodes' => [
                ['id' => 1, 'isTerminal' => false],
                ['id' => 2, 'isTerminal' => false],
                ['id' => 3, 'isTerminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'fromNode' => 1, 'toNode' => 2],
                ['id' => 20, 'fromNode' => 2, 'toNode' => 3],
            ],
            'labels' => [['edgeId' => 10, 'lang' => 'es', 'text' => 'Next']],
            'metadata' => [['nodeId' => 1, 'lang' => 'es', 'title' => 'Start']],
            'outputs' => [['nodeId' => 3, 'type' => 'content', 'label' => 'End', 'content' => 'Done']],
        ];
        $loader = new JsonGraphLoader();
        $g = $loader->load(json_encode($canonical, JSON_THROW_ON_ERROR));
        $p = self::payload();
        $p['default_lang'] = 'es';
        $p['allowed_langs'] = ['es'];
        $expected = (new ArrayGraphLoader($p))->load('construction');
        self::assertEquals($expected, $g);
        self::assertSame(GraphChecksumCalculator::calculate($expected), GraphChecksumCalculator::calculate($g));
        self::assertSame([], $g->edgesFrom[3]);
        self::assertSame($g->edgesById[10], $g->edgesFrom[1][0]);
    }

    public function testDocumentedArrayMetadataWithoutPersistenceId(): void
    {
        $p = self::payload();
        unset($p['metadata'][0]['id']);
        $g = (new ArrayGraphLoader($p))->load('construction');
        self::assertSame('Start', $g->metadataByNode[1]['es']->title);
        self::assertSame(1, $g->metadataByNode[1]['es']->id);
    }

    public function testJsonAliasesCannotDisagree(): void
    {
        $p = self::payload();
        $p['graphCode'] = 'different';
        $this->expectException(ExecKernelException::class);
        (new JsonGraphLoader())->load(json_encode($p, JSON_THROW_ON_ERROR));
    }

    public function testConditionJsonParametersAreNormalizedBeforeValidation(): void
    {
        $p = self::payload();
        $p['conditions'] = [['edge_id' => 10, 'rule' => 'visited_node', 'params' => ['node' => 1]]];
        $expected = (new ArrayGraphLoader($p))->load('construction');
        $p['conditions'][0]['params'] = json_encode($p['conditions'][0]['params'], JSON_THROW_ON_ERROR);
        $g = (new ArrayGraphLoader($p))->load('construction');
        self::assertEquals($expected, $g);
    }

    private function sqlFixture(): PDO
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        SqlGraphFixture::createSchema($pdo);
        SqlGraphFixture::insertPayload($pdo, self::payload());
        return $pdo;
    }

    public function testSqlIntegerTerminalCannotHaveOutgoingEdge(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->exec('UPDATE graph_nodes SET is_terminal=1 WHERE id=2');
        $this->expectException(ExecKernelException::class);
        (new SqlGraphLoader(new SqlGraphRepository($pdo)))->load('construction');
    }

    public function testSqlStringifiedFetchesAreNormalizedToTheSameGraph(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        $expected = (new ArrayGraphLoader(self::payload()))->load('construction');
        $g = (new SqlGraphLoader(new SqlGraphRepository($pdo)))->load('construction');
        self::assertEquals($expected, $g);
        self::assertSame(GraphChecksumCalculator::calculate($expected), GraphChecksumCalculator::calculate($g));
    }

    public function testSqlCanonicalCodeDoesNotCollideWithLegacyId(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->exec("INSERT INTO graphs (id,code,root_node_id) VALUES (8,'7',101)");
        $pdo->exec('INSERT INTO graph_nodes (id,graph_id,is_terminal,sort_order) VALUES (101,8,0,0),(102,8,1,1)');
        $pdo->exec('INSERT INTO graph_edges (id,graph_id,from_node_id,to_node_id,sort_order) VALUES (100,8,101,102,0)');
        $pdo->exec("INSERT INTO graph_terminal_outputs (graph_id,node_id,type,url,label,open_behavior,lang,content,sort_order) VALUES (8,102,'content',NULL,'End',NULL,NULL,'Done',0)");
        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
        self::assertSame('construction', $loader->load(7)->graphCode);
        self::assertSame('7', $loader->load('7')->graphCode);
        self::assertSame(8, $loader->load('7')->graphId);
    }

    public function testScopedGraphRepositoryDoesNotReturnOtherGraphs(): void
    {
        $pdo = $this->sqlFixture();
        $other = self::payload();
        $other['graph_id'] = 8;
        $other['graph_code'] = 'other';
        SqlGraphFixture::insertPayload($pdo, $other);
        $repo = new SqlGraphRepository($pdo);
        self::assertSame(7, $repo->fetch('construction')['graph_id']);
        self::assertSame(8, $repo->fetch('other')['graph_id']);
        self::assertCount(3, $repo->fetch('construction')['nodes']);
        $this->expectException(ExecKernelException::class);
        $repo->fetch('missing');
    }

    public function testMissingMetadataIdsAreIndependentOfInputOrder(): void
    {
        $p = self::payload();
        $p['metadata'] = [
            ['node_id' => 3, 'lang' => 'es', 'title' => 'End'],
            ['node_id' => 1, 'lang' => 'en', 'title' => 'Start'],
            ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Middle'],
            ['node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
        ];
        $a = (new ArrayGraphLoader($p))->load('construction');
        $p['metadata'] = array_reverse($p['metadata']);
        $b = (new ArrayGraphLoader($p))->load('construction');
        self::assertEquals($a->metadataByNode, $b->metadataByNode);
        self::assertSame(GraphChecksumCalculator::calculate($a), GraphChecksumCalculator::calculate($b));
        self::assertSame(2, $a->metadataByNode[2]['es']->id);
        self::assertCount(4, array_unique([
            $a->metadataByNode[1]['es']->id, $a->metadataByNode[1]['en']->id,
            $a->metadataByNode[2]['es']->id, $a->metadataByNode[3]['es']->id,
        ]));
    }

    public function testSupportedImportersBuildEquivalentGraphTopology(): void
    {
        $dsl = <<<'DSL'
flow construction {
  nodes {
    node 1 root { meta es { title "Start" } }
    node 2 { meta es { title "Middle" } }
    node 3 terminal { meta es { title "End" } }
  }
  edges {
    edge 1: 1 -> 2 { label es "Next" }
    edge 2: 2 -> 3 { label es "Finish" }
  }
  terminals { terminal 3 { output redirect { value "https://example.test/end" label "Finish" } } }
}
DSL;
        $schema = [
            'graph' => ['code' => 'construction', 'startNode' => 1],
            'nodes' => [
                ['id' => 1, 'type' => 'decision', 'metadata' => ['title' => ['es' => 'Start']]],
                ['id' => 2, 'type' => 'decision', 'metadata' => ['title' => ['es' => 'Middle']]],
                ['id' => 3, 'type' => 'terminal', 'metadata' => ['title' => ['es' => 'End']]],
            ],
            'edges' => [
                ['id' => 1, 'from' => 1, 'to' => 2, 'labels' => [['lang' => 'es', 'text' => 'Next']]],
                ['id' => 2, 'from' => 2, 'to' => 3, 'labels' => [['lang' => 'es', 'text' => 'Finish']]],
            ],
            'terminals' => [['nodeId' => 3, 'type' => 'redirect', 'url' => 'https://example.test/end', 'label' => 'Finish']],
        ];
        $diagram = <<<'MERMAID'
flowchart TD
  %% flow: construction
  %% lang: es
  %% root: A
  %% terminal: C
  %% terminal_output: C type=redirect lang=es url="https://example.test/end" label="Finish"
  A[Start]
  B[Middle]
  C((End))
  A -->|Next| B
  B -->|Finish| C
MERMAID;
        $mermaid = (new \ExecKernel\Infrastructure\Importer\MermaidImporter(engineVersion: '1.0.0'))->import($diagram);
        $graphs = [
            (new \ExecKernel\Infrastructure\Loader\DslGraphLoader())->load($dsl),
            (new \ExecKernel\Infrastructure\Importer\SchemaImporter())->importJson($schema),
            (new ArrayGraphLoader($mermaid))->load('construction'),
            (new \ExecKernel\Infrastructure\Loader\LocalGraphLoader(['construction' => $mermaid]))->load('construction'),
        ];
        foreach ($graphs as $g) {
            self::assertSame('construction', $g->graphCode);
            self::assertSame([1,2,3], array_keys($g->nodesById));
            self::assertSame([false,false,true], array_values(array_map(fn ($n) => $n->isTerminal, $g->nodesById)));
            self::assertSame([[1,2],[2,3]], array_values(array_map(fn ($e) => [$e->fromNode,$e->toNode], $g->edgesById)));
            self::assertSame('Next', $g->labelsByEdge[1]['es']->text);
            self::assertSame('Finish', $g->labelsByEdge[2]['es']->text);
            self::assertSame('Start', $g->metadataByNode[1]['es']->title);
            self::assertSame('https://example.test/end', $g->outputsByNode[3][0]->url);
            self::assertSame([], $g->edgesFrom[3]);
        }
    }

    public function testSqlExplicitRootAllowsIncomingEdgesAndRejectsUnknownRoot(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->exec('UPDATE graphs SET root_node_id=2 WHERE id=7');
        $pdo->exec('INSERT INTO graph_edges (id,graph_id,from_node_id,to_node_id,sort_order) VALUES (30,7,2,1,2)');
        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
        self::assertSame(2, $loader->load('construction')->rootNodeId);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        self::assertSame(2, $loader->load('construction')->rootNodeId);
        $pdo->exec('UPDATE graphs SET root_node_id=999 WHERE id=7');
        $this->expectException(ExecKernelException::class);
        $loader->load('construction');
    }

    public function testSqlTerminalWithoutOutputsAndNonTerminalSink(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->exec('DELETE FROM graph_terminal_outputs');
        $loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
        $g = $loader->load('construction');
        self::assertTrue($g->nodesById[3]->isTerminal);
        self::assertSame([], $g->outputsByNode[3]);
        $pdo->exec('UPDATE graph_nodes SET is_terminal=0 WHERE id=3');
        $this->expectException(ExecKernelException::class);
        $loader->load('construction');
    }

    public function testSqlOutputLabelCanBeNull(): void
    {
        $pdo = $this->sqlFixture();
        $pdo->exec('UPDATE graph_terminal_outputs SET label=NULL');
        $graph = (new SqlGraphLoader(new SqlGraphRepository($pdo)))->load('construction');
        self::assertNull($graph->outputsByNode[3][0]->label);
    }
}
