<?php

declare(strict_types=1);

use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class SchemaInterchangeAuditTest extends TestCase
{
    private static function flat(): array
    {
        return [
            'graph_code'=>'schema-roundtrip', 'graph_id'=>0, 'root_node_id'=>-4,
            'graph_version'=>'1.2.3', 'dsl_version'=>'1.0', 'schema_version'=>'1.0',
            'default_lang'=>null, 'allowed_langs'=>['en','es'],
            'nodes'=>[
                ['id'=>5,'is_terminal'=>true],
                ['id'=>-4,'is_terminal'=>false,'webhooks'=>[['url'=>'https://example.test/n','events'=>['node.enter']]]],
                ['id'=>9,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>7,'from'=>-4,'to'=>9,'webhooks'=>[['url'=>'https://example.test/e','events'=>['edge.chosen']]]],
                ['id'=>0,'from'=>-4,'to'=>5],
            ],
            'labels'=>[
                ['edge_id'=>7,'lang'=>'es','text'=>'Primera','description'=>'Descripción','extras'=>['score'=>1.0,'text'=>'001']],
                ['edge_id'=>7,'lang'=>'en','text'=>'First'],
                ['edge_id'=>0,'lang'=>'en','text'=>'Second'],
            ],
            'metadata'=>[
                ['id'=>42,'node_id'=>-4,'lang'=>'es','title'=>'Inicio','extras'=>['a'=>[1.0,1,'true','2026-01-01',null,false],'b'=>['x'=>3,'y'=>2]]],
                ['id'=>-2,'node_id'=>-4,'lang'=>'en','title'=>'Start','description'=>"line\nbreak"],
            ],
            'outputs'=>[
                ['node_id'=>9,'type'=>'redirect','url'=>'https://example.test/end','lang'=>'es'],
                ['node_id'=>9,'type'=>'content','content'=>'done','lang'=>'en'],
            ],
            'conditions'=>[
                ['edge_id'=>7,'rule'=>'visited_node','params'=>['node_id'=>-4]],
                ['edge_id'=>7,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0],'version'=>'1.0.0'],
            ],
            'webhooks'=>[['url'=>'https://example.test/g','events'=>['terminal.reached'],'secret'=>'synthetic-only']],
        ];
    }

    private static function nested(): array
    {
        return [
            'graph'=>['code'=>'nested-order','id'=>-5,'startNode'=>20,'allowedLangs'=>['es','en']],
            'nodes'=>[
                ['id'=>90,'type'=>'terminal'],
                ['id'=>20,'metadata'=>['title'=>['es'=>'Primero','en'=>'First'],'extras'=>['es'=>['x'=>1.0]]]],
                ['id'=>5,'type'=>'terminal'],
            ],
            'edges'=>[
                ['id'=>305,'from'=>20,'to'=>90,'labels'=>[['lang'=>'es','text'=>'Uno'],['lang'=>'en','text'=>'One']]],
                ['id'=>101,'from'=>20,'to'=>5],
            ],
            'terminals'=>[],
        ];
    }

    public function testFlatSchemaImporterSharesLoaderAndKeepsStrictValues(): void
    {
        $payload=self::flat();
        $expected=(new ArrayGraphLoader($payload))->load('schema-roundtrip');
        $actual=(new SchemaImporter())->importJson($payload);
        self::assertSame((new FlowDslExporter())->export($expected),(new FlowDslExporter())->export($actual));
        self::assertSame(1.0,$actual->conditionsByEdge[7][1]->params['value']);
        self::assertSame([7,0],array_map(static fn($e)=>$e->id,$actual->edgesFrom[-4]));
        self::assertSame(['es','en'],array_keys($actual->metadataByNode[-4]));
    }

    public function testCompleteGraphExportAndReimportIsExactAcrossEncodings(): void
    {
        $graph=(new ArrayGraphLoader(self::flat()))->load('schema-roundtrip');
        $exporter=new GraphSchemaExporter();
        $json=$exporter->export($graph,'json');
        $yaml=$exporter->export($graph,'yaml');
        $importer=new SchemaImporter();
        foreach ([(new JsonGraphLoader())->load($json),$importer->importJson(json_decode($json,true,512,JSON_THROW_ON_ERROR)),
            $importer->importJson(Yaml::parse($yaml)), $importer->importDsl((new FlowDslExporter())->export($graph))] as $actual) {
            self::assertSame($json,$exporter->export($actual,'json'));
            self::assertSame($yaml,$exporter->export($actual,'yaml'));
            self::assertSame((new FlowDslExporter())->export($graph),(new FlowDslExporter())->export($actual));
            self::assertSame(1.0,$actual->conditionsByEdge[7][1]->params['value']);
            self::assertSame([7,0],array_map(static fn($e)=>$e->id,$actual->edgesFrom[-4]));
            self::assertSame(['es','en'],array_keys($actual->labelsByEdge[7]));
            self::assertSame(['es','en'],array_keys($actual->metadataByNode[-4]));
            self::assertSame($graph->graphWebhooks,$actual->graphWebhooks);
            self::assertSame($graph->webhooksByNode,$actual->webhooksByNode);
            self::assertSame($graph->webhooksByEdge,$actual->webhooksByEdge);
            self::assertSame(0,$actual->graphId);
            self::assertNull($actual->defaultLang);
            self::assertSame([], $actual->outputsByNode[5]);
        }
    }

    public function testLegacyNestedDoesNotSortDeclaredOrderOrDropIdentity(): void
    {
        $g=(new SchemaImporter())->importJson(self::nested());
        self::assertSame(-5,$g->graphId);
        self::assertSame([90,20,5],array_keys($g->nodesById));
        self::assertSame([305,101],array_map(static fn($e)=>$e->id,$g->edgesFrom[20]));
        self::assertSame(['es','en'],array_keys($g->labelsByEdge[305]));
        self::assertSame(['es','en'],array_keys($g->metadataByNode[20]));
        self::assertSame(['x'=>1.0],$g->metadataByNode[20]['es']->extras);
    }

    public static function badNested(): iterable
    {
        yield 'conflicting language aliases'=>[static function(array &$p):void {$p['graph']['defaultLang']='es';$p['graph']['default_lang']='en';}];
        yield 'conflicting graph version aliases'=>[static function(array &$p):void {$p['graph']['version']='1.0.0';$p['graph']['graph_version']='2.0.0';}];
        yield 'invalid graph id'=>[static function(array &$p):void {$p['graph']['id']='-5';}];
        yield 'mixed representation'=>[static function(array &$p):void {$p['graph_code']='other';}];
        yield 'malformed time rule block'=>[static function(array &$p):void {$p['edges'][0]['time_rules']='bad';}];
        yield 'conflicting label identity'=>[static function(array &$p):void {$p['edges'][0]['labels'][0]['edge_id']=101;}];
        yield 'metadata extra wrong type'=>[static function(array &$p):void {$p['nodes'][1]['metadata']['extras']['es']=123;}];
    }

    #[DataProvider('badNested')]
    public function testMalformedNestedDataCannotBeSilentlyDiscarded(callable $change): void
    {
        $p=self::nested();$change($p);
        $this->expectException(ExecKernelException::class);
        (new SchemaImporter())->importJson($p);
    }

    public function testFlatAliasesAndStrictPolicyCannotBeBypassed(): void
    {
        $p=self::flat();$p['graphCode']='other';
        try {(new SchemaImporter())->importJson($p);self::fail('Conflicting alias accepted');}
        catch(ExecKernelException $e){self::assertNotSame('', $e->ekCode);}
        $p=self::flat();$p['strict_validation']=false;
        $this->expectException(ExecKernelException::class);
        (new SchemaImporter(strict:true))->importJson($p);
    }

    public function testNestedWebhookScopesAndOutputOrderingArePreserved(): void
    {
        $p=self::nested();
        $p['graph']['webhooks']=[['url'=>'https://example.test/g','events'=>['terminal.reached']]];
        $p['nodes'][1]['webhooks']=[['url'=>'https://example.test/n','events'=>['node.enter']]];
        $p['edges'][0]['webhooks']=[['url'=>'https://example.test/e','events'=>['edge.chosen']]];
        $p['terminals']=[
            ['nodeId'=>90,'type'=>'redirect','url'=>'https://example.test/end'],
            ['nodeId'=>90,'type'=>'content','content'=>'second'],
        ];
        $g=(new SchemaImporter())->importJson($p);
        self::assertSame('https://example.test/g',$g->graphWebhooks[0]['url']);
        self::assertSame('https://example.test/n',$g->webhooksByNode[20][0]['url']);
        self::assertSame('https://example.test/e',$g->webhooksByEdge[305][0]['url']);
        self::assertSame(['redirect','content'],array_map(static fn($o)=>$o->type,$g->outputsByNode[90]));
        $ex=new GraphSchemaExporter();
        $restored=(new SchemaImporter())->importJson($ex->toPayload($g));
        self::assertSame($ex->export($g),$ex->export($restored));
    }

    public function testFlatStrictFlagsAndWarnings(): void
    {
        $p=self::flat();
        $p['conditions'][1]['params']['operator']='invalid-op';
        $importer=new SchemaImporter();
        $g=$importer->importJson($p);
        self::assertSame('invalid-op',$g->conditionsByEdge[7][1]->params['operator']);
        self::assertNotEmpty($importer->warnings());
        $importer->importJson(self::flat());
        self::assertSame([],$importer->warnings());
        foreach ([['strict'=>'true'],['strict_validation'=>true,'strict'=>false]] as $bad) {
            try {
                $importer->importJson(self::flat()+$bad);
                self::fail('Ambiguous validation policy accepted');
            } catch(ExecKernelException $e) {
                self::assertNotSame('',$e->ekCode);
            }
        }
    }

    public function testCliExportUsesPortableGraphInsteadOfSortingRawRows(): void
    {
        $p=self::flat();
        $g=(new ArrayGraphLoader($p))->load('schema-roundtrip');
        $ex=new GraphSchemaExporter();
        $dir=sys_get_temp_dir().'/schema-interchange-'.bin2hex(random_bytes(8));
        mkdir($dir,0700);
        $input=$dir.'/input.json';
        $yaml=$dir.'/export.yaml';
        $dsl=$dir.'/input.flowdsl';
        file_put_contents($input,json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        file_put_contents($dsl,(new FlowDslExporter())->export($g));
        $cli=static function(string $path,string $format):array {
            $command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/execkernel')
                .' graph export '.escapeshellarg($path).' --format='.escapeshellarg($format);
            $lines=[];$code=0;exec($command.' 2>&1',$lines,$code);
            return [$code,implode("\n",$lines)];
        };
        try {
            [$code,$json]=$cli($input,'json');
            self::assertSame(0,$code,$json);
            self::assertSame($ex->export($g),$json);
            [$code,$yamlText]=$cli($input,'yaml');
            self::assertSame(0,$code,$yamlText);
            self::assertSame($ex->toPayload($g),Yaml::parse($yamlText));
            file_put_contents($yaml,$yamlText);
            foreach ([$yaml,$dsl] as $path) {
                [$code,$json]=$cli($path,'json');
                self::assertSame(0,$code,$json);
                self::assertSame($ex->export($g),$json);
            }
            $p['edges'][0]['to']=9999;
            file_put_contents($input,json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            [$code,$output]=$cli($input,'json');
            self::assertNotSame(0,$code,$output);
            self::assertNull(json_decode($output,true));
        } finally {
            foreach ([$input,$yaml,$dsl] as $path) if (is_file($path)) unlink($path);
            rmdir($dir);
        }
    }

}
