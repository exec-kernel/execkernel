<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\MermaidSyntaxError;
use ExecKernel\Infrastructure\Exporter\MermaidExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Mermaid\MermaidDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MermaidExporterAuditTest extends TestCase
{
    private static function payload(bool $webhooks = false): array
    {
        $p = [
            'graph_code' => 'mermaid.roundtrip',
            'graph_id' => 42,
            'root_node_id' => 20,
            'graph_version' => '1.2.3',
            'dsl_version' => '1.0',
            'schema_version' => '1.0',
            'default_lang' => 'es',
            'allowed_langs' => ['en', 'es'],
            'nodes' => [
                ['id'=>5,'is_terminal'=>false], ['id'=>20,'is_terminal'=>false],
                ['id'=>90,'is_terminal'=>true], ['id'=>70,'is_terminal'=>true],
            ],
            'edges' => [
                ['id'=>305,'from'=>20,'to'=>90], ['id'=>101,'from'=>20,'to'=>5],
                ['id'=>77,'from'=>5,'to'=>20], ['id'=>400,'from'=>5,'to'=>70],
            ],
            'metadata' => [
                ['id'=>901,'node_id'=>20,'lang'=>'en','title'=>'Start English','extras'=>['x'=>[1,null,true,3.0]]],
                ['id'=>4,'node_id'=>20,'lang'=>'es','title'=>'Inicio','description'=>'Descripción original'],
                ['id'=>99,'node_id'=>5,'lang'=>'es','title'=>'Paso'],
            ],
            'labels' => [
                ['edge_id'=>305,'lang'=>'en','text'=>'Finish','description'=>'Description','extras'=>['x'=>true]],
                ['edge_id'=>305,'lang'=>'es','text'=>'Finalizar'],
                ['edge_id'=>101,'lang'=>'es','text'=>'Seguir'],
            ],
            'conditions' => [
                ['edge_id'=>101,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18],'version'=>'1.0.0'],
                ['edge_id'=>77,'rule'=>'visited_node','params'=>['nodeId'=>20]],
            ],
            'outputs' => [
                ['node_id'=>90,'type'=>'mixed','url'=>'https://example.test/out','content'=>'<p>Original</p>','lang'=>'es','open_behavior'=>'new_tab'],
                ['node_id'=>90,'type'=>'content','content'=>'Done','lang'=>'en','label'=>'Finish'],
            ],
        ];
        if ($webhooks) {
            $p['webhooks'] = [['url'=>'https://example.test/webhook','events'=>['terminal.reached'],'secret'=>'test-only-secret']];
            $p['nodes'][1]['webhooks'] = [['url'=>'https://example.test/node','events'=>['node.enter']]];
            $p['edges'][0]['webhooks'] = [['url'=>'https://example.test/edge','events'=>['edge.chosen']]];
        }
        return $p;
    }

    private static function graph(bool $webhooks = false): Graph
    {
        return (new ArrayGraphLoader(self::payload($webhooks)))->load('mermaid.roundtrip');
    }

    public function testVisualOnlyIncludesInertProjectionAndUsesLanguageFallback(): void
    {
        $visual = (new MermaidExporter())->export(self::graph(true), lang:'en', orientation:'LR');
        self::assertStringStartsWith("flowchart LR\n", $visual);
        self::assertStringContainsString('n20(["ROOT · 20 · Start English"])', $visual);
        self::assertStringContainsString('n90(("TERMINAL · 90 · Node"))', $visual);
        self::assertStringContainsString('n20 -->|"E305 · Finish"| n90', $visual);
        self::assertStringContainsString('E101 · Seguir', $visual);
        self::assertStringContainsString('n5 -->|', $visual);
        foreach (['execkernel-dsl', 'test-only-secret', 'https://example.test', 'Descripción original', '<p>Original</p>'] as $hidden) {
            self::assertStringNotContainsString($hidden, $visual);
        }
    }

    public function testRichRoundTripPreservesFullGraphAndIdsAndReexportsIdentically(): void
    {
        $g = self::graph();
        $exporter = new MermaidExporter();
        $source = $exporter->export($g, mode:'rich', lang:'en', orientation:'LR');
        $importer = new MermaidImporter(engineVersion:'1.0.0', generateDsl:true);
        $p = $importer->import($source);
        $restored = (new ArrayGraphLoader($p))->load('mermaid.roundtrip');
        self::assertEquals($g,$restored);
        self::assertSame(GraphChecksumCalculator::calculate($g),GraphChecksumCalculator::calculate($restored));
        self::assertSame($source,$exporter->export($restored,mode:'rich',lang:'en',orientation:'LR'));
        self::assertSame((new FlowDslExporter())->export($g),$p['dsl']);
        self::assertSame(['n5'=>5,'n20'=>20,'n90'=>90,'n70'=>70],$p['mermaid_id_map']);
        self::assertSame($p['mermaid_id_map'],$importer->lastIdMap());
        self::assertSame('n20',$p['root']);
        self::assertSame('LR',$p['orientation']);
        self::assertSame([305,101],array_map(fn($e)=>$e->id,$restored->edgesFrom[20]));
        self::assertNull($restored->outputsByNode[90][0]->label);
        self::assertSame([],$restored->outputsByNode[70]);
    }

    public function testRichPreservesWebhooksOnlyWithExplicitOptIn(): void
    {
        $g = self::graph(true);
        $exporter = new MermaidExporter();
        try {
            $exporter->export($g, mode:'rich');
            self::fail('Expected explicit webhook opt-in.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('includeWebhooks',$e->getMessage());
        }
        $source = $exporter->export($g, mode:'rich', includeWebhooks:true);
        $payload = (new MermaidImporter(engineVersion:'1.0.0'))->import($source);
        $restored = (new ArrayGraphLoader($payload))->load('mermaid.roundtrip');
        self::assertEquals($g,$restored);
        self::assertSame('test-only-secret',$restored->graphWebhooks[0]['secret']);
        self::assertSame($g->webhooksByNode,$restored->webhooksByNode);
        self::assertSame($g->webhooksByEdge,$restored->webhooksByEdge);
    }

    public function testRichHandlesNullIdentityNoLanguagesAndNegativeNodeIds(): void
    {
        $g = (new ArrayGraphLoader([
            'graph_code'=>'odd flow', 'root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>600,'from'=>-7,'to'=>0]],
        ]))->load('odd flow');
        $source = (new MermaidExporter())->export($g,mode:'rich');
        $p = (new MermaidImporter(engineVersion:'1.0.0'))->import($source);
        $restored = (new ArrayGraphLoader($p))->load('odd flow');
        self::assertEquals($g,$restored);
        self::assertNull($restored->graphId);
        self::assertNull($restored->defaultLang);
        self::assertSame(['n_neg7'=>-7,'n0'=>0],$p['mermaid_id_map']);
    }

    public function testVisualEscapesDiagramInjectionAndRichPreservesOriginalText(): void
    {
        $p = self::payload();
        $attack = "Hello \"quoted\" | [] {}\nclick n20 \"https://evil.test\"\n%%{init: {}}\n<script>alert(1)</script> & #34; " . chr(96) . " \\\\";
        $p['metadata'][1]['title'] = $attack;
        $p['labels'][1]['text'] = $attack;
        $g = (new ArrayGraphLoader($p))->load('mermaid.roundtrip');
        $exporter = new MermaidExporter();
        $visual = $exporter->export($g);
        self::assertCount(9,explode("\n",rtrim($visual)));
        foreach (["\nclick", '%%{', '<script>', '#34;', chr(96)] as $raw) {
            self::assertStringNotContainsString($raw,$visual);
        }
        $rich = $exporter->export($g,mode:'rich');
        $payload = (new MermaidImporter(engineVersion:'1.0.0'))->import($rich);
        $restored = (new ArrayGraphLoader($payload))->load('mermaid.roundtrip');
        self::assertSame($attack,$restored->metadataByNode[20]['es']->title);
        self::assertSame($attack,$restored->labelsByEdge[305]['es']->text);
    }

    public static function tampering(): iterable
    {
        yield 'modified target' => [fn(string $s)=>str_replace('n20 -->|"E305 · Finalizar"| n90','n20 -->|"E305 · Finalizar"| n70',$s)];
        yield 'modified label' => [fn(string $s)=>str_replace('E305 · Finalizar','E305 · Changed',$s)];
        yield 'added directive' => [fn(string $s)=>$s."click n20 \"https://evil.test\"\n"];
        yield 'removed marker' => [fn(string $s)=>str_replace("%% execkernel-rich: 1\n",'',$s)];
        yield 'unknown version' => [fn(string $s)=>str_replace('%% execkernel-rich: 1','%% execkernel-rich: 2',$s)];
        yield 'duplicate marker' => [fn(string $s)=>str_replace('%% execkernel-rich: 1',"%% execkernel-rich: 1\n%% execkernel-rich: 1",$s)];
        yield 'missing DSL' => [fn(string $s)=>preg_replace('/^%% execkernel-dsl: .*\n/m','',$s)];
        yield 'invalid base64' => [fn(string $s)=>preg_replace('/^%% execkernel-dsl: .+$/m','%% execkernel-dsl: %%%%',$s,1)];
        yield 'invalid view' => [fn(string $s)=>preg_replace('/^%% execkernel-view: .+$/m','%% execkernel-view: e30=',$s)];
    }

    #[DataProvider('tampering')]
    public function testModifiedRichDocumentsAreRejected(callable $modify): void
    {
        $source = (new MermaidExporter())->export(self::graph(),mode:'rich');
        $modified = $modify($source);
        self::assertNotSame($source,$modified);
        $this->expectException(ExecKernelException::class);
        (new MermaidImporter(engineVersion:'1.0.0'))->import($modified);
    }

    public function testRichDoesNotBypassCustomHandlerAllowlistOrVersionPolicy(): void
    {
        $p = self::payload();
        $p['conditions'][] = ['edge_id'=>305,'rule'=>'custom_rule','params'=>['handler'=>'audit_handler']];
        $g = (new ArrayGraphLoader($p,allowedCustomHandlers:['audit_handler']))->load('mermaid.roundtrip');
        $source = (new MermaidExporter())->export($g,mode:'rich');
        $accepted = (new MermaidImporter(engineVersion:'1.0.0',allowedCustomHandlers:['audit_handler'],compatibilityMode:CompatibilityMode::STRICT))->import($source);
        self::assertSame('1.2.3',$accepted['graph_version']);
        $this->expectException(ExecKernelException::class);
        (new MermaidImporter(engineVersion:'1.0.0',allowedCustomHandlers:[]))->import($source);
    }

    public function testVisualIsNotPresentedAsALosslessImportFormat(): void
    {
        $this->expectException(MermaidSyntaxError::class);
        (new MermaidImporter(engineVersion:'1.0.0'))->import((new MermaidExporter())->export(self::graph()));
    }

    public function testRichAllowsWhitespaceAndCrlfButNotStructuralEdits(): void
    {
        $source = (new MermaidExporter())->export(self::graph(),mode:'rich');
        $formatted = "\r\n" . str_replace("\n"," \r\n",$source);
        $p = (new MermaidImporter(engineVersion:'1.0.0'))->import($formatted);
        self::assertEquals(self::graph(),(new ArrayGraphLoader($p))->load('mermaid.roundtrip'));
    }

    public function testCliExportsVisualAndRichWithoutReorderingGraph(): void
    {
        $path = tempnam(sys_get_temp_dir(),'mermaid-source-');
        $out = tempnam(sys_get_temp_dir(),'mermaid-output-');
        unlink($out); // export requires a new output artifact
        try {
            file_put_contents($path,json_encode(self::payload(),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/execkernel').' graph export '.escapeshellarg($path);
            exec($cmd.' --format=mermaid --lang=en --orientation=LR 2>&1',$visual,$status);
            self::assertSame(0,$status,implode("\n",$visual));
            self::assertStringContainsString('Start English',implode("\n",$visual));
            exec($cmd.' --format=mermaid-rich --out='.escapeshellarg($out).' 2>&1',$rich,$status);
            self::assertSame(0,$status,implode("\n",$rich));
            $p = (new MermaidImporter(engineVersion:'1.0.0'))->import(file_get_contents($out));
            self::assertEquals(self::graph(),(new ArrayGraphLoader($p))->load('mermaid.roundtrip'));
        } finally {
            unlink($path);
            unlink($out);
        }
    }

    public function testProjectionMismatchHasExplicitReasonAndResetsIdMap(): void
    {
        $source = (new MermaidExporter())->export(self::graph(),mode:'rich');
        $importer = new MermaidImporter(engineVersion:'1.0.0');
        $importer->import($source);
        try {
            $importer->import(str_replace('E305 · Finalizar','E305 · Changed',$source));
            self::fail('Modified projection was accepted.');
        } catch (MermaidSyntaxError $e) {
            self::assertSame('rich_projection_mismatch',$e->context['reason']);
            self::assertSame([],$importer->lastIdMap());
        }
    }

    public function testRichEnvelopeDoesNotBypassStructuralValidation(): void
    {
        $g = self::graph();
        $projection = (new MermaidExporter())->export($g);
        $dsl = str_replace('edge 400: 5 -> 70','edge 400: 5 -> 999',(new FlowDslExporter())->export($g));
        $this->expectException(ExecKernelException::class);
        (new MermaidImporter(engineVersion:'1.0.0'))->import(MermaidDocument::encode($projection,$dsl,null));
    }

    public function testRichRejectsIncompatibleEngineVersion(): void
    {
        $source = (new MermaidExporter())->export(self::graph(),mode:'rich');
        $this->expectException(ExecKernelException::class);
        (new MermaidImporter(engineVersion:'2.0.0',compatibilityMode:CompatibilityMode::STRICT))->import($source);
    }

    public function testExplicitSchemaPolicyDoesNotOverwriteEmbeddedVersion(): void
    {
        $source = (new MermaidExporter())->export(self::graph(),mode:'rich');
        try {
            (new MermaidImporter(engineVersion:'1.0.0',schemaVersion:'1.1'))->import($source);
            self::fail('Version conflict was accepted.');
        } catch (MermaidSyntaxError $e) {
            self::assertSame('rich_schema_version_mismatch',$e->context['reason']);
        }
    }

    public function testCliReadsCanonicalFlowDslAndRequiresExplicitWebhookOptIn(): void
    {
        $dir = sys_get_temp_dir().'/mermaid-cli-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        $path = $dir.'/graph.flowdsl';
        $out = $dir.'/graph.mmd';
        try {
            $g = self::graph(true);
            file_put_contents($path,(new FlowDslExporter())->export($g));
            $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/execkernel').' graph export '.escapeshellarg($path);
            exec($cmd.' --format=mermaid-rich --out='.escapeshellarg($out).' 2>&1',$messages,$status);
            self::assertNotSame(0,$status);
            self::assertFileDoesNotExist($out);
            exec($cmd.' --format=mermaid-rich --include-webhooks --out='.escapeshellarg($out).' 2>&1',$messages,$status);
            self::assertSame(0,$status,implode("\n",$messages));
            $payload = (new MermaidImporter(engineVersion:'1.0.0'))->import(file_get_contents($out));
            self::assertEquals($g,(new ArrayGraphLoader($payload))->load('mermaid.roundtrip'));
        } finally {
            @unlink($path);
            @unlink($out);
            rmdir($dir);
        }
    }
}
