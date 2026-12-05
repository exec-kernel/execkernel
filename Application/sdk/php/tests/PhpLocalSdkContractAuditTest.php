<?php
declare(strict_types=1);

use ExecKernel\Builders\{ContextBuilder,EdgeChoiceBuilder,SessionSnapshotBuilder};
use ExecKernel\Client\{ExecKernelLocalAdapter,ExecKernelLocalClient};
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Serializer\{PayloadHydrator,StateSerializer};
use ExecKernel\SessionStore\{SessionPersistenceResult,SessionStoreInterface};
use ExecKernel\Utils\SdkEventDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpLocalSdkContractAuditTest extends TestCase
{
    private static function wire():array {
        return ['session_id'=>'s1','current_node'=>-2,'context'=>['v'=>1.0,'nested'=>['a'=>[1,false,null]]],
            'history'=>['edges'=>[90,0],'nodes'=>[-2,0,-2],'overflow_policy'=>'preserve'],
            'is_terminal'=>false,'payload'=>['type'=>'node','node_id'=>-2,'title'=>'Inicio',
                'subtitle'=>null,'description'=>null,'extras'=>['n'=>1.0],
                'edges'=>[['id'=>0,'from'=>-2,'to'=>0,'labels'=>[['text'=>'Go','extras'=>['n'=>1.0]]],
                    'availability'=>'pending','enabled'=>true,'disabled_reason'=>null]]]];
    }
    public static function invalidHydration():iterable {
        yield 'decimal id'=>[static function(array &$p):void {$p['current_node']='-2.9';}];
        yield 'bool string'=>[static function(array &$p):void {$p['is_terminal']='false';}];
        yield 'identity conflict'=>[static function(array &$p):void {$p['node_id']=7;}];
        yield 'session conflict'=>[static function(array &$p):void {$p['sessionId']='s2';}];
        yield 'invalid context'=>[static function(array &$p):void {$p['context']='text';}];
        yield 'history decimal'=>[static function(array &$p):void {$p['history']['nodes'][0]=1.1;}];
        yield 'payload id mismatch'=>[static function(array &$p):void {$p['payload']['node_id']=0;}];
        yield 'payload type conflict'=>[static function(array &$p):void {$p['payload']['type']='terminal';}];
        yield 'invalid edge row'=>[static function(array &$p):void {$p['payload']['edges']=['invalid'];}];
        yield 'invalid availability'=>[static function(array &$p):void {$p['payload']['edges'][0]['enabled']=false;}];
        yield 'unknown type'=>[static function(array &$p):void {$p['payload']['type']='unknown';}];
        yield 'empty session'=>[static function(array &$p):void {$p['session_id']=' ';}];
    }
    #[DataProvider('invalidHydration')]
    public function testMalformedStateIsNotCoerced(callable $change):void {
        $p=self::wire();$change($p);
        $this->expectException(ExecKernelException::class);
        (new PayloadHydrator())->hydrateSessionState($p);
    }
    public function testSerializerAndPayloadPreserveTypesAndOrder():void {
        $p=self::wire();$s=(new PayloadHydrator())->hydrateSessionState($p);
        $json=StateSerializer::encode($s);$restored=StateSerializer::decode($json);
        self::assertSame($s->context,$restored->context);
        self::assertSame($s->history,$restored->history);
        self::assertSame(1.0,$restored->context['v']);
        self::assertSame($p['payload']['edges'],$restored->payload->edges);
        self::assertSame($p['payload']['extras'],$restored->payload->extras);
        self::assertNull($restored->payload->subtitle);
        self::assertSame($json,StateSerializer::encode($restored));
    }
    public function testBuildersDoNotRetainReferencesOrLoseFloat():void {
        $v=1.0;$ctx=['v'=>&$v];
        $builder=new ContextBuilder($ctx);
        $choice=new EdgeChoiceBuilder(0,$ctx,'es');
        $snapshot=new SessionSnapshotBuilder('s1',['context'=>$ctx],flowId:0);
        $v=2.0;
        self::assertSame(1.0,json_decode($builder->toJson(),true)['v']);
        self::assertSame(1.0,json_decode($choice->toJson(),true)['context']['v']);
        self::assertSame(1.0,json_decode($snapshot->toJson(),true)['state']['context']['v']);
    }
    public function testDtoDoesNotRetainExternalReferences():void {
        $v=1.0;$s=new SessionStateDTO('s1',0,['v'=>&$v]);
        $v=3.0;
        self::assertSame(1.0,$s->context['v']);
    }
    private static function fixture():array {
        return ['graph_code'=>'local-audit','graph_id'=>0,'root_node_id'=>-2,'default_lang'=>'es','allowed_langs'=>['es','en'],
            'nodes'=>[['id'=>-2],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-2,'to'=>0]],
            'metadata'=>[
                ['node_id'=>-2,'lang'=>'es','title'=>'Inicio'],['node_id'=>-2,'lang'=>'en','title'=>'Start'],
                ['node_id'=>0,'lang'=>'es','title'=>'Fin'],['node_id'=>0,'lang'=>'en','title'=>'End','extras'=>['score'=>1.0]],
            ],
            'outputs'=>[
                ['node_id'=>0,'type'=>'content','lang'=>'es','content'=>'Fin'],
                ['node_id'=>0,'type'=>'content','lang'=>'en','content'=>'End'],
            ],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1.0]]]];
    }
    private static function client(SdkAuditStore $store,?SdkEventDispatcher $events=null):ExecKernelLocalClient {
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $loader=new LocalGraphLoader(graphRepository:['local-audit'=>self::fixture()]);
        return new ExecKernelLocalClient(new ExecKernelLocalAdapter($engine,$loader,$store,fn()=>'local-s1'),$events);
    }
    public function testUnconfirmedSaveNeverLooksLikeStartOrNextSuccess():void {
        $store=new SdkAuditStore();$events=new SdkEventDispatcher();$outcomes=0;
        foreach (['session:start','session:node','session:terminal'] as $name) $events->on($name,static function()use(&$outcomes){++$outcomes;});
        $client=self::client($store,$events);$store->confirm=false;
        try {$client->start('local-audit',['v'=>1.0],'en');self::fail('Unconfirmed start returned success');}
        catch(ExecKernelException $e){self::assertSame('EK-SYS-002',$e->code());}
        self::assertSame(0,$outcomes);self::assertNull($store->state);
        $store->confirm=true;$start=$client->start('local-audit',['v'=>1.0],'en');
        $before=$store->state->toArray();$store->confirm=false;
        try {$client->navigate($start,0);self::fail('Unconfirmed next returned success');}
        catch(ExecKernelException $e){self::assertSame('EK-SYS-002',$e->code());}
        self::assertSame($before,$store->state->toArray());self::assertSame(2,$outcomes);
    }
    public function testLocalLifecycleLanguageAndIdempotentDestroy():void {
        $store=new SdkAuditStore();$client=self::client($store);
        $start=$client->start('local-audit',['v'=>1.0],'en');
        self::assertSame('Start',$start->payload->title);
        $next=$client->navigate(StateSerializer::decode(StateSerializer::encode($start)),0);
        self::assertTrue($next->isTerminal);self::assertSame(0,$next->nodeId);
        self::assertSame('End',$next->payload->outputs[0]['content']);
        self::assertSame('End',$next->payload->title);
        self::assertSame(['score'=>1.0],$next->payload->extras);
        self::assertSame([0],$next->history['edges']);self::assertSame(1.0,$next->context['v']);
        self::assertSame('terminal',$client->status('local-s1')->nodeStatus);
        self::assertSame(0,$client->resume('local-s1','en')->nodeId);
        self::assertSame([-2,0],array_column($client->inspect('local-audit')->nodes,'id'));
        self::assertTrue($client->destroy('local-s1'));
        self::assertTrue($client->destroy('local-s1'));
    }
    public function testObserverFailureCannotRewriteConfirmedOutcome():void {
        $store=new SdkAuditStore();$events=new SdkEventDispatcher();$called=0;
        $events->on('session:start',static function(){throw new RuntimeException('listener failed');});
        $events->on('session:start',static function()use(&$called){++$called;});
        $state=self::client($store,$events)->start('local-audit',['v'=>1.0],'en');
        self::assertSame(-2,$state->nodeId);self::assertSame(-2,$store->state->currentNodeId);
        self::assertSame(1,$called);
    }

    public function testSnapshotRejectionsAreTypedAndDoNotInvokeObjects():void {
        foreach (['{"session_id":"s","node_id":0,"node_id":1}', '{"session_id":"s","node_id":0,"context":', '{"session_id":"s","node_id":0,"context":{"v":1e400}}'] as $json) {
            try {StateSerializer::decode($json);self::fail('Malformed snapshot accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        }
        $recursive=[];$recursive['self']=&$recursive;
        $called=false;
        $obj=new class($called) implements JsonSerializable {
            public function __construct(private bool &$called){}
            public function jsonSerialize():mixed{$this->called=true;return [];}
        };
        foreach ([$recursive,['object'=>$obj],[0=>'not a context map']] as $invalid) {
            try {new SessionStateDTO('s',0,$invalid);self::fail('Nondeclarative context accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        }
        self::assertFalse($called);
        try {SessionSnapshotBuilder::fromArray(['sessionId'=>'a','session_id'=>'b']);self::fail('Conflicting snapshot aliases accepted');}
        catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
    }

    public function testCollisionAndLostAcknowledgementAreNotReportedAsSuccess():void {
        $store=new SdkAuditStore();$client=self::client($store);
        $state=$client->start('local-audit',['v'=>1.0],'en');
        $before=$store->state->toArray();
        try {$client->start('local-audit',['v'=>1]);self::fail('Reused ID overwritten');}
        catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        self::assertSame($before,$store->state->toArray());
        $store->throwAfterWrite=true;
        try {$client->navigate($state,0);self::fail('Uncertain write returned success');}
        catch(ExecKernelException $e){self::assertSame('EK-SYS-002',$e->code());}
        self::assertSame(0,$store->state->currentNodeId); // commit may have happened
        self::assertSame([0],$store->state->history->edges());
        self::assertSame(2,$store->saveCalls); // no retry
        $store->throwDelete=true;
        try {$client->destroy('local-s1');self::fail('Unconfirmed delete returned success');}
        catch(ExecKernelException $e){self::assertSame('EK-SYS-002',$e->code());}
    }

    public function testInspectionStatusAndResponseIdentityAreStrict():void {
        $h=new PayloadHydrator();
        foreach ([
            static fn()=>$h->hydrateInspection(['nodes'=>'bad','edges'=>[],'labels'=>[]]),
            static fn()=>$h->hydrateStatus(['currentNode'=>'1.9']),
            static fn()=>$h->hydrateStatus(['currentNode'=>0,'current_node'=>1]),
        ] as $call) {
            try {$call();self::fail('Invalid projection accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        }
        $adapter=new class implements \ExecKernel\Client\Contracts\LocalEngineInterface {
            public function start(string $flowId,array $context=[],?string $lang=null):array{return ['session_id'=>'wrong','node_id'=>0];}
            public function next(array $state,int $edgeId,array $context=[]):array{return $this->start('x');}
            public function restore(string $sessionId,?string $lang=null):array{return $this->start('x');}
            public function destroy(string $sessionId):array{return ['deleted'=>'true'];}
            public function inspect(string $flowId):array{return ['nodes'=>[],'edges'=>[],'labels'=>[]];}
            public function status(string $sessionId):array{return ['current_node'=>0];}
        };
        $client=new ExecKernelLocalClient($adapter);
        foreach ([static fn()=>$client->resume('s'),static fn()=>$client->navigate(new SessionStateDTO('s',0),0)] as $call) {
            try {$call();self::fail('Wrong session response accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-SESSION-002',$e->code());}
        }
        self::assertFalse($client->destroy('s'));
    }

}
final class SdkAuditStore implements SessionStoreInterface
{
    public ?SessionState $state=null;
    public bool $confirm=true;
    public bool $throwAfterWrite=false;
    public bool $throwDelete=false;
    public int $saveCalls=0;
    public function save(string $sessionId,SessionState $state):SessionPersistenceResult {
        ++$this->saveCalls;
        if(!$this->confirm)return SessionPersistenceResult::stateless($state);
        $this->state=$state;
        if($this->throwAfterWrite) throw new RuntimeException('lost acknowledgement');
        return SessionPersistenceResult::persisted($state);
    }
    public function load(string $sessionId):?SessionState{return $this->state;}
    public function delete(string $sessionId):void{if($this->throwDelete)throw new RuntimeException("delete failed");$this->state=null;}
}
