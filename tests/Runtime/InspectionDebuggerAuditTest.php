<?php
declare(strict_types=1);

use ExecKernel\Application\GraphInspection;
use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,History,SessionState};
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InspectionDebuggerAuditTest extends TestCase
{
    private static function graph(): array {
        return ['graph_code'=>'debug-audit','graph_id'=>0,'root_node_id'=>-2,'graph_version'=>'1.0.0','dsl_version'=>'1.0',
            'nodes'=>[['id'=>-2],['id'=>0],['id'=>3,'is_terminal'=>true]],
            'edges'=>[['id'=>90,'from'=>-2,'to'=>3],['id'=>0,'from'=>-2,'to'=>0],['id'=>-5,'from'=>0,'to'=>3]],
            'metadata'=>[['id'=>1,'node_id'=>-2,'lang'=>'es','title'=>'Inicio'],['id'=>2,'node_id'=>-2,'lang'=>'en','title'=>'Start']],
            'labels'=>[['edge_id'=>90,'lang'=>'es','text'=>'Primera','extras'=>['n'=>1.0]],['edge_id'=>90,'lang'=>'en','text'=>'First']],
            'conditions'=>[
                ['edge_id'=>90,'rule'=>'visited_node','params'=>['node_id'=>-2]],
                ['edge_id'=>90,'rule'=>'context_value','params'=>['key'=>'sensitive','operator'=>'==','value'=>'synthetic-secret']],
                ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
            ],
            'default_lang'=>'es','allowed_langs'=>['es','en']];
    }
    private static function state(array $changes=[]):array {
        return $changes+['graph_code'=>'debug-audit','flow_id'=>987,'current_node'=>-2,'context'=>['sensitive'=>'synthetic-secret','n'=>1.0],
            'history'=>['nodes'=>[-2,0,-2],'edges'=>[90,0]],'created_at'=>-20,'updated_at'=>0,'last_transition_at'=>-1,
            'graph_version'=>'1.0.0','dsl_version'=>'1.0'];
    }
    private static function runDebug(array $args=[],array $stateChanges=[],?array $graph=null,?string $rawState=null):array {
        $dir=sys_get_temp_dir().'/debug-audit-'.bin2hex(random_bytes(8));
        mkdir($dir,0700);$g=$dir.'/graph.json';$s=$dir.'/state.json';
        $json=static fn(array $p)=>json_encode($p,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        $gp=$json($graph??self::graph());$sp=$rawState??$json(self::state($stateChanges));
        file_put_contents($g,$gp);file_put_contents($s,$sp);
        $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../bin/ek-debug').' condition --graph='.escapeshellarg($g).' --state='.escapeshellarg($s);
        foreach ($args as $a) $cmd.=' '.escapeshellarg($a);
        try {
            $out=[];$rc=0;exec($cmd.' 2>&1',$out,$rc);
            self::assertSame($gp,file_get_contents($g));self::assertSame($sp,file_get_contents($s));
            $output=implode("\n",$out);
            return [$rc,json_decode($output,true),$output];
        } finally {unlink($g);unlink($s);rmdir($dir);}
    }
    public static function badArgs():iterable {
        foreach (['--edge=90.9','--edge=9e1','--edge=99999999999999999999999','--edge=090','--timestamp=bad','--timestamp=1.5','--timestamp=99999999999999999999999','--unknown=x','--edge=0'] as $i=>$arg) {
            yield $arg=>[$i<4?[$arg]:['--edge=90',$arg]];
        }
    }
    #[DataProvider('badArgs')]
    public function testInvalidOptionsRejectBeforeEvaluation(array $args):void {
        [$rc,$d,$out]=self::runDebug($args);
        self::assertSame(1,$rc,$out);
    }
    public function testSeparateConditionAndNavigationAndDefaultClock():void {
        [$rc,$d,$out]=self::runDebug(['--edge=90']);
        self::assertSame(0,$rc,$out);
        self::assertTrue($d['allowed']);
        self::assertSame(0,$d['timestamp']);
        self::assertSame('available',$d['availability']);
        self::assertSame(['visited_node','context_value'],array_column($d['conditions'],'rule'));
        self::assertFalse($d['navigation']['allowed']);
        self::assertSame('cycle',$d['navigation']['blocked']['type']);
        self::assertFalse($d['effects_executed']);
        [$rc,$d,$out]=self::runDebug(['--edge=-5','--timestamp=0']);
        self::assertSame(0,$rc,$out);
        self::assertTrue($d['allowed']);
        self::assertFalse($d['navigation']['allowed']);
        self::assertSame('edge_not_in_node',$d['navigation']['blocked']['reason']);
    }
    public function testRejectMismatchedRevisionAndDuplicateStateFields():void {
        [$rc,$d,$out]=self::runDebug(['--edge=90'],['graph_version'=>'2.0.0']);
        self::assertSame(2,$rc,$out);
        self::assertSame('EK-GRAPH-060',$d['ek_code']);
        $s=json_encode(self::state(),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        [$rc,$d,$out]=self::runDebug(['--edge=90'],rawState:'{"current_node":3,'.substr($s,1));
        self::assertSame(2,$rc,$out);
        self::assertSame('EK-LOADER-004',$d['ek_code']);
    }
    public function testDebugFailureDoesNotExposeContextByDefault():void {
        [$rc,$d,$out]=self::runDebug(['--edge=90'],['context'=>['sensitive'=>'private-actual']]);
        self::assertSame(0,$rc,$out);
        self::assertFalse($d['allowed']);
        self::assertStringNotContainsString('private-actual',$out);
        self::assertStringNotContainsString('synthetic-secret',$out);
        self::assertTrue($d['context_redacted']);
    }
    public static function invalidTime():iterable {
        foreach (['tomorrow','now','2026-02-30T00:00:00Z','99999999999999999999999','',1.5] as $v) yield [$v];
    }
    #[DataProvider('invalidTime')]
    public function testStateExportRejectsNondeterministicOrInvalidTimestamp(mixed $time):void {
        $g=(new ArrayGraphLoader(self::graph()))->load('debug-audit');
        $this->expectException(InvalidArgumentException::class);
        (new StateExporter(timeSnapshot:['timestamp'=>$time]))->export($g,SessionState::fromArray(self::state()),'fr');
    }
    public function testInspectionAndStructuralExportPreserveOrderAndHistory():void {
        $g=(new ArrayGraphLoader(self::graph()))->load('debug-audit');
        $state=SessionState::fromArray(self::state());
        $before=$state->toArray();$projection=GraphInspection::fromGraph($g);
        self::assertSame([-2,0,3],array_column($projection['nodes'],'id'));
        self::assertSame([90,0,-5],array_column($projection['edges'],'id'));
        self::assertSame(['es','en'],array_column($projection['labels'],'lang'));
        self::assertSame(1.0,$projection['labels'][0]['extras']['n']);
        $export=(new StateExporter(timeSnapshot:['timestamp'=>'-1']))->export($g,$state,'fr');
        self::assertSame(-1,$export['time_snapshot']['timestamp']);
        self::assertSame([90,0],$export['current']['available_edges']); // structural, NOT runtime permission
        self::assertSame([-2,0,-2],$export['history']['visited_nodes']);
        self::assertSame([90,0],$export['history']['used_edges']);
        self::assertSame('Inicio',$export['current']['metadata']['title']);
        self::assertSame($before,$state->toArray());
    }

    public function testExplicitContextOptInAndRuntimePreviewParity():void
    {
        $changes=['context'=>['sensitive'=>'private-actual','n'=>1.0]];
        [$rc,$d,$out]=self::runDebug(['--edge=90','--timestamp=0','--include-context'],$changes);
        self::assertSame(0,$rc,$out);
        self::assertFalse($d['context_redacted']);
        self::assertStringContainsString('private-actual',$out);
        self::assertStringContainsString('synthetic-secret',$out);
        $g=(new ArrayGraphLoader(self::graph()))->load('debug-audit');
        $state=SessionState::fromArray(self::state($changes));
        $before=$state->toArray();
        $engine=(new \ExecKernel\Infrastructure\Engine\ExecKernelFactory())->build(
            timeProvider:\ExecKernel\Domain\Engine\FixedTimeProvider::fromTimestamp(0),
            sessionTtlSeconds:86400,
            debugPayloadBuilder:new \ExecKernel\Domain\Engine\DebugPayloadBuilder(includeContext:true));
        $payload=$engine->getPayload($g,$state,'es',true,timestamp:0);
        self::assertSame($payload['debug']['edges'][0],$d['navigation']);
        self::assertSame($before,$state->toArray());
        $normal=$engine->getPayload($g,$state,'es',false,timestamp:0);
        self::assertArrayNotHasKey('debug',$normal);
        self::assertStringNotContainsString('private-actual',json_encode($normal,JSON_THROW_ON_ERROR));
    }

    public function testUnregisteredCustomAndExpiredSessionAreObservationsNotTransitions():void
    {
        $p=self::graph();
        $p['conditions']=[['edge_id'=>90,'rule'=>'custom_rule','params'=>['handler'=>'never_execute']]];
        [$rc,$d,$out]=self::runDebug(['--edge=90','--timestamp=0'],graph:$p);
        self::assertSame(0,$rc,$out);
        self::assertSame('blocked',$d['availability']);
        self::assertSame('condition_evaluation_error',$d['reason']);
        self::assertFalse($d['effects_executed']);
        [$rc,$d,$out]=self::runDebug(['--edge=90','--timestamp=86400']);
        self::assertSame(0,$rc,$out);
        self::assertSame('EK-TIME-002',$d['ek_code']);
        self::assertSame('session',$d['navigation']['blocked']['type']);
        [$rc,$d,$out]=self::runDebug(['--edge=90','--timestamp=-1']);
        self::assertSame(0,$rc,$out);
        self::assertSame('EK-VALIDATION-001',$d['ek_code']);
    }

    public function testStateExportJsonStrictTypesAndTimezoneIndependence():void
    {
        $g=(new ArrayGraphLoader(self::graph()))->load('debug-audit');
        $state=SessionState::fromArray(self::state());
        $exporter=new StateExporter(timeSnapshot:['timestamp'=>'1969-12-31T23:00:01-01:00']);
        $previous=date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Auckland');
            $a=$exporter->exportAsJson($g,$state,'es');
            date_default_timezone_set('America/Los_Angeles');
            $b=$exporter->exportAsJson($g,$state,'es');
            self::assertSame($a,$b);
            $json=json_decode($a,true,512,JSON_THROW_ON_ERROR);
            self::assertSame(1,$json['time_snapshot']['timestamp']);
            self::assertSame(1.0,$json['context']['values']['n']);
        } finally {date_default_timezone_set($previous);}
    }

}
