<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslParser;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FlowDslContractAuditTest extends TestCase
{
    private static function simple(): string
    {
        return 'flow sample { nodes { node 20 root {} node 90 terminal {} } edges { edge 407: 20 -> 90 {} } }';
    }

    public function testCompleteGraphRoundTripPreservesValuesAndOrdering(): void
    {
        $p = [
            'graph_code'=>'roundtrip.v1', 'graph_id'=>42, 'root_node_id'=>20,
            'graph_version'=>'1.2.3', 'dsl_version'=>'1.0', 'schema_version'=>'1.0',
            'default_lang'=>'es', 'allowed_langs'=>['en','es'],
            'nodes'=>[
                ['id'=>5,'is_terminal'=>false], ['id'=>20,'is_terminal'=>false],
                ['id'=>90,'is_terminal'=>true], ['id'=>70,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>305,'from'=>20,'to'=>90], ['id'=>101,'from'=>20,'to'=>5],
                ['id'=>77,'from'=>5,'to'=>20], ['id'=>400,'from'=>5,'to'=>70],
            ],
            'metadata'=>[
                ['id'=>907,'node_id'=>20,'lang'=>'en','title'=>'Start // not comment',
                 'subtitle'=>"quoted \"text\" and \\\\ path", 'description'=>"first\nsecond",
                 'extras'=>['number'=>3.0,'bool'=>true,'list'=>[1,null,['k'=>'}']]]],
                ['id'=>3,'node_id'=>20,'lang'=>'es','title'=>'Inicio ñ'],
                ['id'=>99,'node_id'=>5,'lang'=>'es','title'=>'Paso'],
            ],
            'labels'=>[
                ['edge_id'=>305,'lang'=>'en','text'=>'Choose','description'=>'A } block','extras'=>['x'=>[false,2.5]]],
                ['edge_id'=>305,'lang'=>'es','text'=>'Elegir'],
                ['edge_id'=>101,'lang'=>'es','text'=>'Continuar'],
            ],
            'conditions'=>[
                ['edge_id'=>101,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18],'version'=>'1.0.0'],
                ['edge_id'=>101,'rule'=>'custom_rule','params'=>['handler'=>'test_handler','arguments'=>['value'=>[false,3.0,null]]]],
                ['edge_id'=>77,'rule'=>'visited_node','params'=>['nodeId'=>20]],
                ['edge_id'=>305,'rule'=>'time','params'=>['operator'=>'between','source'=>'current_time','target'=>['08:00','17:00']]],
            ],
            'outputs'=>[
                ['node_id'=>90,'type'=>'mixed','url'=>'https://example.test/a?x=1&y=2','content'=>'<p>Texto</p>','lang'=>'es','open_behavior'=>'new_tab'],
                ['node_id'=>90,'type'=>'redirect','url'=>'https://example.test/en','lang'=>'en','label'=>'Go'],
                ['node_id'=>90,'type'=>'content','content'=>"Line\n\"two\"",'label'=>null],
            ],
        ];
        $g = (new ArrayGraphLoader($p, allowedCustomHandlers:['test_handler']))->load('roundtrip.v1');
        $emitter = new FlowDslExporter();
        $source = $emitter->export($g);
        $loaded = (new SchemaImporter(allowedCustomHandlers:['test_handler']))->importDsl($source);
        self::assertEquals($g, $loaded);
        self::assertSame($source, $emitter->export($loaded));
        self::assertSame(GraphChecksumCalculator::calculate($g), GraphChecksumCalculator::calculate($loaded));
        self::assertSame([305,101], array_map(fn ($e)=>$e->id,$loaded->edgesFrom[20]));
        self::assertSame([907,3], array_values(array_map(fn ($m)=>$m->id,$loaded->metadataByNode[20])));
        self::assertSame(['en','es'], array_keys($loaded->labelsByEdge[305]));
        self::assertSame(3.0,$loaded->metadataByNode[20]['en']->extras['number']);
        self::assertSame('time',$loaded->conditionsByEdge[305][0]->rule);
        self::assertSame(['mixed','redirect','content'], array_map(fn ($o)=>$o->type,$loaded->outputsByNode[90]));
        self::assertNull($loaded->outputsByNode[90][0]->label);
        self::assertSame([], $loaded->outputsByNode[70]);
    }

    public function testDefaultLanguageNullDoesNotBecomeFirstAllowedLanguage(): void
    {
        $p = (new FlowDslParser())->parse(self::simple());
        $p['allowed_langs'] = ['en','es'];
        $g = (new ArrayGraphLoader($p))->load('sample');
        $out = (new DslGraphLoader())->load((new FlowDslExporter())->export($g));
        self::assertNull($out->defaultLang);
        self::assertSame(['en','es'],$out->allowedLangs);
        self::assertNull($out->graphId);
    }

    public function testMermaidOutputActuallyReimportsWithAllConditionsAndOutputs(): void
    {
        $diagram = <<<'MMD'
flowchart TD
  %% flow: mermaid_roundtrip
  %% lang: es,en
  %% root: A
  %% terminal: C
  %% graph_version: 1.2.3
  %% dsl_version: 1.0
  %% node_meta: A lang=en title="Welcome" description="Choose one"
  %% terminal_output: C type=url lang=es value="https://example.test/out"
  %% terminal_output: C type=content lang=en value="Goodbye" label="Done"
  %% edge_cond: B->C when context_value canal == "web"
  A[Inicio]
  B[Paso]
  C((Fin))
  A -->|Continuar| B
  B -->|Final| C
MMD;
        $result = (new MermaidImporter(engineVersion:'1.0.0',generateDsl:true))->import($diagram);
        $direct = (new ArrayGraphLoader($result))->load('mermaid_roundtrip');
        $dsl = (new DslGraphLoader())->load($result['dsl']);
        self::assertEquals($direct,$dsl);
        self::assertSame(GraphChecksumCalculator::calculate($direct),GraphChecksumCalculator::calculate($dsl));
        self::assertSame($result['dsl'],(new FlowDslExporter())->export($dsl));
        self::assertSame('web',$dsl->conditionsByEdge[2][0]->params['value']);
        self::assertCount(2,$dsl->outputsByNode[3]);
        self::assertNull($dsl->outputsByNode[3][0]->label);
    }

    public function testCanonicalHumanSyntaxIsIndependentOfWhitespaceAndSupportsShortRules(): void
    {
        $dsl = <<<'DSL'
/* Graph header */
flow demo {
  lang es
  terminals { terminal 90 { output redirect { value "https://example.test" } } }
  nodes { node 20 root {meta es {title "Start \u00f1"}} node 90 {meta es {title "End"}} }
  edges {
    // Compact whitespace and explicit edge ID, not old compact dialect.
    edge 407:20->90 { label es "Go"
      when visited_node 20
      when context_value country in ["ES","FR"]
      when rule "allowed"
    }
  }
}
DSL;
        $g = (new SchemaImporter(allowedCustomHandlers:['allowed']))->importDsl($dsl);
        self::assertSame(20,$g->rootNodeId);
        self::assertTrue($g->nodesById[90]->isTerminal);
        self::assertSame('Start ñ',$g->metadataByNode[20]['es']->title);
        self::assertSame(20,$g->conditionsByEdge[407][0]->params['nodeId']);
        self::assertSame(['ES','FR'],$g->conditionsByEdge[407][1]->params['value']);
        self::assertSame('allowed',$g->conditionsByEdge[407][2]->params['handler']);
        self::assertNull($g->outputsByNode[90][0]->label);
    }

    public static function invalidSources(): iterable
    {
        $s = self::simple();
        yield 'old compact removed' => ["graph sample:\nstart_node 20\nnode 20:\nnode 90:\nterminal\nedge 20 -> 90:"];
        yield 'missing closure' => [substr($s,0,-1)];
        yield 'trailing input' => [$s.' junk'];
        yield 'missing root' => [str_replace('20 root','20',$s)];
        yield 'multiple roots' => [str_replace('90 terminal','90 root terminal',$s)];
        yield 'unknown flag' => [str_replace('90 terminal','90 banana',$s)];
        yield 'duplicate node' => [str_replace('node 90 terminal {}','node 90 terminal {} node 90 {}',$s)];
        yield 'duplicate edge' => [str_replace('edge 407: 20 -> 90 {}','edge 407: 20 -> 90 {} edge 407: 20 -> 90 {}',$s)];
        yield 'unknown field' => [str_replace('20 root {}','20 root { magic "x" }',$s)];
        yield 'duplicate metadata' => [str_replace('20 root {}','20 root {meta es {title "a"} meta es {title "b"}}',$s)];
        yield 'duplicate field' => [str_replace('20 root {}','20 root {meta es {title "a" title "b"}}',$s)];
        yield 'duplicate map key' => [str_replace('20 root {}','20 root {meta es {title "a" extras {"a":1,"a":2}}}',$s)];
        yield 'integer overflow' => [str_replace('407:','9223372036854775808:',$s)];
        yield 'bad escape' => [str_replace('20 root {}','20 root {meta es {title "bad\q"}}',$s)];
        yield 'unsupported context not silently discarded' => [str_replace('nodes {','default_context { "x":1 } nodes {',$s)];
        yield 'unsupported description not silently discarded' => [str_replace('nodes {','description "not a Graph field" nodes {',$s)];
        yield 'output missing URL' => [str_replace('edges {','terminals { terminal 90 { output redirect {} } } edges {',$s)];
        yield 'invalid provided label' => [str_replace('edges {','terminals { terminal 90 { output redirect {value "https://example.test" label ""} } } edges {',$s)];
    }

    #[DataProvider('invalidSources')]
    public function testInvalidSourcesNeverBecomeGraphs(string $source): void
    {
        $this->expectException(ExecKernelException::class);
        (new DslGraphLoader())->load($source);
    }

    public function testSyntaxErrorHasLineAndColumn(): void
    {
        try {
            (new FlowDslParser())->parse("flow example {\n  unknown 4\n}");
            self::fail('Bad input accepted.');
        } catch (ImporterParseException $e) {
            self::assertSame('flowdsl',$e->context['format']);
            self::assertSame(2,$e->context['line']);
            self::assertGreaterThan(0,$e->context['column']);
        }
    }

    public static function invalidNodeTypes(): iterable
    {
        foreach (['patata','end','root',null,1,[],false] as $type) {
            yield [$type];
        }
    }

    #[DataProvider('invalidNodeTypes')]
    public function testJsonSchemaRejectsUnknownExplicitType(mixed $type): void
    {
        $this->expectException(ExecKernelException::class);
        (new SchemaImporter())->importJson([
            'graph'=>['code'=>'sample','startNode'=>20],
            'nodes'=>[['id'=>20,'type'=>$type],['id'=>90,'type'=>'terminal']],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
        ]);
    }

    public function testJsonSchemaRedirectLabelIsOptional(): void
    {
        $g = (new SchemaImporter())->importJson([
            'graph'=>['code'=>'sample','startNode'=>20],
            'nodes'=>[['id'=>20,'type'=>'decision'],['id'=>90,'type'=>'terminal']],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
            'terminals'=>[['nodeId'=>90,'type'=>'redirect','url'=>'https://example.test']],
        ]);
        self::assertNull($g->outputsByNode[90][0]->label);
    }

    public function testLocalFlowDslExtensionAndNumericIdentityUseActualGrammar(): void
    {
        $dir = sys_get_temp_dir().'/flowdsl-'.bin2hex(random_bytes(8));
        mkdir($dir);
        $path = $dir.'/sample.flowdsl';
        try {
            file_put_contents($path, str_replace('nodes {','graph_id 42 nodes {',self::simple()));
            $loader = new LocalGraphLoader(basePath:$dir);
            self::assertSame(42,$loader->load('sample')->graphId);
            self::assertSame(407,$loader->load(42)->edgesFrom[20][0]->id);
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function testWebhookConfigurationRoundTripsWithoutExecution(): void
    {
        $p = (new FlowDslParser())->parse(self::simple());
        $p['webhooks'] = [['url'=>'https://example.test/graph','events'=>['terminal.reached'],'secret'=>'test-only']];
        $p['nodes'][0]['webhooks'] = [['url'=>'https://example.test/node','events'=>['node.enter']]];
        $p['edges'][0]['webhooks'] = [['url'=>'https://example.test/edge','events'=>['edge.chosen']]];
        $g = (new ArrayGraphLoader($p))->load('sample');
        $restored = (new SchemaImporter())->importDsl((new FlowDslExporter())->export($g));
        self::assertEquals($g,$restored);
        self::assertSame($g->graphWebhooks,$restored->graphWebhooks);
        self::assertSame($g->webhooksByNode,$restored->webhooksByNode);
        self::assertSame($g->webhooksByEdge,$restored->webhooksByEdge);
    }

    public function testJsonSchemaDoesNotDiscardDeclaredDefaultLanguageInFlexibleMode(): void
    {
        $g = (new SchemaImporter())->importJson([
            'graph'=>['code'=>'sample','startNode'=>20,'defaultLang'=>'es','allowedLangs'=>['en','es']],
            'nodes'=>[['id'=>20],['id'=>90,'type'=>'terminal']],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
        ]);
        self::assertSame('es',$g->defaultLang);
        self::assertEquals($g,(new SchemaImporter())->importDsl((new FlowDslExporter())->export($g)));
    }

    public function testJsonSchemaRejectsContradictoryNodeTypeInsteadOfPromotingIt(): void
    {
        $this->expectException(ExecKernelException::class);
        (new SchemaImporter())->importJson([
            'graph'=>['code'=>'sample','startNode'=>20],
            'nodes'=>[['id'=>20,'type'=>'decision'],['id'=>90,'type'=>'decision']],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
            'terminals'=>[['nodeId'=>90,'type'=>'redirect','url'=>'https://example.test']],
        ]);
    }

    public function testOutputFactoryRejectsMalformedPresentLabel(): void
    {
        $factory = new \ExecKernel\Infrastructure\Importer\Factory\TerminalOutputFactory();
        self::assertNull($factory->create(['type'=>'redirect','url'=>'https://example.test'])->label);
        $this->expectException(ExecKernelException::class);
        $factory->create(['type'=>'redirect','url'=>'https://example.test','label'=>123]);
    }

    public function testLanguageConfigurationIsNotMadeStricterOnlyInDsl(): void
    {
        $p = (new FlowDslParser())->parse(self::simple());
        $p['default_lang'] = 'null';
        $p['allowed_langs'] = ['es','null','ca-ES-valencia','es'];
        $p['outputs'] = [['node_id'=>90,'type'=>'content','content'=>'Done','lang'=>'ca-ES-valencia']];
        $g = (new ArrayGraphLoader($p))->load('sample');
        $loaded = (new SchemaImporter())->importDsl((new FlowDslExporter())->export($g));
        self::assertEquals($g,$loaded);
        self::assertSame('null',$loaded->defaultLang);
        self::assertSame($p['allowed_langs'],$loaded->allowedLangs);
    }
}
