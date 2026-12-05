<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\{ConditionEvaluationResult,ConditionEvaluator,CycleBreaker,DateTimeEvaluator,FlowEventsDispatcher,FixedTimeProvider,Navigator,NullStopwatch,StopwatchInterface,StopwatchRunningInterface,TimeProvider};
use ExecKernel\Domain\Engine\Rules\{RuleInterface,RuleCircuitBreaker,RuleCircuitBreakerConfig};
use ExecKernel\Domain\Graph\{Graph,Node,Edge,Condition};
use ExecKernel\Domain\Session\{ContextValidationPolicy,SessionExpirationPolicy,SessionState};
use ExecKernel\Domain\Security\{FlowSecurityPolicy,SandboxDriverInterface,SandboxResult,TransitionRateLimit};
use ExecKernel\Exception\{ReplayMissingSessionDataException,ReplayNonDeterministicRuleException};
use ExecKernel\Observability\{AuditLoggerInterface,AuditEvent,MetricsAdapterInterface,LoggerAdapterInterface,TraceAdapterInterface,ErrorTelemetryEmitterInterface};
use ExecKernel\Replay\{ReplayEngine,ReplayMode,ReplayRequest,ReplayStep};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplayAuditSinks implements MetricsAdapterInterface, LoggerAdapterInterface, TraceAdapterInterface, ErrorTelemetryEmitterInterface, AuditLoggerInterface
{
    public int $calls=0;
    public function incrementCounter(string $metricName,array $labels=[],int $amount=1):void{++$this->calls;}
    public function observeHistogram(string $metricName,float $value,array $labels=[]):void{++$this->calls;}
    public function setGauge(string $metricName,float $value,array $labels=[]):void{++$this->calls;}
    public function log(AuditEvent|string $event,string $message='',array $context=[]):void{++$this->calls;}
    public function emit(array $data):void{++$this->calls;}
    public function level():string{return 'debug';}
    public function shouldEmit(string $event):bool{return true;}
    public function getCurrentTraceId():?string{return null;}
    public function getCurrentSpanId():?string{return null;}
}

final class ReplayAuditPluginRule implements RuleInterface
{
    public int $calls=0;
    public function getType():string{return 'fixture_stateful';}
    public function evaluate(array $params,Edge $edge,SessionState $state,?DateTimeImmutable $now=null):ConditionEvaluationResult {
        ++$this->calls;
        return $this->calls%2===1?ConditionEvaluationResult::allowed():ConditionEvaluationResult::blocked('fixture_stateful','changed');
    }
}

final class DeterministicReplayAuditTest extends TestCase
{
    private const T=1700000000;
    private function graph(array $rules=[]):Graph{
        return new Graph('reeval-audit',[new Node(-3),new Node(0),new Node(9,true)],-3,0,
            edgesFrom:[-3=>[new Edge(0,-3,0)],0=>[new Edge(-7,0,9)]],
            conditionsByEdge:[-7=>$rules],graphVersion:'1.2.0',dslVersion:'1.0',schemaVersion:'1.0');
    }
    private function runtime(?FlowSecurityPolicy $policy=null,?SessionExpirationPolicy $expiry=null,?DateTimeEvaluator $dates=null,?SandboxDriverInterface $sandbox=null,?RuleCircuitBreaker $circuit=null):array{
        $sink=new ReplayAuditSinks();
        $clock=new class implements TimeProvider{
            public int $calls=0;
            public function now():DateTimeImmutable{++$this->calls;return new DateTimeImmutable('@0');}
        };
        $watch=new class implements StopwatchInterface,StopwatchRunningInterface{
            public int $calls=0;
            public function start():StopwatchRunningInterface{++$this->calls;return $this;}
            public function elapsedMs():float{return 0.0;}
        };
        $d=new FlowEventsDispatcher();$events=new stdClass();$events->calls=0;
        foreach(['navigation.start','engine.transitioned','navigation.end'] as $name)$d->on($name,function()use($events){++$events->calls;});
        $e=new ConditionEvaluator(['fixture'=>'return true;'],$d,$clock,$dates,$watch,
            sessionExpirationPolicy:$expiry,logger:$sink,traceEmitter:$sink,errorTelemetryEmitter:$sink,metricsCollector:$sink,
            ruleCircuitBreaker:$circuit,sandboxDriver:$sandbox);
        $nav=new Navigator($e,new CycleBreaker($d,$sink,$sink),$d,$watch,$sink,$sink,$sink,$sink,$sink,$policy);
        return [new ReplayEngine($nav),$e,$nav,$sink,$clock,$watch,$events];
    }
    private function steps():array{return [
        new ReplayStep(0,-3,0,0,[0],['v'=>1.0],self::T+1,[]),
        new ReplayStep(1,0,9,-7,[-7],[],self::T+2,null)
    ];}
    private function request(Graph $g,?array $steps=null,array $extra=[]):ReplayRequest{
        return new ReplayRequest(...array_replace(['mode'=>ReplayMode::REEVALUATION,'initialNodeId'=>-3,'initialContext'=>['v'=>1],
            'initialTimestamp'=>self::T,'steps'=>$steps??$this->steps(),'graph'=>$g,'graphCode'=>'reeval-audit',
            'flowId'=>0,'engineVersion'=>'1.0.0'],$extra));
    }
    public function testSuccessfulAndBlockedRunsNeverTouchLiveObserversOrStopwatch():void{
        [$engine,$eval,$nav,$sink,$clock,$watch,$events]=$this->runtime();
        $before=[$sink->calls,$watch->calls,$clock->calls,$events->calls,$eval->lastEvaluationTrace()];
        $allowed=$this->request($this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>1.0])]));
        $blocked=$this->request($this->graph([new Condition('context_value',['key'=>'v','operator'=>'==','value'=>2.0])]));
        for($i=0;$i<2;++$i){
            $r=$engine->replay($allowed);self::assertSame(9,$r->finalNodeId);self::assertSame(1.0,$r->finalContext['v']);
            $b=$engine->replay($blocked);self::assertSame(0,$b->finalNodeId);self::assertTrue($b->divergenceReport->hasDivergences());
        }
        self::assertSame($before,[$sink->calls,$watch->calls,$clock->calls,$events->calls,$eval->lastEvaluationTrace()]);
    }
    public static function flags():iterable{yield [true,true];yield [true,false];yield [false,true];}
    #[DataProvider('flags')]
    public function testExplicitLiveEffectsCannotBeRequested(bool $effects,bool $webhooks):void{
        [$engine,,,$sink,,$watch,$events]=$this->runtime();
        try{$engine->replay($this->request($this->graph(),extra:['allowSideEffects'=>$effects,'allowWebhooks'=>$webhooks]));self::fail('Effect request accepted');}
        catch(ReplayMissingSessionDataException $e){self::assertSame('replay_effects_forbidden',$e->context['reason']);}
        self::assertSame(0,$events->calls);self::assertSame(0,$watch->calls);self::assertSame(0,$sink->calls);
    }
    public function testStatefulPluginRejectedBeforeAnyRuntimeExecution():void{
        [$engine,$eval,,$sink,,$watch]=$this->runtime();
        $rule=new ReplayAuditPluginRule();$eval->registerRule($rule);
        $r=$this->request($this->graph([new Condition('fixture_stateful')]));
        for($i=0;$i<2;++$i){
            try{$engine->replay($r);self::fail('Stateful rule invoked');}
            catch(ReplayNonDeterministicRuleException $e){self::assertSame('EK-REPLAY-003',$e->ekCode);}
        }
        self::assertSame(0,$rule->calls);self::assertSame(0,$watch->calls);self::assertSame(0,$sink->calls);
    }
    public function testCustomRuleRejectedWithoutCallingSandboxOrTouchingLiveCircuit():void{
        $sandbox=new class implements SandboxDriverInterface{
            public int $calls=0;
            public function execute(string $code,array $context):SandboxResult{++$this->calls;throw new LogicException('Unexpected sandbox execution');}
        };
        $circuit=new RuleCircuitBreaker(new RuleCircuitBreakerConfig(1,60000));
        [$engine,,,$sink,,$watch]=$this->runtime(sandbox:$sandbox,circuit:$circuit);
        $request=$this->request($this->graph([new Condition('custom_rule',['handler'=>'fixture','args'=>[]])]));
        try{$engine->replay($request);self::fail('Custom rule accepted');}
        catch(ReplayNonDeterministicRuleException $e){self::assertSame('EK-REPLAY-003',$e->ekCode);}
        self::assertSame(0,$sandbox->calls);self::assertNull($circuit->violation('custom_rule:fixture',(self::T+2)*1000));
        self::assertSame(0,$watch->calls);self::assertSame(0,$sink->calls);
    }
    public static function badTimeline():iterable{
        yield 'missing timestamp'=>[[new ReplayStep(0,-3,0,0,[0],[],null),new ReplayStep(1,0,9,-7,[-7],[],self::T+2)]];
        yield 'duplicate ordinal'=>[[new ReplayStep(0,-3,0,0,[0],[],self::T+1),new ReplayStep(0,0,9,-7,[-7],[],self::T+2)]];
        yield 'backwards timestamp'=>[[new ReplayStep(0,-3,0,0,[0],[],self::T+1),new ReplayStep(1,0,9,-7,[-7],[],self::T)]];
        yield 'gap'=>[[new ReplayStep(0,-3,0,0,[0],[],self::T+1),new ReplayStep(2,0,9,-7,[-7],[],self::T+2)]];
    }
    #[DataProvider('badTimeline')]
    public function testInvalidTimelineIsRejectedBeforeExecutingAnyStep(array $steps):void{
        [$engine,,,$sink,,$watch]=$this->runtime();
        try{$engine->replay($this->request($this->graph(),$steps));self::fail('Invalid timeline executed');}
        catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        self::assertSame(0,$watch->calls);self::assertSame(0,$sink->calls);
    }
    public function testDeclaredTargetRevisionCannotBeSilentlyReplaced():void{
        [$engine]=$this->runtime();
        foreach([['graphVersion'=>'1.1.0'],['dslVersion'=>'1.1']] as $extra){
            try{$engine->replay($this->request($this->graph(),extra:$extra));self::fail('Wrong target revision accepted');}
            catch(ReplayMissingSessionDataException $e){self::assertSame('target_revision_mismatch',$e->context['reason']);}
        }
    }
    public function testNonrootWithoutPrefixIsNotOriginalInitialState():void{
        [$engine]=$this->runtime();
        $request=$this->request($this->graph(),[new ReplayStep(0,0,9,-7,[-7],[],self::T+1)],['initialNodeId'=>0]);
        $this->expectException(ReplayMissingSessionDataException::class);$engine->replay($request);
    }
    public function testContextPolicyIsUsedForInitialStateAndDiff():void{
        [$engine]=$this->runtime(new FlowSecurityPolicy(contextPolicy:new ContextValidationPolicy(allowArrays:true)));
        $g=$this->graph([new Condition('context_value',['key'=>'v','operator'=>'contains','value'=>1])]);
        $r=$engine->replay($this->request($g,[
            new ReplayStep(0,-3,0,0,[0],['v'=>[1]],self::T+1),
            new ReplayStep(1,0,9,-7,[-7],[],self::T+2),
        ],['initialContext'=>['v'=>[0]]]));
        self::assertSame(9,$r->finalNodeId);self::assertSame([1],$r->finalContext['v']);
    }

    private function prefix(Graph $graph,int $stepTime=self::T+12,array $extra=[]):ReplayRequest{
        return $this->request($graph,[new ReplayStep(1,0,9,-7,[-7],[], $stepTime)],array_replace([
            'initialNodeId'=>0,'initialContext'=>['v'=>1.0],
            'initialTimestamp'=>self::T+10,'firstStepNumber'=>1,
            'initialHistory'=>['nodes'=>[-3,0],'edges'=>[0]],
            'createdAt'=>self::T,'lastTransitionAt'=>self::T+8,
        ],$extra));
    }

    public function testPrefixKeepsOriginalAgeHistoryAndLastTransitionClock():void{
        [$engine,,,$sink,$clock,$watch]=$this->runtime(new FlowSecurityPolicy(transitionRateLimit:new TransitionRateLimit(1,4)));
        $g=$this->graph([
            new Condition('visited_node',['node_id'=>-3]),
            new Condition('selected_edge',['edge_id'=>0]),
            new Condition('session_age',['min'=>12,'max'=>12]),
        ]);
        $r=$engine->replay($this->prefix($g));
        self::assertSame(9,$r->finalNodeId);
        self::assertSame(['nodes'=>[-3,0,9],'edges'=>[0,-7]],$r->reconstructedHistory);
        self::assertSame(self::T+12,$r->finalTimestamp);
        self::assertSame('counterfactual',$r->evidenceLevel);
        self::assertSame('1.2.0',$r->targetGraphVersion);self::assertSame('1.0',$r->targetDslVersion);
        self::assertSame('1.0.0',$r->targetEngineVersion);self::assertSame('explicit_steps',$r->timeBasis);
        self::assertSame(1,$r->attemptedStepCount);self::assertTrue($r->terminalVerified);
        $blocked=$engine->replay($this->prefix($g,self::T+11));
        self::assertSame(0,$blocked->finalNodeId);
        self::assertSame(self::T+10,$blocked->finalTimestamp);
        self::assertSame(['nodes'=>[-3,0],'edges'=>[0]],$blocked->reconstructedHistory);
        self::assertTrue($blocked->divergenceReport->hasDivergences());
        self::assertSame(0,$sink->calls);self::assertSame(0,$clock->calls);self::assertSame(0,$watch->calls);
    }

    public function testExplicitPrefixRespectsTargetTtlAndIdlePolicy():void{
        $g=$this->graph();
        foreach([new SessionExpirationPolicy(ttl:12),new SessionExpirationPolicy(idleTtl:2),new SessionExpirationPolicy(hardExpiration:self::T+12)] as $policy){
            [$engine,,,$sink]=$this->runtime(expiry:$policy);
            $r=$engine->replay($this->prefix($g));
            self::assertSame(0,$r->finalNodeId);self::assertSame(self::T+10,$r->finalTimestamp);
            self::assertTrue($r->divergenceReport->hasDivergences());self::assertSame(0,$sink->calls);
        }
    }

    public static function badPrefix():iterable{
        yield 'missing creation'=>[['createdAt'=>null]];
        yield 'missing last transition'=>[['lastTransitionAt'=>null]];
        yield 'inverted creation'=>[['createdAt'=>self::T+9]];
        yield 'future transition'=>[['lastTransitionAt'=>self::T+11]];
        yield 'wrong first ordinal'=>[['firstStepNumber'=>0]];
        yield 'wrong prefix topology'=>[['initialHistory'=>['nodes'=>[-3,0],'edges'=>[-7]]]];
        yield 'sparse nodes'=>[['initialHistory'=>['nodes'=>[0=>-3,2=>0],'edges'=>[0]]]];
        yield 'coerced edge ID'=>[['initialHistory'=>['nodes'=>[-3,0],'edges'=>['0']]]];
    }
    #[DataProvider('badPrefix')]
    public function testMalformedPrefixRejected(array $extra):void{
        [$engine]=$this->runtime();
        $this->expectException(ReplayMissingSessionDataException::class);
        $engine->replay($this->prefix($this->graph(),extra:$extra));
    }

    public function testTimezoneIsTargetConfigurationNotProcessWallTime():void{
        // 1700000002 = 22:13:22 UTC = 23:13:22 Europe/Madrid.
        $g=$this->graph([new Condition('time_range',['start_time'=>'23:00','end_time'=>'23:59'])]);
        [$madrid]=$this->runtime(dates:new DateTimeEvaluator('Europe/Madrid'));
        [$utc]=$this->runtime(dates:new DateTimeEvaluator('UTC'));
        $m=$madrid->replay($this->request($g));$u=$utc->replay($this->request($g));
        self::assertSame(9,$m->finalNodeId);self::assertSame(0,$u->finalNodeId);
        self::assertSame(self::T+2,$m->finalTimestamp);
        self::assertSame('explicit_steps',$m->timeBasis);
    }

    public function testFixedScenarioIsExplicitAndNeverHistoricalTimestampFallback():void{
        [$engine]=$this->runtime();
        $g=$this->graph();
        $steps=[new ReplayStep(0,-3,0,0,[0],[],null),new ReplayStep(1,0,9,-7,[-7],[],null)];
        $r=$engine->replay($this->request($g,$steps,['fixedEvaluationTimestamp'=>self::T+3]));
        self::assertSame(9,$r->finalNodeId);self::assertSame(self::T+3,$r->finalTimestamp);
        self::assertSame('fixed_scenario',$r->timeBasis);self::assertSame('counterfactual',$r->evidenceLevel);
        foreach([self::T-1,self::T+1] as $time){
            try{$engine->replay($this->request($g,$this->steps(),['fixedEvaluationTimestamp'=>$time]));self::fail('Conflicting fixed clock accepted');}
            catch(ReplayMissingSessionDataException){self::assertTrue(true);}
        }
    }

    public function testFreshRuntimeUsesCurrentExplicitTargetPolicyOnEveryInvocation():void{
        [$engine,,$nav,$sink]=$this->runtime();
        $g=$this->graph();$request=$this->request($g);
        self::assertSame(9,$engine->replay($request)->finalNodeId);
        $nav->setSecurityPolicy(new FlowSecurityPolicy(forbiddenEdges:[-7]));
        $blocked=$engine->replay($request);
        self::assertSame(0,$blocked->finalNodeId);
        self::assertTrue($blocked->divergenceReport->hasDivergences());
        $nav->setSecurityPolicy(FlowSecurityPolicy::open());
        self::assertSame(9,$engine->replay($request)->finalNodeId);
        self::assertSame(0,$sink->calls);
    }

}
