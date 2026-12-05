<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Observability\TraceLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TraceIsolationAuditTest extends TestCase
{
    public static function faults(): iterable
    {
        foreach (['shouldEmit','level','getCurrentTraceId','getCurrentSpanId','emit'] as $method) {
            foreach (['factory','direct'] as $construction) {
                yield $method.' '.$construction => [$method,$construction];
            }
        }
    }

    #[DataProvider('faults')]
    public function testOptionalTraceFailureNeverChangesOperationOrOriginalError(string $method,string $construction): void
    {
        $clock=FixedTimeProvider::fromTimestamp(0);
        $trace=new TraceAuditFaultAdapter($method);
        $graph=(new ArrayGraphLoader([
            'graph_code'=>'trace-isolation','root_node_id'=>0,
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-2,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>0,'to'=>-2]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
            'outputs'=>[['node_id'=>-2,'type'=>'content','content'=>'Fin']],
        ]))->load('trace-isolation');
        if ($construction==='factory') {
            $engine=(new ExecKernelFactory())->build(timeProvider:$clock,traceEmitter:$trace);
        } else {
            $dispatcher=new FlowEventsDispatcher();
            $evaluator=new ConditionEvaluator([],$dispatcher,$clock,traceEmitter:$trace);
            $navigator=new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher,traceEmitter:$trace);
            $engine=new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,traceEmitter:$trace,timeProvider:$clock);
        }
        $received=[];
        $engine->on('runtime.session_started',function(array $p)use(&$received){$received[]='start';});
        $engine->on('engine.transitioned',function(array $p)use(&$received){$received[]='choose';});
        $start=$engine->start($graph,'es',new Context(['age'=>20]),sessionId:'audit',deferEvents:true);
        self::assertSame(0,$start->state->createdAt);
        self::assertSame([],$received);
        self::assertTrue($start->eventBatch->publish());
        self::assertSame(['start'],$received);
        $before=$start->state->toArray();
        foreach ([999,0] as $edgeId) {
            try {
                $engine->choose($graph,$start->state,$edgeId,'es',new Context(['age'=>16]),sessionId:'audit',timestamp:1);
                self::fail('Expected navigation failure.');
            } catch (ExecKernelException $failure) {
                self::assertSame($edgeId===999?'EK-SEC-NAV-001':'EK-SEC-NAV-002',$failure->ekCode);
            }
        }
        self::assertSame($before,$start->state->toArray());
        self::assertSame(['start'],$received);
        $end=$engine->choose($graph,$start->state,0,'es',sessionId:'audit',timestamp:1);
        self::assertSame(-2,$end->state->currentNodeId);
        self::assertSame('Fin',$end->payload['outputs'][0]['content']);
        self::assertSame(['start','choose'],$received);
        self::assertSame($before,$start->state->toArray());
        self::assertGreaterThan(0,$trace->faults);
    }

    public static function identityFaults(): iterable
    {
        yield ['getCurrentTraceId'];
        yield ['getCurrentSpanId'];
    }

    #[DataProvider('identityFaults')]
    public function testStandaloneErrorBuilderPreservesErrorCodeWhenTraceLookupFails(string $method): void
    {
        $trace=new TraceAuditFaultAdapter($method);
        $event=ErrorTelemetryEventBuilder::build('EK-RULE-002','test',sessionId:'session',timestamp:0,traceAdapter:$trace);
        self::assertSame('EK-RULE-002',$event['error_code']);
        self::assertSame(0,$event['timestamp']);
        self::assertSame('session',$event['session_id']);
        self::assertGreaterThan(0,$trace->faults);
    }
}

final class TraceAuditFaultAdapter implements TraceAdapterInterface
{
    public int $faults=0;
    public function __construct(private readonly string $method){}
    private function fail(string $method):void
    {
        if ($method===$this->method) {
            ++$this->faults;
            throw new RuntimeException('optional trace adapter unavailable');
        }
    }
    public function emit(array $trace):void { $this->fail('emit'); }
    public function level():string { $this->fail('level');return TraceLevel::DEBUG; }
    public function shouldEmit(string $event):bool { $this->fail('shouldEmit');return true; }
    public function getCurrentTraceId():?string { $this->fail('getCurrentTraceId');return null; }
    public function getCurrentSpanId():?string { $this->fail('getCurrentSpanId');return null; }
}
