<?php
declare(strict_types=1);

use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphCliContractAuditTest extends TestCase
{
    private static function payload(): array
    {
        return [
            'graph_code'=>'cli-audit','graph_id'=>0,'root_node_id'=>0,
            'default_lang'=>'es','allowed_langs'=>['es','en'],
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-2,'is_terminal'=>true],['id'=>3,'is_terminal'=>true]],
            'edges'=>[['id'=>90,'from'=>0,'to'=>3],['id'=>-5,'from'=>0,'to'=>-2]],
            'metadata'=>[
                ['id'=>11,'node_id'=>0,'lang'=>'en','title'=>'English'],
                ['id'=>10,'node_id'=>0,'lang'=>'es','title'=>'Español'],
                ['id'=>12,'node_id'=>-2,'lang'=>'es','title'=>'Fin dos'],
                ['id'=>13,'node_id'=>3,'lang'=>'es','title'=>'Fin tres'],
            ],
            'labels'=>[
                ['edge_id'=>90,'lang'=>'en','text'=>'English label'],
                ['edge_id'=>90,'lang'=>'es','text'=>'Etiqueta'],
                ['edge_id'=>-5,'lang'=>'es','text'=>'Segunda'],
            ],
            'conditions'=>[
                ['edge_id'=>90,'rule'=>'visited_node','params'=>['node_id'=>0]],
                ['edge_id'=>90,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
            ],
        ];
    }

    private static function invokeCli(string $source,array $args,string $binary='execkernel',string $extension='json'): array
    {
        $dir=sys_get_temp_dir().'/graph-cli-audit-'.bin2hex(random_bytes(8));
        mkdir($dir,0700);
        $path=$dir.'/input.'.$extension;
        file_put_contents($path,$source);
        $command=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/'.$binary);
        foreach ($args as $arg) $command.=' '.escapeshellarg($arg==='@input'?$path:$arg);
        try {
            $p=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($p)) throw new RuntimeException('Cannot launch CLI');
            if (in_array('-',$args,true)) fwrite($pipes[0],$source);
            fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);
            self::assertSame($source,file_get_contents($path),'Input mutated by read-only command');
            return [$exit,$stdout,$stderr,json_decode($stdout,true)];
        } finally {unlink($path);rmdir($dir);}
    }
    private static function encode(array $p):string {
        return json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }
    public static function invalid():iterable {
        yield 'conflicting graph alias'=>[static function(array &$p):void {$p['graphCode']='other';}];
        yield 'conflicting edge alias'=>[static function(array &$p):void {$p['edges'][0]['toNode']=-2;}];
        yield 'string graph id'=>[static function(array &$p):void {$p['graph_id']='0';}];
        yield 'malformed language configuration'=>[static function(array &$p):void {$p['allowed_langs']=['es',42];}];
        yield 'invalid webhook'=>[static function(array &$p):void {$p['webhooks']=[['url'=>'not-a-url','events'=>['terminal.reached']]];}];
        yield 'dangling'=>[static function(array &$p):void {$p['edges'][0]['to']=9999;}];
    }
    #[DataProvider('invalid')]
    public function testInvalidGraphNeverReportsSuccess(callable $mutate):void
    {
        $p=self::payload();$mutate($p);$s=self::encode($p);
        foreach ([['validate','@input','--json'],['lint','@input','--json'],['explain','@input','--json'],['graph','stats','@input','--json']] as $args) {
            [$rc,$out,$err,$d]=self::invokeCli($s,$args);
            self::assertNotSame(0,$rc,$out.$err);
            self::assertIsArray($d,$out.$err);
            self::assertFalse($d['ok']);
            self::assertNotSame('EK-SYS-001',$d['error']['ek_code']);
        }
        [$rc,$out,$err,$d]=self::invokeCli($s,['@input'],'ek-validate-graph');
        self::assertNotSame(0,$rc,$out.$err);
        self::assertSame('error',$d['status']);
    }
    public function testExplainPreservesEvaluationOrderAndRuntimeFallback():void
    {
        [$rc,$out,$err,$d]=self::invokeCli(self::encode(self::payload()),['explain','@input','--lang=fr','--json']);
        self::assertSame(0,$rc,$out.$err);
        $root=array_values(array_filter($d['data']['nodes'],static fn($n)=>$n['id']===0))[0];
        self::assertSame('Español',$root['title']);
        self::assertSame([90,-5],array_column($root['edges'],'id'));
        self::assertSame('Etiqueta',$root['edges'][0]['label']);
        self::assertSame(['visited_node','context_value'],array_column($root['edges'][0]['conditions'],'rule'));
        self::assertSame(1.0,$root['edges'][0]['conditions'][1]['params']['value']);
    }
    public function testNestedAndYamlAndDslUseSameHydratedGraph():void
    {
        $p=self::payload();
        $g=(new JsonGraphLoader())->load(self::encode($p));
        $dsl=(new \ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter())->export($g);
        $nested=['graph'=>['code'=>'nested','id'=>0,'startNode'=>0,'defaultLang'=>'es','allowedLangs'=>['es']],
            'nodes'=>[['id'=>0,'metadata'=>['title'=>['es'=>'Inicio']]],['id'=>-2,'type'=>'terminal','metadata'=>['title'=>['es'=>'Fin']]]],
            'edges'=>[['id'=>-5,'from'=>0,'to'=>-2,'labels'=>[['lang'=>'es','text'=>'Continuar']]]]];
        foreach ([[self::encode($p),'json',3],[\Symfony\Component\Yaml\Yaml::dump($p,8,2),'yaml',3],[$dsl,'flowdsl',3],[self::encode($nested),'json',2]] as [$s,$ext,$count]) {
            [$rc,$out,$err,$d]=self::invokeCli($s,['validate','@input','--json'],'execkernel',$ext);
            self::assertSame(0,$rc,$out.$err);
            self::assertSame($count,$d['summary']['nodes']);
        }
    }
    public function testFlexibleWarningsAreVisibleInEveryDiagnosticAndExport():void
    {
        $p=self::payload();$p['conditions'][1]['params']['operator']='bad';
        $s=self::encode($p);
        [$rc,$out,$err,$d]=self::invokeCli($s,['validate','@input','--json']);
        self::assertNotSame(0,$rc,$out.$err);
        foreach ([['lint','@input','--json'],['explain','@input','--json'],['graph','stats','@input','--json']] as $args) {
            [$rc,$out,$err,$d]=self::invokeCli($s,$args);
            self::assertSame(0,$rc,$out.$err);
            self::assertGreaterThan(0,$d['summary']['warnings']);
            self::assertContains('condition_parameters',array_column($d['data']['warnings'],'rule'));
        }
        [$rc,$out,$err,$d]=self::invokeCli($s,['graph','export','@input','--format=json']);
        self::assertSame(0,$rc,$out.$err);
        self::assertIsArray($d);
        self::assertStringContainsString('condition_parameters',$err);
    }
    public function testStrictCustomAllowlistExplicitEmptyAndRepeated():void
    {
        $p=self::payload();
        $p['conditions']=[['edge_id'=>90,'rule'=>'custom_rule','params'=>['handler'=>'a']],['edge_id'=>-5,'rule'=>'custom_rule','params'=>['handler'=>'b']]];
        $s=self::encode($p);
        [$rc,$out,$err,$d]=self::invokeCli($s,['validate','@input','--json','--allow-custom-handler=a','--allow-custom-handler=b']);
        self::assertSame(0,$rc,$out.$err);
        [$rc,$out,$err,$d]=self::invokeCli($s,['lint','@input','--json','--allowed-custom-handlers=']);
        self::assertNotSame(0,$rc,$out.$err);
        [$rc,$out,$err,$d]=self::invokeCli($s,['lint','@input','--json','--allowed-custom-handlers=a,b']);
        self::assertSame(0,$rc,$out.$err);
    }
    public function testScopedOptionsAndMachineReadableErrors():void
    {
        $s=self::encode(self::payload());
        [$rc,$out,$err,$d]=self::invokeCli($s,['validate','--json','@input']);
        self::assertSame(0,$rc,$out.$err);
        foreach ([['validate','@input','--json','--typo'],['validate','@input','extra','--json'],['explain','@input','--lang','--json'],['graph','stats','@input','--json','--json=false']] as $args) {
            [$rc,$out,$err,$d]=self::invokeCli($s,$args);
            self::assertSame(4,$rc,$out.$err);
            self::assertSame(false,$d['ok']);
            self::assertSame('EK-LOADER-004',$d['error']['ek_code']);
        }
    }
    public function testDuplicateJsonFieldsNotHiddenByDecoder():void
    {
        $s=self::encode(self::payload());
        $s=str_replace('"graph_code":"cli-audit"','"graph_code":"other","graph_code":"cli-audit"',$s);
        try {(new JsonGraphLoader())->load($s);self::fail('Duplicate graph identity accepted');}
        catch(ExecKernelException $e){self::assertNotSame('',$e->ekCode);}
        [$rc,$out,$err,$d]=self::invokeCli($s,['validate','@input','--json']);
        self::assertSame(4,$rc,$out.$err);
        self::assertFalse($d['ok']);
    }

    public function testStdinAndStandaloneUseTheSameValidationPolicy():void
    {
        $s=self::encode(self::payload());
        foreach ([['execkernel',['validate','--json','-']],['ek-validate-graph',['-']]] as [$bin,$args]) {
            [$rc,$out,$err,$d]=self::invokeCli($s,$args,$bin);
            self::assertSame(0,$rc,$out.$err);
            self::assertSame('',$err);
            self::assertIsArray($d);
        }
        $p=self::payload();$p['edges'][0]['to']=9999;
        [$rc,$out,$err,$d]=self::invokeCli(self::encode($p),['validate','@input','--json']);
        self::assertSame(1,$rc,$out.$err);
        self::assertSame('EK-SEC-LOD-001',$d['error']['ek_code']);
        self::assertSame('EK-GRAPH-010',$d['error']['context']['validation_ek_code']);
        [$rc,$out,$err,$d]=self::invokeCli(self::encode($p),['@input'],'ek-validate-graph');
        self::assertSame(2,$rc,$out.$err);
        self::assertSame('EK-GRAPH-010',$d['context']['validation_ek_code']);
    }

    public function testDuplicatesAcrossJsonScopesAndYamlRootAliases():void
    {
        $s=self::encode(self::payload());
        $bad=[
            [str_replace('"node_id":0','"node_id":3,"node\u005fid":0',$s),'json'],
            [str_replace('"to":3','"to":-2,"to":3',$s),'json'],
            ['{"rootNodeId":0,'.substr($s,1),'json'],
            [\Symfony\Component\Yaml\Yaml::dump(self::payload(),8,2)."rootNodeId: 0\n",'yaml'],
            [\Symfony\Component\Yaml\Yaml::dump(self::payload(),8,2)."graph_code: cli-audit\n",'yaml'],
        ];
        foreach ($bad as [$source,$ext]) {
            [$rc,$out,$err,$d]=self::invokeCli($source,['validate','@input','--json'],'execkernel',$ext);
            self::assertSame(4,$rc,$out.$err);
            self::assertSame(false,$d['ok']);
        }
        // Key names in independent rows and escaped content are legitimate.
        $p=self::payload();$p['metadata'][0]['extras']=['root_node_id'=>0,'quoted'=>'{"x":1,"x":2}'];
        [$rc,$out,$err,$d]=self::invokeCli(self::encode($p),['validate','@input','--json']);
        self::assertSame(0,$rc,$out.$err);
    }

    public function testNonFinitePortableInputRejectedWithoutInternalError():void
    {
        $json=str_replace('"value":1.0','"value":1e400',self::encode(self::payload()));
        [$rc,$out,$err,$d]=self::invokeCli($json,['lint','@input','--json']);
        self::assertSame(4,$rc,$out.$err);
        self::assertSame('non_portable_input',$d['error']['context']['reason']);
    }

    public function testStatsRetainsIdentityAndDeclaredLanguages():void
    {
        [$rc,$out,$err,$d]=self::invokeCli(self::encode(self::payload()),['graph','stats','@input','--json']);
        self::assertSame(0,$rc,$out.$err);
        self::assertSame(0,$d['data']['graph_id']);
        self::assertSame(0,$d['data']['root_node_id']);
        self::assertSame(['es','en'],$d['data']['allowed_langs']);
    }

}
