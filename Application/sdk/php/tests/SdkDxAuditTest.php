<?php
declare(strict_types=1);

use ExecKernel\Builders\{ContextBuilder,EdgeChoiceBuilder,SessionSnapshotBuilder};
use ExecKernel\Exceptions\ExecKernelException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SdkDxAuditTest extends TestCase
{
    private function rejects(callable $fn,string $field):void{
        try{$fn();self::fail('Invalid builder input accepted: '.$field);}
        catch(ExecKernelException $e){
            self::assertSame('EK-SESSION-002',$e->code());
            self::assertTrue($e->isCode('EK-SESSION'));
            self::assertSame($field,$e->context()['field']);
        }
    }
    public static function badContext():iterable{
        yield 'associative value'=>[['v'=>['x'=>1]]];
        yield 'sparse value'=>[['v'=>[2=>1]]];
        yield 'nested list'=>[['v'=>[[1]]]];
        yield 'nonfinite'=>[['v'=>INF]];
        yield 'invalid utf8'=>[['v'=>"\xff"]];
        yield 'nonstring key'=>[[0=>1]];
    }
    #[DataProvider('badContext')]
    public function testBuilderRejectsNonFlatWireValuesWithTypedError(array $values):void{
        $this->rejects(fn()=>new ContextBuilder($values),'context');
    }
    public function testMissingChoiceEdgeIsTyped():void{
        $this->rejects(fn()=>(new EdgeChoiceBuilder())->toArray(),'edge_id');
    }
    public function testExplicitInvalidLanguageIsNotSilentlyOmitted():void{
        foreach(['',"\xff","es\n"] as $lang)$this->rejects(fn()=>new EdgeChoiceBuilder(0,[],$lang),'lang');
    }
    public function testBuilderCopiesPreserveTypedFlatListsAndOriginals():void{
        $x=1.0;$a=ContextBuilder::from(['v'=>[&$x,false,null,'0']]);
        $b=$a->with('v2',-1)->remove('v')->merge(['v3'=>true]);$x=5;
        self::assertSame(['v'=>[1.0,false,null,'0']],$a->toArray());
        self::assertSame(['v2'=>-1,'v3'=>true],$b->toArray());
        $choice=(new EdgeChoiceBuilder())->withEdgeId(-7)->withContext($a)->withLang('es');
        self::assertSame(['edge_id'=>-7,'context'=>['v'=>[1.0,false,null,'0']],'lang'=>'es'],json_decode($choice->toJson(),true,512,JSON_THROW_ON_ERROR));
    }
    private function state():array{
        return ['session_id'=>'s','graph_code'=>'dx-fixture','flow_id'=>0,'graph_version'=>'1.2.0','dsl_version'=>'1.0',
            'current_node'=>-3,'is_terminal'=>false,'context'=>['nested'=>['float'=>1.0]],
            'history'=>['nodes'=>[-3],'edges'=>[]],'created_at'=>0,'updated_at'=>2,'last_transition_at'=>1];
    }
    private function payload():array{return ['type'=>'node','node_id'=>-3,'edges'=>[['id'=>0,'enabled'=>true,'availability'=>'available']]];}
    public function testSnapshotRetainsExactStatePayloadAndAliases():void{
        $state=$this->state();$p=$this->payload();
        $b=SessionSnapshotBuilder::fromArray(['session_id'=>'s','sessionId'=>'s','flow_id'=>0,'state'=>$state,'payload'=>$p,'lang'=>'es','correlation_id'=>'corr-1']);
        self::assertSame(['sessionId'=>'s','state'=>$state,'payload'=>$p,'flowId'=>0,'lang'=>'es','correlationId'=>'corr-1'],json_decode($b->toJson(),true,512,JSON_THROW_ON_ERROR));
        self::assertSame($state,$b->withLang('en')->toArray()['state']);self::assertSame('es',$b->toArray()['lang']);
    }
    public function testSnapshotRejectsMismatchedIdentityAndMalformedState():void{
        $s=$this->state();$p=$this->payload();
        $this->rejects(fn()=>new SessionSnapshotBuilder('other',$s,$p),'session_id');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',$s,array_replace($p,['node_id'=>2])),'payload.identity');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',$s,['type'=>'terminal','node_id'=>-3,'outputs'=>[]]),'payload.identity');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',array_replace($s,['graph_version'=>123]),$p),'graph_version');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',array_replace($s,['history'=>['edges'=>['0']]]),$p),'history');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',array_replace($s,['updated_at'=>-1]),$p),'state.timestamps');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',array_replace($s,['nodeId'=>9]),$p),'current_node');
    }
    public function testSnapshotBuilderChecksCorrelationAndUtf8AtConstruction():void{
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',correlationId:"corr\nbad"),'correlation_id');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',lang:"\xff"),'lang');
        $this->rejects(fn()=>new SessionSnapshotBuilder("bad\0id"),'session_id');
    }

    public function testSnapshotRejectsListEnvelopesWithoutInventingRequiredFields():void{
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',[1,2]),'state');
        $this->rejects(fn()=>new SessionSnapshotBuilder('s',['context'=>['x'=>1.0],0=>'bad']),'state');
        self::assertSame(['sessionId'=>'s','state'=>[]],(new SessionSnapshotBuilder('s',[]))->toArray());
        self::assertSame(['context'=>['x'=>1.0]],(new SessionSnapshotBuilder(state:['context'=>['x'=>1.0]]))->toArray()['state']);
    }

}
