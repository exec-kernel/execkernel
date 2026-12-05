<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{ConditionEvaluator,CycleBreaker,FixedTimeProvider,FlowEventsDispatcher,Navigator,NullStopwatch};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\{FlowSecurityPolicy,TransitionRateLimit};
use ExecKernel\Domain\Session\{Context,ContextValidationPolicy};
use ExecKernel\Exception\{ExecKernelException,InvalidSessionStateException,SessionStateSizeExceededException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecurityPolicyBoundaryAuditTest extends TestCase
{
    private const T=1700000000;

    private function graph():Graph {
        return (new ArrayGraphLoader([
            'graph_code'=>'security-policy-audit','graph_id'=>0,'root_node_id'=>-3,'default_lang'=>'es',
            'allowed_langs'=>['es','en'],
            'nodes'=>[['id'=>-3],['id'=>0],['id'=>5,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-3,'to'=>0],['id'=>-5,'from'=>-3,'to'=>5],['id'=>8,'from'=>0,'to'=>5]],
        ]))->load('security-policy-audit');
    }

    private function engine(?FlowSecurityPolicy $policy=null,?int $ttl=null):\ExecKernel\Domain\Engine\ExecKernel {
        return (new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::T),
            stopwatch:new NullStopwatch(),sessionTtlSeconds:$ttl,securityPolicy:$policy,
        );
    }
    private function rejects(callable $fn,string $code):void {
        try{$fn();self::fail('Expected '.$code);}
        catch(ExecKernelException $e){self::assertSame($code,$e->ekCode);}
    }

    public function testFactoryPolicyAppliesAtAllRuntimeBoundaries():void {
        $g=$this->graph();
        $e=$this->engine(new FlowSecurityPolicy(allowedLangs:['es'],forbiddenEdges:[-5],maxDepth:1,
            transitionRateLimit:new TransitionRateLimit(2,3),contextPolicy:new ContextValidationPolicy(keyWhitelist:['v'])));
        $this->rejects(fn()=> $e->start($g,'en'),'EK-META-003');
        $this->rejects(fn()=> $e->start($g,'es',new Context(['unexpected'=>1])),'EK-SEC-CTX-001');
        $r=$e->start($g,'es',new Context(['v'=>1]),timestamp:self::T);
        $s=$r->state;$before=$s->toArray();
        $view=$e->getPayload($g,$s,'es',timestamp:self::T+2);
        $edges=array_column($view['edges'],null,'id');
        self::assertSame('available',$edges[0]['availability']);
        self::assertSame('blocked',$edges[-5]['availability']);
        $this->rejects(fn()=> $e->choose($g,$s,-5,'es',timestamp:self::T+2),'EK-SEC-POL-001');
        $this->rejects(fn()=> $e->choose($g,$s,0,'es',timestamp:self::T+1),'EK-SEC-POL-003');
        $this->rejects(fn()=> $e->getPayload($g,$s,'en',timestamp:self::T+2),'EK-META-003');
        $this->rejects(fn()=> $e->resume($g,$s,'en',timestamp:self::T+2),'EK-META-003');
        $this->rejects(fn()=> $e->choose($g,$s,0,'en',timestamp:self::T+2),'EK-META-003');
        $this->rejects(fn()=> $e->getPayload($g,$s,'es',timestamp:self::T+2,contextUpdates:new Context(['unexpected'=>1])),'EK-SEC-CTX-001');
        $this->rejects(fn()=> $e->choose($g,$s,0,'es',new Context(['unexpected'=>1]),timestamp:self::T+2),'EK-SEC-CTX-001');
        self::assertSame($before,$s->toArray());
        $next=$e->choose($g,$s,0,'es',timestamp:self::T+2)->state;
        self::assertSame([0],$next->history->edges());
        $this->rejects(fn()=> $e->choose($g,$next,8,'es',timestamp:self::T+4),'EK-SEC-POL-002');
        self::assertSame('blocked',$e->resume($g,$next,'es',timestamp:self::T+4)->payload['edges'][0]['availability']);
    }

    public function testRestoredStateIsRevalidatedAndTtlRemainsAuthoritative():void {
        $g=$this->graph();$s=$this->engine()->start($g,'es',new Context(['other'=>1]),timestamp:self::T)->state;
        $e=$this->engine(new FlowSecurityPolicy(contextPolicy:new ContextValidationPolicy(keyWhitelist:['v'])),5);
        $this->rejects(fn()=> $e->resume($g,$s,'es',timestamp:self::T+1),'EK-SEC-CTX-001');
        $this->rejects(fn()=> $e->getPayload($g,$s,'es',timestamp:self::T+1),'EK-SEC-CTX-001');
        $this->rejects(fn()=> $e->resume($g,$s,'es',timestamp:self::T+5),'EK-TIME-002');
        $this->rejects(fn()=> $e->choose($g,$s,0,'es',timestamp:self::T+5),'EK-TIME-002');
    }

    public function testSecurityPolicyDoesNotRetainCallerReferences():void {
        $edge=-5;$lang='es';
        $p=new FlowSecurityPolicy(allowedLangs:[&$lang],forbiddenEdges:[&$edge]);
        $edge=0;$lang='en';
        self::assertTrue($p->isEdgeForbidden(-5));
        self::assertFalse($p->isEdgeForbidden(0));
        self::assertTrue($p->allowsLang('es'));
        self::assertFalse($p->allowsLang('en'));
    }

    public function testExactTypedStateBudget():void {
        $g=$this->graph();
        $e=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(self::T));
        $s=$e->start($g,'es',new Context(['v'=>1.0]),timestamp:self::T)->state;
        $size=strlen(json_encode($s->toArray(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));
        (new FlowSecurityPolicy(maxSessionStateSize:$size))->assertSessionStateSize($s);
        $this->expectException(SessionStateSizeExceededException::class);
        (new FlowSecurityPolicy(maxSessionStateSize:$size-1))->assertSessionStateSize($s);
    }

    public function testDirectNavigatorPreviewDoesNotAdvertiseOversizedState():void {
        $g=$this->graph();
        $s=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(self::T))->start($g,'es',new Context(['v'=>str_repeat('x',1024)]))->state;
        $d=new FlowEventsDispatcher();
        $n=new Navigator(new ConditionEvaluator([],$d,FixedTimeProvider::fromTimestamp(self::T)),new CycleBreaker($d),$d,
            securityPolicy:new FlowSecurityPolicy(maxSessionStateSize:200));
        foreach($n->previewEdges($g,$s,self::T) as $availability) {
            self::assertSame('blocked',$availability->status);
            self::assertSame('EK-SEC-POL-004',$availability->ekCode);
        }
        $this->rejects(fn()=> $n->navigate($g,$s,0,timestamp:self::T),'EK-SEC-POL-004');
    }

    public static function invalidContextValues():iterable {
        yield 'infinity'=>[INF];yield 'nan'=>[NAN];yield 'invalid utf8'=>["\xff"];
        yield 'nested infinity'=>[['nested'=>INF]];yield 'nested invalid key'=>[["\xff"=>1]];
    }
    #[DataProvider('invalidContextValues')]
    public function testNonJsonContextRejectedBeforeAnyRule(mixed $value):void {
        $this->expectException(InvalidSessionStateException::class);
        new Context(['v'=>$value],new ContextValidationPolicy(allowArrays:true));
    }
    public function testInvalidContextPolicyRegexRejectedAtConfiguration():void {
        $this->expectException(InvalidArgumentException::class);
        new ContextValidationPolicy(keyRegex:'/[');
    }
    public function testNegativeContextDepthRejectedAtConfiguration():void {
        $this->expectException(InvalidArgumentException::class);
        new ContextValidationPolicy(maxDepth:-1);
    }
    public function testRateLimitIntegerBoundaryCannotRoundDown():void {
        $r=new TransitionRateLimit(1,PHP_INT_MAX);
        self::assertTrue($r->isExceeded(0,PHP_INT_MAX-1));
        self::assertFalse($r->isExceeded(0,PHP_INT_MAX));
        self::assertFalse($r->isExceeded(PHP_INT_MIN,PHP_INT_MAX));
        $fraction=new TransitionRateLimit(3,10);
        self::assertTrue($fraction->isExceeded(0,3));
        self::assertFalse($fraction->isExceeded(0,4));
        self::assertTrue($fraction->isExceeded(1,1));
    }

    public function testContextDepthAndReservedKeysRemainExplicit():void {
        $flat=new ContextValidationPolicy(maxDepth:0,allowArrays:true);
        self::assertSame(['v'=>1.0],(new Context(['v'=>1.0],$flat))->all());
        $this->rejects(fn()=>new Context(['v'=>[1]],$flat),'EK-SESSION-002');
        $policy=new ContextValidationPolicy(maxDepth:1,allowArrays:true,keyWhitelist:['v','_integrity']);
        self::assertSame(['v'=>[1.0,1]],(new Context(['v'=>[1.0,1]],$policy))->all());
        $this->rejects(fn()=>new Context(['v'=>[[1]]],$policy),'EK-SESSION-002');
        $this->rejects(fn()=>new Context(['_integrity'=>'synthetic'],$policy),'EK-SEC-CTX-001');
        $this->rejects(fn()=>new Context(["\xff"=>1]),'EK-SEC-CTX-001');
    }

    public function testLocalSdkCannotBypassConfiguredPolicy():void {
        $loader=new class($this->graph()) implements \ExecKernel\Domain\Graph\GraphLoaderInterface {
            public function __construct(private Graph $graph){}
            public function load(int|string $graphCode):Graph{return $this->graph;}
        };
        $store=new \ExecKernel\Infrastructure\SessionStore\InMemorySessionStore();
        $engine=$this->engine(new FlowSecurityPolicy(allowedLangs:['es'],forbiddenEdges:[-5],
            contextPolicy:new ContextValidationPolicy(keyWhitelist:['v'])));
        $seen=0;$engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $adapter=new \ExecKernel\Client\ExecKernelLocalAdapter($engine,$loader,$store,fn()=> 'security-local');
        $s=$adapter->start('security-policy-audit',['v'=>1.0],'es');
        $before=$store->load('security-local')->toArray();
        foreach([[-5,[],'EK-SEC-POL-001'],[0,['forbidden'=>1],'EK-SEC-CTX-001']] as [$edge,$ctx,$code]) {
            try{$adapter->next($s,$edge,$ctx);self::fail('Local SDK bypass');}
            catch(\ExecKernel\Exceptions\ExecKernelException $e){self::assertSame($code,$e->code());}
            self::assertSame($before,$store->load('security-local')->toArray());
        }
        self::assertSame(0,$seen);
        self::assertSame(0,$adapter->next($s,0)['current_node']);
        self::assertSame(1,$seen);
    }

    public function testHistoricalMiddlewareCannotBypassConfiguredPolicy():void {
        $loader=new class($this->graph()) implements \ExecKernel\Domain\Graph\GraphLoaderInterface {
            public function __construct(private Graph $graph){}
            public function load(int|string $graphCode):Graph{return $this->graph;}
        };
        $store=new \ExecKernel\Infrastructure\SessionStore\InMemorySessionStore();
        $engine=$this->engine(new FlowSecurityPolicy(allowedLangs:['es'],forbiddenEdges:[-5],
            contextPolicy:new ContextValidationPolicy(keyWhitelist:['v'])));
        $seen=0;$engine->on('engine.transitioned',static function()use(&$seen){++$seen;});
        $middleware=new \ExecKernel\Application\Api\Middleware\ExecKernelHttpMiddleware($engine,$loader,$store);
        $call=fn(string $action,array $body)=>$middleware->handle(
            new \ExecKernel\Application\Api\Middleware\HttpRequest('POST','/execkernel/session/'.$action,$body));
        $r=$call('start',['flow'=>'security-policy-audit','session_id'=>'security-http','context'=>['v'=>1.0],'timestamp'=>self::T,'lang'=>'es']);
        self::assertSame(200,$r->getStatus());
        $before=$store->load('security-http')->toArray();
        foreach([[-5,[],'EK-SEC-POL-001'],[0,['forbidden'=>1],'EK-SEC-CTX-001']] as [$edge,$ctx,$code]) {
            $r=$call('next',['session_id'=>'security-http','edge_id'=>$edge,'context'=>$ctx,'timestamp'=>self::T]);
            self::assertGreaterThanOrEqual(400,$r->getStatus());
            self::assertSame($code,$r->getBody()['error']['ek_code']);
            self::assertSame($before,$store->load('security-http')->toArray());
        }
        self::assertSame(0,$seen);
        $r=$call('next',['session_id'=>'security-http','edge_id'=>0,'timestamp'=>self::T]);
        self::assertSame(200,$r->getStatus());
        self::assertSame(0,$r->getBody()['state']['current_node']);
        self::assertSame(1,$seen);
    }

}
