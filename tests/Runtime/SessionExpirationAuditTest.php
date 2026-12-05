<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\TimeProvider;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Security\TransitionRateLimit;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionExpirationAuditTest extends TestCase
{
    private static function graph(array $conditions=[]): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'expiry-audit','root_node_id'=>0,
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>1,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>0,'to'=>1],['id'=>-1,'from'=>1,'to'=>2],['id'=>2,'from'=>0,'to'=>2]],
            'conditions'=>$conditions,
            'outputs'=>[['node_id'=>2,'type'=>'content','content'=>'Finished']],
        ],allowedCustomHandlers:['check']))->load('expiry-audit');
    }

    private static function runtime(
        SessionExpirationPolicy $policy,
        ?ExpirationAuditSandbox $sandbox=null,
        ?FlowSecurityPolicy $security=null,
        ?TimeProvider $clock=null,
    ): array {
        $dispatcher=new FlowEventsDispatcher();
        $clock??=FixedTimeProvider::fromTimestamp(0);
        $evaluator=new ConditionEvaluator(
            ['check'=>'return true;'],$dispatcher,$clock,new DateTimeEvaluator('Europe/Madrid'),
            sessionExpirationPolicy:$policy,sandboxDriver:$sandbox,
        );
        $navigator=new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher,securityPolicy:$security);
        return [
            new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,debugPayloadBuilder:new DebugPayloadBuilder()),
            $navigator,$evaluator,$dispatcher,
        ];
    }

    private static function reject(Closure $operation,string $code,?string $reason=null): ExecKernelException
    {
        try {
            $operation();
            self::fail('Expected rejection '.$code);
        } catch (ExecKernelException $e) {
            self::assertSame($code,$e->ekCode);
            if ($reason!==null) {
                self::assertSame($reason,$e->context['reason']);
            }
            return $e;
        }
    }

    public static function boundaries(): iterable
    {
        yield 'ttl epoch'=>[['ttl'=>10],0,9,10,'ttl'];
        yield 'idle epoch'=>[['idleTtl'=>10],0,9,10,'idle_timeout'];
        yield 'hard epoch'=>[['hardExpiration'=>0],-10,-1,0,'hard_deadline'];
        yield 'negative hard deadline'=>[['hardExpiration'=>-5],-10,-6,-5,'hard_deadline'];
        yield 'ttl pre-epoch'=>[['ttl'=>10],-5,4,5,'ttl'];
        yield 'idle pre-epoch'=>[['idleTtl'=>10],-5,4,5,'idle_timeout'];
        yield 'hard priority'=>[['ttl'=>10,'idleTtl'=>10,'hardExpiration'=>10],0,9,10,'hard_deadline'];
        yield 'ttl priority'=>[['ttl'=>10,'idleTtl'=>10],0,9,10,'ttl'];
    }

    #[DataProvider('boundaries')]
    public function testExactDeadlineAppliesToPreviewChoiceAndResume(
        array $limits,int $start,int $before,int $deadline,string $reason,
    ): void {
        [$engine,,,$dispatcher]=self::runtime(new SessionExpirationPolicy(...$limits));
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:$start)->state;
        $snapshot=$state->toArray();

        self::assertSame($start,$state->createdAt);
        self::assertSame($snapshot,$engine->resume($g,$state,'es',timestamp:$before)->state->toArray());
        self::assertSame([true,true],array_column($engine->getPayload($g,$state,'es',timestamp:$before)['edges'],'enabled'));

        $dispatcher->startCapture();
        $view=$engine->getPayload($g,$state,'es',true,timestamp:$deadline);
        $events=$dispatcher->stopCapture();
        self::assertSame([false,false],array_column($view['edges'],'enabled'));
        self::assertSame(['session_expired','session_expired'],array_column($view['edges'],'disabled_reason'));
        self::assertSame(['payload.build'],array_column($events,'event'));
        foreach ($view['debug']['edges'] as $entry) {
            self::assertSame('EK-TIME-002',$entry['blocked']['ek_code']);
            self::assertSame($reason,$entry['blocked']['context']['reason']);
            self::assertSame([],$entry['conditions']);
        }
        foreach ([
            fn()=> $engine->choose($g,$state,0,'es',timestamp:$deadline),
            fn()=> $engine->resume($g,$state,'es',timestamp:$deadline),
        ] as $operation) {
            $dispatcher->startCapture();
            self::reject($operation,'EK-TIME-002',$reason);
            $names=array_column($dispatcher->stopCapture(),'event');
            self::assertCount(1,array_filter($names,fn($v)=>$v==='runtime.session_expired'));
            self::assertNotContains('navigation.conditions.start',$names);
            self::assertNotContains('engine.transitioned',$names);
            self::assertNotContains('runtime.session_resumed',$names);
        }
        self::assertSame($snapshot,$state->toArray());
    }

    public static function immediatelyExpired(): iterable
    {
        yield [['ttl'=>0],'ttl'];
        yield [['idleTtl'=>0],'idle_timeout'];
        yield [['hardExpiration'=>0],'hard_deadline'];
        yield [['hardExpiration'=>-1],'hard_deadline'];
    }

    #[DataProvider('immediatelyExpired')]
    public function testStartNeverReturnsAnAlreadyExpiredSession(array $limits,string $reason): void
    {
        [$engine,,,$dispatcher]=self::runtime(new SessionExpirationPolicy(...$limits));
        $dispatcher->startCapture();
        self::reject(fn()=> $engine->start(self::graph(),'es',timestamp:0),'EK-TIME-002',$reason);
        $names=array_column($dispatcher->stopCapture(),'event');
        self::assertContains('runtime.session_expired',$names);
        self::assertNotContains('engine.started',$names);
        self::assertNotContains('runtime.session_started',$names);
        self::assertNotContains('payload.build',$names);
    }

    public function testOnlySuccessfulTransitionRenewsIdleButNeverTotalTtl(): void
    {
        [$engine]=self::runtime(new SessionExpirationPolicy(ttl:15,idleTtl:10));
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:0)->state;
        $view=$engine->getPayload($g,$state,'es',timestamp:8,contextUpdates:new Context(['age'=>20]));
        self::assertTrue($view['edges'][0]['enabled']);
        self::assertSame($state,$engine->resume($g,$state,'es',timestamp:9)->state);
        self::assertSame(0,$state->updatedAt);
        self::reject(fn()=> $engine->choose($g,$state,999,'es',timestamp:9),'EK-SEC-NAV-001');
        self::assertSame(0,$state->updatedAt);
        $next=$engine->choose($g,$state,0,'es',timestamp:9)->state;
        self::assertSame(0,$next->createdAt);
        self::assertSame(9,$next->updatedAt);
        self::assertSame(9,$next->lastTransitionAt);
        self::assertTrue($engine->getPayload($g,$next,'es',timestamp:14)['edges'][0]['enabled']);
        self::reject(fn()=> $engine->choose($g,$next,-1,'es',timestamp:15),'EK-TIME-002','ttl');
        self::assertSame(9,$next->updatedAt);
    }

    public function testIdleUsesUpdatedAtNotTruthyLastTransition(): void
    {
        $policy=new SessionExpirationPolicy(idleTtl:5);
        $state=new SessionState('expiry-audit',0,new Context(),new History([], [0]),0,4,0);
        self::assertFalse($policy->evaluate($state,new DateTimeImmutable('@8'))->expired);
        $result=$policy->evaluate($state,new DateTimeImmutable('@9'));
        self::assertTrue($result->expired);
        self::assertSame('idle_timeout',$result->reason);
        self::assertSame(4,$result->context['last_activity_at']);
        self::assertSame(5,$result->context['idle_age']);
    }

    public function testExpiredStateWinsOverRulesAndEdgePolicyWithoutExecutingSandbox(): void
    {
        $sandbox=new ExpirationAuditSandbox();
        [$engine,$navigator,$evaluator,$dispatcher]=self::runtime(new SessionExpirationPolicy(ttl:5),$sandbox,
            new FlowSecurityPolicy(forbiddenEdges:[0]));
        $g=self::graph([
            ['edge_id'=>0,'rule'=>'custom_rule','params'=>['handler'=>'check']],
            ['edge_id'=>2,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>99]],
        ]);
        $state=$engine->start($g,'es',new Context(['age'=>18]),timestamp:0)->state;
        $before=$state->toArray();
        $view=$engine->getPayload($g,$state,'es',true,timestamp:5);
        self::assertSame(['session_expired','session_expired'],array_column($view['edges'],'disabled_reason'));
        foreach ([
            fn()=> $engine->choose($g,$state,0,'es',timestamp:5),
            fn()=> $navigator->navigate($g,$state,0,timestamp:5),
            fn()=> $evaluator->evaluateEdge($g,$g->edgesById[0],$state,timestamp:5),
            fn()=> $engine->choose($g,$state,2,'es',timestamp:5),
        ] as $operation) {
            self::reject($operation,'EK-TIME-002','ttl');
        }
        self::assertSame(0,$sandbox->calls);
        self::assertSame($before,$state->toArray());
    }

    public function testBackdatedOperationsNeverClampToCreationOrRenewSession(): void
    {
        [$engine,$navigator,$evaluator,$dispatcher]=self::runtime(new SessionExpirationPolicy());
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:10)->state;
        $next=$engine->choose($g,$state,0,'es',timestamp:12)->state;
        foreach ([[$state,9,0],[$next,11,-1]] as [$s,$at,$edge]) {
            $before=$s->toArray();
            $view=$engine->getPayload($g,$s,'es',true,timestamp:$at);
            self::assertFalse($view['edges'][0]['enabled']);
            self::assertSame('EK-VALIDATION-001',$view['debug']['edges'][0]['blocked']['ek_code']);
            foreach ([
                fn()=> $engine->choose($g,$s,$edge,'es',timestamp:$at),
                fn()=> $engine->resume($g,$s,'es',timestamp:$at),
                fn()=> $navigator->navigate($g,$s,$edge,timestamp:$at),
                fn()=> $evaluator->evaluateEdge($g,$g->edgesById[$edge],$s,timestamp:$at),
            ] as $operation) {
                self::reject($operation,'EK-VALIDATION-001');
            }
            self::assertSame($before,$s->toArray());
        }
        self::assertSame(2,$engine->choose($g,$next,-1,'es',timestamp:12)->state->currentNodeId);
    }

    public function testExpiredTerminalCannotResumeOrReturnOutputsThroughEngine(): void
    {
        [$engine,,,$dispatcher]=self::runtime(new SessionExpirationPolicy(ttl:10));
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:0)->state;
        $end=$engine->choose($g,$state,2,'es',timestamp:1);
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame('Finished',$end->payload['outputs'][0]['content']);
        self::assertSame($end->payload,$engine->getPayload($g,$end->state,'es',timestamp:9));
        $dispatcher->startCapture();
        self::reject(fn()=> $engine->getPayload($g,$end->state,'es',timestamp:10),'EK-TIME-002','ttl');
        self::assertSame([],$dispatcher->stopCapture());
        self::reject(fn()=> $engine->resume($g,$end->state,'es',timestamp:10),'EK-TIME-002','ttl');
    }

    public function testAgeRuleIsNotSessionExpiration(): void
    {
        [$engine,,,$dispatcher]=self::runtime(new SessionExpirationPolicy(ttl:100));
        $g=self::graph([['edge_id'=>0,'rule'=>'session_age','params'=>['min'=>10]]]);
        $state=$engine->start($g,'es',timestamp:0)->state;
        $view=$engine->getPayload($g,$state,'es',true,timestamp:9);
        self::assertSame('EK-TIME-001',$view['debug']['edges'][0]['blocked']['ek_code']);
        self::assertSame('session_age_out_of_range',$view['edges'][0]['disabled_reason']);
        $dispatcher->startCapture();
        self::reject(fn()=> $engine->choose($g,$state,0,'es',timestamp:9),'EK-SEC-NAV-002');
        self::assertNotContains('runtime.session_expired',array_column($dispatcher->stopCapture(),'event'));
        self::assertSame(1,$engine->choose($g,$state,0,'es',timestamp:10)->state->currentNodeId);
    }

    public function testDefaultEngineUsesNavigatorClockExactlyOnce(): void
    {
        $clock=new ExpirationAuditClock(1700000000);
        [$engine]=self::runtime(new SessionExpirationPolicy(ttl:10),clock:$clock);
        $g=self::graph();
        $state=$engine->start($g,'es')->state;
        self::assertSame(1700000000,$state->createdAt);
        self::assertSame(1,$clock->reads);
        $engine->getPayload($g,$state,'es');
        self::assertSame(2,$clock->reads);
        $engine->resume($g,$state,'es',timestamp:1700000001);
        self::assertSame(2,$clock->reads);
    }

    public function testRateLimitNoLongerBypassesEpochZero(): void
    {
        $policy=new FlowSecurityPolicy(transitionRateLimit:new TransitionRateLimit(1,10));
        [$engine]=self::runtime(new SessionExpirationPolicy(),security:$policy);
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:0)->state;
        self::assertFalse($engine->getPayload($g,$state,'es',timestamp:9)['edges'][0]['enabled']);
        self::assertTrue($engine->getPayload($g,$state,'es',timestamp:10)['edges'][0]['enabled']);
        self::assertSame(1,$engine->choose($g,$state,0,'es',timestamp:10)->state->currentNodeId);
    }

    public function testExpirationEventUsesRealUtcAndStableReason(): void
    {
        [$engine,,,$dispatcher]=self::runtime(new SessionExpirationPolicy(idleTtl:10));
        $g=self::graph();
        $state=$engine->start($g,'es',timestamp:1746273600)->state;
        $dispatcher->startCapture();
        self::reject(fn()=> $engine->choose($g,$state,0,'es',sessionId:'audit',timestamp:1746273610),'EK-TIME-002','idle_timeout');
        $events=$dispatcher->stopCapture();
        $event=array_values(array_filter($events,fn($e)=>$e['event']==='runtime.session_expired'))[0]['payload'];
        self::assertSame('2025-05-03T12:00:10Z',$event['occurred_at']);
        self::assertSame('idle_timeout',$event['reason']);
    }

    public function testOverflowingElapsedDiagnosticIsStillExpired(): void
    {
        $policy=new SessionExpirationPolicy(ttl:PHP_INT_MAX);
        $state=new SessionState('expiry-audit',0,new Context(),new History([], [0]),PHP_INT_MIN,PHP_INT_MIN,PHP_INT_MIN);
        $result=$policy->evaluate($state,new DateTimeImmutable('@'.PHP_INT_MAX));
        self::assertTrue($result->expired);
        self::assertSame(PHP_INT_MAX,$result->context['session_age']);
    }
}

final class ExpirationAuditSandbox implements SandboxDriverInterface
{
    public int $calls=0;
    public function execute(string $code,array $context): SandboxResult
    {
        ++$this->calls;
        return new SandboxResult(true,null);
    }
}

final class ExpirationAuditClock implements TimeProvider
{
    public int $reads=0;
    public function __construct(private readonly int $timestamp) {}
    public function now(): DateTimeImmutable
    {
        ++$this->reads;
        return new DateTimeImmutable('@'.$this->timestamp);
    }
}
