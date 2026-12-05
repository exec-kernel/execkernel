<?php
declare(strict_types=1);

use ExecKernel\Application\GraphInspection;
use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Engine\{DebugPayloadBuilder,FixedTimeProvider};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,SessionState};
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Exporter\GraphSchemaExporter;
use ExecKernel\Infrastructure\Importer\{MermaidImporter,SchemaImporter};
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\{ArrayGraphLoader,JsonGraphLoader};
use PHPUnit\Framework\TestCase;

final class ToolingInteroperabilityAuditTest extends TestCase
{
    private const NOW=1700000000;
    private static function encode(array $p):string {
        return json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE);
    }
    private static function fixture():array {
        return [
            'graph_code'=>'interop.v1','graph_id'=>0,'root_node_id'=>-2,
            'graph_version'=>'1.2.3','dsl_version'=>'1.0','schema_version'=>'1.0',
            'default_lang'=>'es','allowed_langs'=>['es','en'],
            'nodes'=>[['id'=>0],['id'=>-2],['id'=>7,'is_terminal'=>true],['id'=>9,'is_terminal'=>true]],
            'edges'=>[['id'=>90,'from'=>-2,'to'=>0],['id'=>-5,'from'=>-2,'to'=>9],['id'=>0,'from'=>0,'to'=>7]],
            'metadata'=>[
                ['id'=>41,'node_id'=>-2,'lang'=>'es','title'=>'Inicio ñ','extras'=>['types'=>[1.0,1,'01',false,null]]],
                ['id'=>42,'node_id'=>-2,'lang'=>'en','title'=>'Start'],
                ['id'=>43,'node_id'=>0,'lang'=>'es','title'=>'Paso'],
                ['id'=>44,'node_id'=>7,'lang'=>'es','title'=>'Fin'],
                ['id'=>45,'node_id'=>9,'lang'=>'es','title'=>'Otro fin'],
            ],
            'labels'=>[
                ['edge_id'=>90,'lang'=>'es','text'=>'Primera','extras'=>['n'=>1.0]],
                ['edge_id'=>90,'lang'=>'en','text'=>'First'],
                ['edge_id'=>-5,'lang'=>'es','text'=>'Alternativa'],
                ['edge_id'=>0,'lang'=>'es','text'=>'Terminar'],
            ],
            'conditions'=>[
                ['edge_id'=>90,'rule'=>'visited_node','params'=>['node_id'=>-2]],
                ['edge_id'=>90,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0],'version'=>'1.0.0'],
                ['edge_id'=>0,'rule'=>'session_age','params'=>['min'=>2,'max'=>10]],
            ],
            'outputs'=>[
                ['node_id'=>7,'type'=>'redirect','url'=>'https://example.test/end','lang'=>'es'],
                ['node_id'=>7,'type'=>'content','content'=>"Fin\nñ",'lang'=>'es'],
            ],
            'webhooks'=>[['url'=>'https://example.test/not-called','events'=>['terminal.reached'],'secret'=>'synthetic-test-only']],
        ];
    }

    private static function command(array $args,string $binary='execkernel',string $stdin=''):array {
        $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/'.$binary);
        foreach ($args as $arg) $cmd.=' '.escapeshellarg($arg);
        $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($p)) throw new RuntimeException('Could not run CLI');
        if ($stdin!=='') fwrite($pipes[0],$stdin);
        fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);
        return [proc_close($p),$out,$err];
    }
    private static function decoded(array $result):array {
        [$exit,$out,$err]=$result;
        self::assertSame(0,$exit,$err.$out);
        $decoded=json_decode($out,true,512,JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }
    private static function behavior(Graph $graph):array {
        $engine=(new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::NOW),
            debugPayloadBuilder:new DebugPayloadBuilder());
        $start=$engine->start($graph,'en',new Context(['n'=>1.0]),debug:true,timestamp:self::NOW);
        self::assertSame(-2,$start->state->currentNodeId);
        $one=$engine->choose($graph,$start->state,90,'en',debug:true,timestamp:self::NOW+1);
        self::assertSame(0,$one->state->currentNodeId);
        $early=$engine->getPayload($graph,$one->state,'es',true,timestamp:self::NOW+1);
        $later=$engine->getPayload($graph,$one->state,'es',true,timestamp:self::NOW+2);
        self::assertSame('blocked',$early['debug']['edges'][0]['availability']);
        self::assertSame('available',$later['debug']['edges'][0]['availability']);
        $end=$engine->choose($graph,$one->state,0,'es',debug:true,timestamp:self::NOW+2);
        self::assertSame(7,$end->state->currentNodeId);
        self::assertSame([90,0],$end->state->history->edges());
        self::assertSame([-2,0,7],$end->state->history->nodes());
        $wrong=$engine->start($graph,'es',new Context(['n'=>1]),debug:true,timestamp:self::NOW);
        self::assertSame('blocked',$wrong->payload['debug']['edges'][0]['availability']);
        return [$start->payload,$one->payload,$early,$later,$end->payload,$end->state->toArray(),$wrong->payload];
    }

    public function testCompleteToolingChainAndRuntimeEquivalence():void {
        $dir=sys_get_temp_dir().'/ek-interop-'.bin2hex(random_bytes(8));mkdir($dir,0700);
        try {
            $source=$dir.'/source.json';$yaml=$dir.'/graph.yaml';$json=$dir.'/restored.json';
            $dsl=$dir.'/graph.flowdsl';$rich=$dir.'/graph.mmd';$state=$dir.'/state.json';
            $input=self::encode(self::fixture());file_put_contents($source,$input);
            $base=(new JsonGraphLoader())->load($source);
            $exporter=new GraphSchemaExporter();$canonical=$exporter->export($base);
            $expected=self::behavior($base);
            foreach ([[$source,'yaml',$yaml],[$yaml,'json',$json]] as [$in,$format,$out]) {
                [$rc,$stdout,$stderr]=self::command(['graph','export',$in,'--format='.$format,'--out='.$out]);
                self::assertSame(0,$rc,$stderr);self::assertSame('',$stdout);
            }
            self::assertSame($canonical,file_get_contents($json));
            file_put_contents($dsl,(new FlowDslExporter())->export($base));
            [$rc,$stdout,$stderr]=self::command(['graph','export',$dsl,'--format=mermaid-rich','--include-webhooks','--out='.$rich]);
            self::assertSame(0,$rc,$stderr);
            $richPayload=(new MermaidImporter('1.0.0'))->import(file_get_contents($rich));
            $graphs=[
                (new JsonGraphLoader())->load($json),
                (new SchemaImporter())->importJson(\Symfony\Component\Yaml\Yaml::parseFile($yaml)),
                (new SchemaImporter())->importDsl(file_get_contents($dsl)),
                (new ArrayGraphLoader($richPayload))->load('interop.v1'),
            ];
            foreach ($graphs as $g) {
                self::assertSame($canonical,$exporter->export($g));
                self::assertSame(GraphInspection::fromGraph($base),GraphInspection::fromGraph($g));
                self::assertSame($expected,self::behavior($g));
            }
            foreach ([$source,$yaml,$json,$dsl] as $path) {
                foreach ([['validate',$path,'--json'],['lint',$path,'--json'],['graph','stats',$path,'--json'],['explain',$path,'--lang=fr','--json']] as $args) {
                    $doc=self::decoded(self::command($args));self::assertTrue($doc['ok']);
                    self::assertSame(4,$doc['summary']['nodes']);self::assertSame(3,$doc['summary']['edges']);
                    if ($doc['command']==='explain') {
                        $root=array_values(array_filter($doc['data']['nodes'],static fn($n)=>$n['id']===-2))[0];
                        self::assertSame([90,-5],array_column($root['edges'],'id'));
                        self::assertSame('Primera',$root['edges'][0]['label']);
                        self::assertSame(['visited_node','context_value'],array_column($root['edges'][0]['conditions'],'rule'));
                    }
                }
                $snap=self::decoded(self::command([$path],'ek-validate-graph'));
                self::assertSame('ok',$snap['status']);
            }
            $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(self::NOW));
            $start=$engine->start($base,'es',new Context(['n'=>1.0]),timestamp:self::NOW);
            $one=$engine->choose($base,$start->state,90,'es',timestamp:self::NOW+1);
            $stateBytes=self::encode($one->state->toArray());file_put_contents($state,$stateBytes);
            foreach ([$json,$yaml,$dsl] as $path) {
                $observation=self::decoded(self::command(['condition','--graph='.$path,'--state='.$state,'--edge=0','--timestamp='.(self::NOW+2)],'ek-debug'));
                self::assertTrue($observation['allowed']);self::assertTrue($observation['navigation']['allowed']);
                self::assertFalse($observation['effects_executed']);
                self::assertStringNotContainsString('synthetic-test-only',self::encode($observation));
            }
            $export=(new StateExporter(timeSnapshot:['timestamp'=>self::NOW+1]))->exportAsJson($base,$one->state,'es');
            self::assertSame(1.0,json_decode($export,true,512,JSON_THROW_ON_ERROR)['context']['values']['n']);
            self::assertSame($stateBytes,file_get_contents($state));
            self::assertSame($input,file_get_contents($source));
            // Rich Mermaid is explicitly opt-in for configuration; visual is not an interchange artifact.
            [$rc,$stdout,$stderr]=self::command(['graph','export',$source,'--format=mermaid-rich']);
            self::assertNotSame(0,$rc);self::assertSame('',$stdout);
            [$rc,$visual,$stderr]=self::command(['graph','export',$source,'--format=mermaid']);
            self::assertSame(0,$rc,$stderr);self::assertStringNotContainsString('synthetic-test-only',$visual);
        } finally {foreach(glob($dir.'/*') as $f) unlink($f);rmdir($dir);}
    }

    public function testStrictDocumentPolicyCannotDivergeAcrossAdapters():void {
        $flat=self::fixture();$flat['strict_validation']=false;$flat['strict']=true;
        foreach ([
            static fn()=>(new ArrayGraphLoader($flat))->load('interop.v1'),
            static fn()=>(new JsonGraphLoader())->load(self::encode($flat)),
            static fn()=>(new SchemaImporter())->importJson($flat),
        ] as $load) {
            try {$load();self::fail('Contradictory validation policy accepted');}
            catch(ExecKernelException $e){self::assertNotSame('',$e->ekCode);}
        }
    }
    public function testNestedStrictDocumentCannotBeIgnoredOrLeakBetweenImports():void {
        $p=['graph'=>['code'=>'nested-strict','startNode'=>1],
            'nodes'=>[['id'=>1],['id'=>2,'type'=>'terminal']],
            'edges'=>[['id'=>1,'from'=>1,'to'=>2]]];
        $importer=new SchemaImporter();
        self::assertSame('nested-strict',$importer->importJson($p)->graphCode);
        try {$importer->importJson($p+['strict_validation'=>true]);self::fail('Strict nested document accepted without required metadata/labels');}
        catch(ExecKernelException $e){self::assertNotSame('',$e->ekCode);}
        self::assertSame('nested-strict',$importer->importJson($p)->graphCode);
    }

    public function testDocumentPolicyRequiresBooleanWithoutCoercion():void {
        foreach ([null,0,1,'false','true',[]] as $bad) {
            $p=self::fixture();$p['strict']=$bad;
            foreach ([
                static fn()=>(new ArrayGraphLoader($p))->load('interop.v1'),
                static fn()=>(new JsonGraphLoader())->load(self::encode($p)),
                static fn()=>(new SchemaImporter())->importJson($p),
            ] as $load) {
                try {$load();self::fail('Non-boolean document policy accepted');}
                catch(ExecKernelException $e){self::assertSame('invalid_validation_policy',$e->context['reason']);}
            }
        }
        foreach ([['strict'=>true],['strict_validation'=>true,'strict'=>true]] as $flags) {
            $p=self::fixture()+$flags;
            $g=(new SchemaImporter())->importJson($p);
            self::assertSame('interop.v1',$g->graphCode);
        }
    }

    public function testStrictCallerAndStrictDocumentNeverDowngrade():void {
        $p=self::fixture();$p['labels']=[];
        self::assertSame('interop.v1',(new SchemaImporter())->importJson($p)->graphCode);
        foreach ([
            static fn()=>(new SchemaImporter(strict:true))->importJson($p+['strict'=>false,'strict_validation'=>false]),
            static fn()=>(new SchemaImporter())->importJson($p+['strict'=>true]),
            static fn()=>(new JsonGraphLoader())->load(self::encode($p+['strict_validation'=>true])),
        ] as $load) {
            try {$load();self::fail('Strict policy weakened');}
            catch(ExecKernelException $e){self::assertNotSame('',$e->ekCode);}
        }
        $nested=['graph'=>['code'=>'nested-strict','startNode'=>1],
            'nodes'=>[['id'=>1],['id'=>2,'type'=>'terminal']],
            'edges'=>[['id'=>1,'from'=>1,'to'=>2]]];
        foreach ([
            static fn()=>(new SchemaImporter(strict:true))->importJson($nested+['strict'=>false]),
            static fn()=>(new SchemaImporter())->importJson($nested+['strict'=>true]),
            static fn()=>(new SchemaImporter())->importJson($nested+['strict'=>false,'strict_validation'=>true]),
        ] as $load) {
            try {$load();self::fail('Nested strict policy weakened');}
            catch(ExecKernelException $e){self::assertNotSame('',$e->ekCode);}
        }
    }

    public function testFailedInterchangeDoesNotOverwriteDestination():void {
        $dir=sys_get_temp_dir().'/ek-interop-invalid-'.bin2hex(random_bytes(8));mkdir($dir,0700);
        try {
            $path=$dir.'/graph.json';$target=$dir.'/existing.yaml';
            $sentinel="previous artifact\n";file_put_contents($target,$sentinel);
            $p=self::fixture();$p['strict']=false;$p['strict_validation']=true;
            file_put_contents($path,self::encode($p));
            foreach ([['validate',$path,'--json'],['lint',$path,'--json'],['graph','stats',$path,'--json'],['explain',$path,'--json']] as $args) {
                [$rc,$out,$err]=self::command($args);
                self::assertSame(4,$rc,$out.$err);
                self::assertFalse(json_decode($out,true,512,JSON_THROW_ON_ERROR)['ok']);
            }
            [$rc,$out,$err]=self::command(['graph','export',$path,'--format=yaml','--out='.$target]);
            self::assertNotSame(0,$rc);self::assertSame('',$out);
            self::assertSame($sentinel,file_get_contents($target));
            [$rc,$out,$err]=self::command([$path],'ek-validate-graph');
            self::assertSame(2,$rc,$err.$out);
        } finally {foreach(glob($dir.'/*') as $f) unlink($f);rmdir($dir);}
    }

}
