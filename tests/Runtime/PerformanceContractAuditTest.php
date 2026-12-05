<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\{BudgetDuration,FixedTimeProvider,ExecKernel,MonotonicStopwatch,NullStopwatch,PayloadOutputHookInterface,PerformanceBudget,PluginRegistry,StopwatchInterface,StopwatchRunningInterface};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\{Context,History,HistoryOverflowPolicy,SessionState};
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ArrayAuditLogger;
use ExecKernel\Observability\ArrayExecKernelLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PerformanceContractAuditTest extends TestCase
{
    private static function graph():Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'budget-audit','graph_version'=>'1.0.0','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
        ]))->load('budget-audit');
    }

    private static function runtime(?StopwatchInterface $clock):array
    {
        $registry=new PluginRegistry();
        $registry->addOutputHook(PerformanceAuditHook::class);
        $audit=new ArrayAuditLogger();$log=new ArrayExecKernelLogger();
        $engine=(new ExecKernelFactory())->build(pluginRegistry:$registry,stopwatch:$clock,
            auditLogger:$audit,logger:$log,timeProvider:FixedTimeProvider::fromTimestamp(0));
        return [$engine,$audit,$log];
    }

    protected function tearDown():void
    {
        PerformanceAuditHook::$action=null;
    }

    public static function operations():iterable
    {
        foreach (['start','choose','resume','preview'] as $kind) {
            yield $kind=>[$kind];
        }
    }

    #[DataProvider('operations')]
    public function testWholeOperationBudgetRejectsLatePresentationBeforePublication(string $kind):void
    {
        $clock=new PerformanceAuditClock();
        [$engine,$audit,$log]=self::runtime($clock);$g=self::graph();
        $s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s')->state;
        $before=$s->toArray();
        $events=[];
        foreach (['runtime.session_started','engine.transitioned','terminal.reached','runtime.session_resumed','navigation.session.updated'] as $name) {
            $engine->on($name,function(array $p)use(&$events,$name){$events[]=$name;});
        }
        $auditCount=count($audit->events());
        PerformanceAuditHook::$action=function(array $p)use($clock):array {
            $clock->ms+=PerformanceBudget::NODE_EXECUTION_MAX_MS+0.125;
            return $p;
        };
        $call=match($kind) {
            'start'=>fn()=> $engine->start($g,'es',new Context(['age'=>20]),sessionId:'other',deferEvents:true),
            'choose'=>fn()=> $engine->choose($g,$s,0,'es',sessionId:'s',deferEvents:true),
            'resume'=>fn()=> $engine->resume($g,$s,'es',sessionId:'s',deferEvents:true),
            'preview'=>fn()=> $engine->getPayload($g,$s,'es'),
        };
        try { $call();self::fail('Expected complete operation budget rejection.'); }
        catch (ExecKernelException $e) {
            self::assertSame('EK-PERF-001',$e->ekCode);
            self::assertSame($kind,$e->context['scope']);
            self::assertSame(20.125,$e->context['duration_ms']);
            self::assertSame(20.0,$e->context['max_ms']);
        }
        self::assertSame([],$events);
        self::assertSame($auditCount,count($audit->events()));
        self::assertSame($before,$s->toArray());
        $entry=$log->entries()[array_key_last($log->entries())];
        self::assertSame('EK-PERF-001',$entry['context']['ek_code']);
        self::assertSame('diagnostic',$entry['context']['event_phase']);
        PerformanceAuditHook::$action=null;
        self::assertSame(0,$engine->choose($g,$s,0,'es',sessionId:'s')->state->currentNodeId);
    }

    public function testExactBudgetBoundaryAcceptedAndPayloadDurationIncludesHook():void
    {
        $clock=new PerformanceAuditClock();
        [$engine]=self::runtime($clock);$g=self::graph();
        $durations=[];
        $engine->on('payload.build',function(array $p)use(&$durations){$durations[]=$p['duration_ms'];});
        PerformanceAuditHook::$action=function(array $p)use($clock):array {
            $clock->ms+=PerformanceBudget::NODE_EXECUTION_MAX_MS;return $p;
        };
        $s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s',deferEvents:true);
        self::assertSame([],$durations);
        self::assertTrue($s->eventBatch->publish());
        self::assertSame([20.0],$durations);
        self::assertSame(-7,$s->state->currentNodeId);
    }

    public function testRealDefaultClockDetectsSlowHookAndNullClockRequiresExplicitOptOut():void
    {
        $g=self::graph();
        PerformanceAuditHook::$action=static function(array $p):array {usleep(30_000);return $p;};
        [$engine]=self::runtime(null);
        $seen=0;$engine->on('runtime.session_started',function()use(&$seen){++$seen;});
        try { $engine->start($g,'es');self::fail('Real budget clock did not detect slow hook.'); }
        catch (ExecKernelException $e) {
            self::assertSame('EK-PERF-001',$e->ekCode);
            self::assertGreaterThan(20.0,$e->context['duration_ms']);
        }
        self::assertSame(0,$seen);
        [$explicit]=self::runtime(new NullStopwatch());
        self::assertSame(-7,$explicit->start($g,'es')->state->currentNodeId);
    }

    public function testLogicalHookFailureIsNotReplacedByTotalBudgetExceeded():void
    {
        $clock=new PerformanceAuditClock();[$engine]=self::runtime($clock);
        PerformanceAuditHook::$action=static function(array $p)use($clock):array {
            $clock->ms+=100;throw new RuntimeException('original failure');
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('original failure');
        $engine->start(self::graph(),'es');
    }

    public function testMonotonicRunningTimersAreIndependent():void
    {
        $clock=new MonotonicStopwatch();
        $first=$clock->start();
        usleep(2000);
        $second=$clock->start();
        self::assertGreaterThan(0,$first->elapsedMs());
        self::assertGreaterThan($second->elapsedMs(),$first->elapsedMs());
        self::assertGreaterThanOrEqual(0,$second->elapsedMs());
    }

    public static function invalidElapsed():iterable
    {
        yield [-1.0];yield [INF];yield [NAN];
    }

    #[DataProvider('invalidElapsed')]
    public function testInvalidTimerCannotDisableBudget(float $value):void
    {
        $timer=new class($value) implements StopwatchRunningInterface {
            public function __construct(private float $value) {}
            public function elapsedMs():float {return $this->value;}
        };
        $this->expectException(UnexpectedValueException::class);
        BudgetDuration::elapsed($timer);
    }

    public function testHistoryAppendPreservesAllIdsKeysAndOriginalSnapshots():void
    {
        $ref=0;
        $history=new History([5=>&$ref,'key'=>-7],[0,0,-7]);
        $before=$history->toArray();
        $ref=99;
        $new=$history->withEdge(-1)->withNode(0);
        self::assertSame($before,$history->toArray());
        self::assertSame([0,'key'=>-7,-1],$new->edges());
        self::assertSame([0,0,-7,0],$new->nodes());
        $round=History::fromArray($new->toArray());
        self::assertSame($new->toArray(),$round->toArray());
        $long=new History(range(1,10000),range(0,10000));
        $next=$long->withEdge(-8)->withNode(0);
        self::assertSame(10000,count($long->edges()));
        self::assertSame([...range(1,10000),-8],$next->edges());
        self::assertSame([...range(0,10000),0],$next->nodes());
        self::assertSame(HistoryOverflowPolicy::PRESERVE,$next->overflowPolicy());
    }

    public function testAppendRejectPolicyAndLegacyMarkerStillMatchOldContract():void
    {
        $h=new History(range(1,256),[0],HistoryOverflowPolicy::REJECT);
        try {$h->withEdge(0);self::fail('Reject policy exceeded');}
        catch (ExecKernelException $e) {self::assertSame('EK-PERF-004',$e->ekCode);}
        self::assertCount(256,$h->edges());
        $legacy=History::fromArray(['edges'=>[1],'nodes'=>[0,1],'overflow_policy'=>'truncate']);
        self::assertSame('truncate',$legacy->toArray()['overflow_policy']);
        self::assertSame('preserve',$legacy->withEdge(2)->toArray()['overflow_policy']);
        self::assertSame([1,2],$legacy->withEdge(2)->edges());
    }
}

final class PerformanceAuditClock implements StopwatchInterface
{
    public float $ms=0.0;
    public function start():StopwatchRunningInterface
    {
        return new class($this,$this->ms) implements StopwatchRunningInterface {
            public function __construct(private PerformanceAuditClock $clock,private float $started) {}
            public function elapsedMs():float {return $this->clock->ms-$this->started;}
        };
    }
}
final class PerformanceAuditHook implements PayloadOutputHookInterface
{
    public static ?Closure $action=null;
    public function apply(Graph $graph,SessionState $state,string $lang,array $payload):array
    {
        return self::$action===null?$payload:(self::$action)($payload);
    }
}
