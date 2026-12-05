<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{FixedTimeProvider,NullStopwatch};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,SessionState,SessionLockInterface,StateVersioningInterface};
use ExecKernel\Domain\Versioning\{SessionVersionMismatch,SessionVersionUpgradeDecision,SessionVersionUpgradePolicyInterface};
use ExecKernel\Exception\{ExecKernelException,VersionCompatibilityException,SessionPersistenceConflictException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\SessionStore\{SignedSessionStore,InMemorySessionSignatureStore,HmacSessionIntegritySigner,LockingSessionStore,HashStateVersioning};
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Application\Api\Middleware\{ExecKernelHttpMiddleware,HttpRequest};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionRevisionAuditTest extends TestCase
{
    private const T=1700000000;
    private function graph(?string $revision='1.0.0',?string $dsl='1.0',string $title='old',bool $removeHistory=false):Graph{
        return (new ArrayGraphLoader([
            'graph_code'=>'revision-audit','graph_id'=>0,'root_node_id'=>-3,'default_lang'=>'es',
            'graph_version'=>$revision,'dsl_version'=>$dsl,
            'nodes'=>[['id'=>-3],['id'=>0],['id'=>9,'is_terminal'=>true]],
            'edges'=>$removeHistory?[['id'=>-5,'from'=>-3,'to'=>0],['id'=>8,'from'=>0,'to'=>9]]:
                [['id'=>0,'from'=>-3,'to'=>0],['id'=>8,'from'=>0,'to'=>9]],
            'metadata'=>[['node_id'=>-3,'lang'=>'es','title'=>$title]],
        ]))->load('revision-audit');
    }
    private function engine(?SessionVersionUpgradePolicyInterface $policy=null,?StateVersioningInterface $versioning=null):\ExecKernel\Domain\Engine\ExecKernel{
        $factory=new ExecKernelFactory();
        $args=['timeProvider'=>FixedTimeProvider::fromTimestamp(self::T),'stopwatch'=>new NullStopwatch(),'stateVersioning'=>$versioning];
        if($policy!==null)$args['versionUpgradePolicy']=$policy;
        return $factory->build(...$args);
    }
    private function changed(SessionState $s, array $fields):SessionState {
        return SessionState::fromArray(array_replace($s->toArray(),$fields));
    }
    private function rejects(callable $call,string $code='EK-GRAPH-060'):void{
        try{$call();self::fail('Expected '.$code);}
        catch(ExecKernelException $e){self::assertSame($code,$e->ekCode);}
    }
    public static function missingVersions():iterable{
        yield 'graph missing from state'=>[['graph_version'=>null], '1.0.0','1.0'];
        yield 'dsl missing from state'=>[['dsl_version'=>null], '1.0.0','1.0'];
        yield 'graph missing from graph'=>[[],null,'1.0'];
        yield 'dsl missing from graph'=>[[],'1.0.0',null];
    }
    #[DataProvider('missingVersions')]
    public function testOneSidedAbsenceRejectsAtEveryOperation(array $fields,?string $graphVersion,?string $dsl):void{
        $e=$this->engine();$s=$this->changed($e->start($this->graph(),'es')->state,$fields);
        $g=$this->graph($graphVersion,$dsl);$before=$s->toArray();
        foreach([fn()=> $e->getPayload($g,$s,'es'),fn()=> $e->resume($g,$s,'es'),fn()=> $e->choose($g,$s,0,'es')] as $call)$this->rejects($call);
        self::assertSame($before,$s->toArray());
    }
    public function testBothLegacyAbsentRemainReadableWithoutInventingVersion():void{
        $g=$this->graph(null,null);$e=$this->engine();$s=$e->start($g,'es')->state;
        self::assertNull($s->graphVersion);self::assertNull($s->dslVersion);
        self::assertSame($s->toArray(),$e->resume($g,$s,'es')->state->toArray());
        self::assertNull($e->choose($g,$s,0,'es')->state->graphVersion);
    }
    public function testMismatchObjectReportsAbsenceAsMismatch():void{
        $g=$this->graph();$s=$this->changed($this->engine()->start($g,'es')->state,['graph_version'=>null,'dsl_version'=>null]);
        $m=new SessionVersionMismatch($g,$s,$g->graphVersion,$s->graphVersion,$g->dslVersion,$s->dslVersion);
        self::assertTrue($m->hasGraphMismatch());self::assertTrue($m->hasDslMismatch());
    }
    private function policy(callable $callback):SessionVersionUpgradePolicyInterface{
        return new class($callback) implements SessionVersionUpgradePolicyInterface{
            public function __construct(private $callback){}
            public function resolve(SessionVersionMismatch $mismatch):SessionVersionUpgradeDecision{return ($this->callback)($mismatch);}
        };
    }
    public function testResolverCanPinOldGraphAndReportsActualRevisionInEvents():void{
        $old=$this->graph('1.0.0','1.0','old');
        $new=$this->graph('1.1.0','1.0','new');
        $s=$this->engine()->start($old,'es')->state;
        $e=$this->engine($this->policy(fn()=>SessionVersionUpgradeDecision::allow($old)));
        self::assertSame('old',$e->getPayload($new,$s,'es')['title']);
        $resume=$e->resume($new,$s,'es',deferEvents:true);
        self::assertSame($s->toArray(),$resume->state->toArray());
        foreach($resume->eventBatch->events as $entry)self::assertSame('1.0.0',$entry['payload']['graph_version']);
        $next=$e->choose($new,$s,0,'es',deferEvents:true);
        self::assertSame('1.0.0',$next->state->graphVersion);
        foreach($next->eventBatch->events as $entry)self::assertSame('1.0.0',$entry['payload']['graph_version']);
    }
    public function testAllowedDecisionMustActuallyResolveBothVersions():void{
        $g=$this->graph('1.1.0','1.1');$s=$this->engine()->start($this->graph(),'es')->state;
        foreach([$this->policy(fn()=>SessionVersionUpgradeDecision::allow()),
            $this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0'])))] as $policy){
            $e=$this->engine($policy);$this->rejects(fn()=> $e->choose($g,$s,0,'es'));
        }
    }
    public function testReadOperationsNeverClaimAnUncommittedRevisionChange():void{
        $g=$this->graph('1.1.0','1.1');$s=$this->engine()->start($this->graph(),'es')->state;
        $p=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0','dsl_version'=>'1.1'])));
        $e=$this->engine($p);
        $this->rejects(fn()=> $e->getPayload($g,$s,'es'));
        $this->rejects(fn()=> $e->resume($g,$s,'es'));
        self::assertSame('1.1.0',$e->choose($g,$s,0,'es')->state->graphVersion);
        self::assertSame('1.0.0',$s->graphVersion);
    }
    public static function stateMutation():iterable{
        yield 'clock'=>[['created_at'=>self::T-1]];
        yield 'context'=>[['context'=>['different'=>1]]];
        yield 'correlation'=>[['flow_id'=>99]];
        yield 'history'=>[['history'=>['nodes'=>[-3,-3],'edges'=>[]]]];
        yield 'node'=>[['current_node'=>0]];
    }
    #[DataProvider('stateMutation')]
    public function testResolverCannotRewriteUnrelatedStateFields(array $changes):void{
        $g=$this->graph('1.1.0','1.1');$s=$this->engine()->start($this->graph(),'es')->state;
        $p=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,$changes+['graph_version'=>'1.1.0','dsl_version'=>'1.1'])));
        $e=$this->engine($p);
        $this->rejects(fn()=> $e->choose($g,$s,0,'es'));
    }
    public function testRevisionChangeRejectsHistoryMissingFromTarget():void{
        $old=$this->graph();$s=$this->engine()->choose($old,$this->engine()->start($old,'es')->state,0,'es')->state;
        $new=$this->graph('1.1.0','1.0','new',true);
        $p=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0'])));
        $this->rejects(fn()=> $this->engine($p)->choose($new,$s,8,'es'));
    }
    public function testOriginalStateTokenCheckedBeforeCallingResolver():void{
        $g=$this->graph('1.1.0','1.0');$s=$this->engine()->start($this->graph(),'es')->state;
        $store=new InMemorySessionStore();$store->save('s',$s);
        $versioning=new HashStateVersioning($store);
        $calls=0;$p=$this->policy(function($m)use(&$calls){
            ++$calls;return SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0']));
        });
        $e=$this->engine($p,$versioning);
        $this->rejects(fn()=> $e->choose($g,$s,0,'es',sessionId:'s',expectedStateHash:'stale'),'EK-STATE-007');
        self::assertSame(0,$calls);
        $r=$e->choose($g,$s,0,'es',sessionId:'s',expectedStateHash:$versioning->hash($s),deferEvents:true);
        self::assertSame(1,$calls);self::assertSame('1.1.0',$r->state->graphVersion);
        self::assertSame($s->toArray(),$store->load('s')->toArray());
        $r->eventBatch->discard();
    }
    public function testResolverFailureIsTypedAndDoesNotLeakRawDependencyError():void{
        $g=$this->graph('1.1.0');$s=$this->engine()->start($this->graph(),'es')->state;
        $p=$this->policy(fn()=>throw new RuntimeException('synthetic-dependency-marker'));
        try{$this->engine($p)->resume($g,$s,'es');self::fail('Expected typed error');}
        catch(VersionCompatibilityException $e){self::assertStringNotContainsString('synthetic-dependency-marker',$e->getMessage());}
    }
    public function testLocalStatusDoesNotSilentlyInterpretAnotherRevision():void{
        $old=$this->graph();$new=$this->graph('1.1.0');
        $loader=new class($new) implements \ExecKernel\Domain\Graph\GraphLoaderInterface {
            public function __construct(private Graph $graph){}
            public function load(int|string $graphCode):Graph{return $this->graph;}
        };
        $s=$this->engine()->start($old,'es')->state;
        $store=new InMemorySessionStore();$store->save('s',$s);
        $adapter=new ExecKernelLocalAdapter($this->engine(),$loader,$store);
        try{$adapter->status('s');self::fail('Status ignored pinned version');}
        catch(\ExecKernel\Exceptions\ExecKernelException $e){self::assertSame('EK-GRAPH-060',$e->code());}
        $pinned=new ExecKernelLocalAdapter($this->engine($this->policy(fn()=>SessionVersionUpgradeDecision::allow($old))),$loader,$store);
        self::assertSame(-3,$pinned->status('s')['currentNode']);
    }
    public function testResolverCannotEraseKnownRevision():void{
        $g=$this->graph(null,null);$s=$this->engine()->start($this->graph(),'es')->state;
        $policy=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>null,'dsl_version'=>null])));
        $this->rejects(fn()=> $this->engine($policy)->choose($g,$s,0,'es'));
    }

    public function testDirectConsumersRejectMismatchedRevision():void{
        $g=$this->graph('1.1.0');$s=$this->engine()->start($this->graph(),'es')->state;
        $d=new \ExecKernel\Domain\Engine\FlowEventsDispatcher();
        $e=new \ExecKernel\Domain\Engine\ConditionEvaluator([],$d,FixedTimeProvider::fromTimestamp(self::T));
        $n=new \ExecKernel\Domain\Engine\Navigator($e,new \ExecKernel\Domain\Engine\CycleBreaker($d),$d);
        $b=new \ExecKernel\Domain\Engine\PayloadBuilder();
        foreach([fn()=> $n->previewEdges($g,$s,self::T),fn()=> $n->navigate($g,$s,0,timestamp:self::T),
                 fn()=> $e->evaluateEdge($g,$g->edgesById[0],$s),fn()=> $b->build($g,$s,'es')] as $call)$this->rejects($call);
    }

    public function testSignedAdapterAndMiddlewareCommitRevisionOnlyOnce():void{
        $old=$this->graph();$new=$this->graph('1.1.0','1.1','new');
        $loader=new class($old) implements \ExecKernel\Domain\Graph\GraphLoaderInterface {
            public function __construct(public Graph $graph){}
            public function load(int|string $graphCode):Graph{return $this->graph;}
        };
        $inner=new InMemorySessionStore();
        $sigs=new InMemorySessionSignatureStore();
        $signed=new SignedSessionStore($inner,$sigs,new HmacSessionIntegritySigner('synthetic-revision-fixture'));
        $lock=new class implements SessionLockInterface{
            private array $held=[];
            public function acquire(string $id):bool{if(isset($this->held[$id]))return false;return $this->held[$id]=true;}
            public function release(string $id):void{unset($this->held[$id]);}
        };
        $store=new LockingSessionStore($signed,$lock);
        $upgrade=false;
        $policy=$this->policy(function($m)use(&$upgrade,$old,$new){
            return $upgrade?SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,[
                'graph_version'=>$new->graphVersion,'dsl_version'=>$new->dslVersion])):SessionVersionUpgradeDecision::allow($old);
        });
        $engine=$this->engine($policy);
        $adapter=new ExecKernelLocalAdapter($engine,$loader,$store,fn()=> 's');
        $events=[];$engine->on('engine.transitioned',static function($payload)use(&$events){$events[]=$payload;});
        $seed=$adapter->start('revision-audit',['v'=>1.0],'es');
        $first=$adapter->next($seed,0);
        $before=$store->load('s');$hash=$store->getStateHash($before);$seal=$sigs->loadSignature('s');
        self::assertSame([0],$before->history->edges());
        $loader->graph=$new;
        self::assertSame('1.0.0',$adapter->restore('s','es')['graph_version']);
        self::assertSame($seal,$sigs->loadSignature('s'));
        $upgrade=true;
        $http=new ExecKernelHttpMiddleware($engine,$loader,$store);
        $r=$http->handle(new HttpRequest('POST','/execkernel/session/resume',['session_id'=>'s','lang'=>'es']));
        self::assertGreaterThanOrEqual(400,$r->getStatus());
        self::assertSame('EK-GRAPH-060',$r->getBody()['error']['ek_code']);
        self::assertSame($before->toArray(),$store->load('s')->toArray());
        self::assertSame($seal,$sigs->loadSignature('s'));
        self::assertCount(1,$events);
        $r=$http->handle(new HttpRequest('POST','/execkernel/session/next',['session_id'=>'s','edge_id'=>8,'timestamp'=>self::T]));
        self::assertSame(200,$r->getStatus());self::assertTrue($r->getBody()['persisted']);
        $end=$store->load('s');
        self::assertSame('1.1.0',$end->graphVersion);
        self::assertSame('1.1',$end->dslVersion);
        self::assertSame([0,8],$end->history->edges());self::assertSame(9,$end->currentNodeId);
        self::assertSame($before->context->all(),$end->context->all());
        self::assertSame($before->createdAt,$end->createdAt);
        self::assertNotSame($seal,$sigs->loadSignature('s'));
        self::assertNotSame($hash,$store->getStateHash($end));
        self::assertCount(2,$events);
        try{$store->saveWithExpectedHash('s',$before,$hash);self::fail('Stale pre-upgrade token accepted');}
        catch(SessionPersistenceConflictException $e){self::assertSame('EK-STATE-007',$e->ekCode);}
        self::assertSame($end->toArray(),$store->load('s')->toArray());
    }

    public function testLegacySignatureAndTokenNeverBecomeImplicitUpgradeAuthorization():void{
        $state=$this->engine()->start($this->graph(),'es',new Context(['v'=>1.0]))->state;
        $key='synthetic-legacy-revision-fixture';
        $normalize=function(mixed $v)use(&$normalize):mixed{
            if(!is_array($v))return $v;
            $v=array_map($normalize,$v);if(!array_is_list($v))ksort($v);return $v;
        };
        $legacy=json_encode($normalize($state->toArray()),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $oldSignature=hash_hmac('sha256',$legacy,$key);
        $oldToken=hash('sha256',$legacy);
        $signer=new HmacSessionIntegritySigner($key);
        self::assertFalse($signer->verify($state,$oldSignature));
        $typedInt=$state->withContext(new Context(['v'=>1]));
        self::assertFalse($signer->verify($typedInt,$oldSignature));
        $inner=new InMemorySessionStore();$inner->save('s',$state);
        $v=new HashStateVersioning($inner);
        self::assertNotSame($oldToken,$v->hash($state));
        self::assertNotSame($v->hash($state),$v->hash($typedInt));
        $this->rejects(fn()=> $v->assertVersion('s',$state,$oldToken),'EK-STATE-007');
    }

    public function testRevisionUpgradeRejectsNonSequentialLegacyHistoryWithoutWarning():void{
        $g=$this->graph('1.1.0');$old=$this->graph();
        $s=$this->changed($this->engine()->start($old,'es')->state,['history'=>['nodes'=>[5=>-3],'edges'=>[]]]);
        $p=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0'])));
        $this->rejects(fn()=> $this->engine($p)->choose($g,$s,0,'es'));
    }

    public function testCurrentStoreTokenDoesNotValidateDifferentInputSnapshot():void{
        $old=$this->graph();$new=$this->graph('1.1.0');
        $s=$this->engine()->start($old,'es',new Context(['v'=>1]))->state;
        $store=new InMemorySessionStore();$store->save('s',$s);
        $versioning=new HashStateVersioning($store);
        $calls=0;
        $p=$this->policy(function($m)use(&$calls){++$calls;return SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0']));});
        $stale=$s->withContext(new Context(['v'=>2]));
        $this->rejects(fn()=> $this->engine($p,$versioning)->choose($new,$stale,0,'es',sessionId:'s',expectedStateHash:$versioning->hash($s)),'EK-STATE-007');
        self::assertSame(0,$calls);
        self::assertSame($s->toArray(),$store->load('s')->toArray());
    }


    public function testRevisionResolverCannotReplaceOriginalContextPolicy():void{
        $old=$this->graph();$new=$this->graph('1.1.0');
        $ctx=new Context(['v'=>1],new \ExecKernel\Domain\Session\ContextValidationPolicy(keyWhitelist:['v']));
        $s=$this->engine()->start($old,'es',$ctx)->state;
        // Same serialized data, but fromArray constructs a new Context policy.
        $p=$this->policy(fn($m)=>SessionVersionUpgradeDecision::allow(state:$this->changed($m->state,['graph_version'=>'1.1.0'])));
        $e=$this->engine($p);
        $this->rejects(fn()=> $e->choose($new,$s,0,'es',new Context(['unexpected'=>1])),'EK-SEC-CTX-001');
        self::assertSame('1.1.0',$e->choose($new,$s,0,'es',new Context(['v'=>2]))->state->graphVersion);
    }

}
