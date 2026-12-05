<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\{ConditionEvaluator,CycleBreaker,FixedTimeProvider,ExecKernel,ExecKernelEvent,ExecKernelEventType,FlowEventsDispatcher,InMemoryMonitorTelemetrySink,Navigator,PayloadBuilder,RuntimeMonitorFactory};
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\EventBridge\LogEventBridge;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\{ArrayAuditLogger,ArrayExecKernelLogger,ErrorTelemetryEmitterInterface,HealthCheckInterface,HealthCheckRegistry,HealthReport,MetricsAdapterInterface,RateLimitedErrorTelemetryEmitter,RuntimeMetricNames as M,RuntimeMetricsListener,TraceAdapterInterface,TraceContextProviderInterface,TraceLevel};
use PHPUnit\Framework\TestCase;

final class ObservabilityFinalAuditTest extends TestCase
{
    private static function graph(string $code='final-observability'):Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>$code,'graph_version'=>'1.0.0','graph_id'=>42,'root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[
                ['edge_id'=>0,'rule'=>'session_age','params'=>['min'=>0]],
                ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'secret','operator'=>'==','value'=>'private-operand-marker']],
            ],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'private-output-marker']],
        ]))->load($code);
    }

    private static function runtime():array
    {
        $d=new FlowEventsDispatcher();$clock=FixedTimeProvider::fromTimestamp(0);
        $logger=new ArrayExecKernelLogger();$audit=new ArrayAuditLogger();
        $trace=new FinalObservabilityTrace();$errors=new FinalObservabilityErrors();
        $metrics=new FinalObservabilityMetrics();
        $limiter=new RateLimitedErrorTelemetryEmitter($errors,debug:true);
        $e=new ConditionEvaluator([],$d,$clock,logger:$logger,traceEmitter:$trace,errorTelemetryEmitter:$limiter,metricsCollector:$metrics);
        $nav=new Navigator($e,new CycleBreaker($d,metricsCollector:$metrics),$d,logger:$logger,traceEmitter:$trace,
            errorTelemetryEmitter:$limiter,auditLogger:$audit,metricsCollector:$metrics);
        $engine=new ExecKernel($nav,new PayloadBuilder(),$d,logger:$logger,traceEmitter:$trace,
            errorTelemetryEmitter:$limiter,auditLogger:$audit,metricsCollector:$metrics,timeProvider:$clock);
        $sink=new InMemoryMonitorTelemetrySink();
        (new RuntimeMonitorFactory($d,['monitors'=>[
            'hot_nodes'=>['enabled'=>true],'error_rate'=>['enabled'=>true],
            'RuleBlockAgent'=>['enabled'=>true],'NodeDropAgent'=>['enabled'=>true],
        ]]))->registerMonitors($sink);
        (new RuntimeMetricsListener($metrics))->subscribe($d);
        return [$engine,$d,$logger,$audit,$trace,$errors,$metrics,$sink];
    }

    private static function observations(array $r):array
    {
        return array_merge(array_column($r[2]->entries(),'context'),array_map(fn($e)=>$e->data,$r[3]->events()),
            $r[4]->records,$r[5]->records);
    }

    private static function snapshot(array $r):array
    {
        return [self::observations($r),$r[6]->records,$r[7]->metrics(),$r[7]->events()];
    }

    public function testAllChannelsAgreeAcrossDeferredPublishDiscardRejectionAndResume():void
    {
        $r=self::runtime();[$engine,$d,$log,$audit,$trace,$errors,$metrics,$sink]=$r;
        $g=self::graph();$d->startCapture();
        $s=$engine->start($g,'es',new Context(['secret'=>'private-operand-marker','password'=>'private-password-marker']),
            sessionId:'s',operationId:'start',deferEvents:true);
        self::assertSame([[],[],[],[]],self::snapshot($r));
        $trace->parent='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
        self::assertTrue($s->eventBatch->publish());
        foreach (self::observations($r) as $p) {
            self::assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',$p['trace_id']);
            self::assertSame('start',$p['operation_id']);
        }
        $before=self::snapshot($r);
        $discard=$engine->choose($g,$s->state,0,'es',sessionId:'s',timestamp:12,operationId:'discard',deferEvents:true);
        self::assertTrue($discard->eventBatch->discard());
        self::assertSame($before,self::snapshot($r));
        try {
            $engine->choose($g,$s->state,0,'es',new Context(['secret'=>'private-rejected-marker']),
                sessionId:'s',timestamp:12,operationId:'reject');
            self::fail('Expected rule rejection.');
        } catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-002',$e->ekCode); }
        $reject=array_values(array_filter(self::observations($r),fn($p)=>($p['operation_id']??null)==='reject'));
        self::assertNotEmpty($reject);
        foreach ($reject as $p) {
            self::assertSame('diagnostic',$p['event_phase']);
            self::assertSame('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',$p['trace_id']);
        }
        self::assertSame(0,$metrics->count(M::NAVIGATION_SUCCESS));
        self::assertSame(0,$metrics->count(M::SESSION_COMPLETED));
        self::assertNotEmpty($errors->records);
        self::assertSame(0.5,$sink->metrics()[array_key_last($sink->metrics())]['value']);
        $end=$engine->choose($g,$s->state,0,'es',sessionId:'s',timestamp:12,operationId:'finish',deferEvents:true);
        $before=self::snapshot($r);
        $trace->parent='cccccccccccccccccccccccccccccccc';
        self::assertSame($before,self::snapshot($r));
        self::assertTrue($end->eventBatch->publish());
        self::assertFalse($end->eventBatch->publish());
        self::assertSame(1,$metrics->count(M::SESSION_STARTED));
        self::assertSame(1,$metrics->count(M::NAVIGATION_SUCCESS));
        self::assertSame(1,$metrics->count(M::SESSION_COMPLETED));
        self::assertSame(2,$metrics->count(M::NODE_VISITS));
        self::assertSame([12.0],$metrics->values(M::SESSION_DURATION_SECONDS));
        $engine->resume($g,$end->state,'es',sessionId:'s',timestamp:12,operationId:'resume');
        self::assertSame(2,$metrics->count(M::NODE_VISITS));
        self::assertSame(1,$metrics->count(M::SESSION_COMPLETED));
        $events=array_column($d->stopCapture(),'event');
        self::assertNotContains('runtime.operation.outcome',$events);
        self::assertSame(1,count(array_filter($events,fn($e)=>$e==='terminal.reached')));
        $ids=[];
        foreach (self::observations($r) as $p) {
            self::assertSame('final-observability',$p['graph_code']);
            self::assertSame('1.0.0',$p['graph_version']);
            self::assertNotSame('discard',$p['operation_id']);
            if ($p['operation_id']==='finish') {
                self::assertSame('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',$p['trace_id']);
                self::assertSame(12,$p['timestamp']);
            }
            $ids[]=$p['observation_id'];
        }
        self::assertCount(count($ids),array_unique($ids));
        foreach ($metrics->records as $record) { self::assertArrayNotHasKey('session_id',$record['labels']); }
        self::assertStringNotContainsString('private-',json_encode(self::snapshot($r),JSON_THROW_ON_ERROR));
        self::assertSame('private-output-marker',$end->payload['outputs'][0]['content']);
        self::assertSame(-7,$s->state->currentNodeId);
    }

    public function testPendingBatchCannotPublishInsideAnotherCalculationOrRegistration():void
    {
        $r=self::runtime();[$engine,$d]=$r;$g=self::graph();
        $s=$engine->start($g,'es',new Context(['secret'=>'private-operand-marker']),sessionId:'s',
            operationId:'pending',deferEvents:true);
        $batch=$s->eventBatch;
        [, $other]=$d->collectOperation('preview','other','other-session',1,function()use($batch,$r){
            try { $batch->publish();self::fail('Expected publication guard.'); }
            catch (LogicException) {}
            self::assertFalse($batch->isConsumed());
            self::assertSame([[],[],[],[]],self::snapshot($r));
        });
        $other->discard();
        $d->registerSubscriptions(function()use($batch){
            try { $batch->publish();self::fail('Expected registration guard.'); }
            catch (LogicException) {}
            self::assertFalse($batch->isConsumed());
        });
        self::assertTrue($batch->publish());
        self::assertTrue($batch->isConsumed());
        foreach (self::observations($r) as $p) { self::assertSame('pending',$p['operation_id']); }
    }

    public function testHealthOnlyExportsHealthFieldsAndKeepsCountsExclusive():void
    {
        $registry=new HealthCheckRegistry();
        $registry->register(new class implements HealthCheckInterface {
            public function name():string { return 'custom'; }
            public function check():HealthReport {
                return HealthReport::healthy('custom',[
                    'graph_code'=>'g','node_count'=>2,'session_id'=>'private-session',
                    'operation_id'=>'private-op','trace_id'=>str_repeat('a',32),
                    'state'=>['node_id'=>7,'graph_code'=>'g'],
                ]);
            }
        });
        $registry->register(new class implements HealthCheckInterface {
            public function name():string {return 'empty';}
            public function check():HealthReport {return HealthReport::aggregate('empty',[]);}
        },false);
        $r=$registry->readiness();
        self::assertFalse($r->healthy);
        self::assertSame(['node_count'=>2,'graph_code'=>'g'],$r->checks[0]->details);
        self::assertSame(1,$r->details['passed_checks']);
        self::assertSame(1,$r->details['failed_checks']);
        self::assertSame(0,$r->details['skipped_checks']);
        self::assertSame(['empty:check_invalid_response'],$r->reasons);
    }

    public function testLogBridgeAppliesPolicyToWholeEnvelope():void
    {
        $path=tempnam(sys_get_temp_dir(),'ek-audit-');$previous=ini_get('error_log');
        ini_set('error_log',$path);
        try {
            (new LogEventBridge())->publish(new ExecKernelEvent(
                ExecKernelEventType::TERMINAL_REACHED,['node_id'=>0,'context'=>['password'=>'private-marker']],
                0,"private-session\nforged",graphCode:str_repeat('x',257),flowId:0,
                operationId:"private-operation\nforged",eventId:'event-1',phase:'result',sequence:1,
            ));
            $raw=file_get_contents($path);
        } finally {ini_set('error_log',$previous);unlink($path);}
        $json=json_decode(substr($raw,strpos($raw,'{')),true,512,JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('session_id',$json);
        self::assertArrayNotHasKey('operation_id',$json);
        self::assertArrayNotHasKey('graph_code',$json);
        self::assertSame(0,$json['flow_id']);
        self::assertSame(0,$json['timestamp']);
        self::assertSame('event-1',$json['event_id']);
        self::assertSame(['node_id'=>0],$json['data']);
    }

    public function testDirectLimiterDoesNotMergeExplicitInvalidIdentityIntoUnknownBucket():void
    {
        $sink=new FinalObservabilityErrors();
        $limiter=new RateLimitedErrorTelemetryEmitter($sink,clock:static fn()=>0);
        $event=['error_code'=>'EK-TIME-002','session_id'=>'s','timestamp'=>0];
        $limiter->emit($event+['graph_code'=>str_repeat('x',257)]);
        $limiter->emit($event+['graph_code'=>"bad\ncode"]);
        $limiter->emit($event);
        self::assertCount(1,$sink->records);
        self::assertSame(2,$limiter->statistics()['suppressed_invalid_identity']);
        self::assertSame(0,$limiter->statistics()['suppressed_duplicate']);
    }
}
final class FinalObservabilityTrace implements TraceAdapterInterface,TraceContextProviderInterface
{
    public string $parent='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    public array $records=[];
    public function captureTraceContext():array {return ['trace_id'=>$this->parent,'span_id'=>substr($this->parent,0,16)];}
    public function getCurrentTraceId():?string {return $this->parent;}
    public function getCurrentSpanId():?string {return substr($this->parent,0,16);}
    public function level():string {return TraceLevel::DEBUG;}
    public function shouldEmit(string $event):bool {return true;}
    public function emit(array $trace):void {$this->records[]=$trace;}
}
final class FinalObservabilityErrors implements ErrorTelemetryEmitterInterface
{
    public array $records=[];
    public function emit(array $event):void {$this->records[]=$event;}
}
final class FinalObservabilityMetrics implements MetricsAdapterInterface
{
    public array $records=[];
    public function incrementCounter(string $name,array $labels=[],int $amount=1):void {$this->records[]=['name'=>$name,'labels'=>$labels,'value'=>$amount];}
    public function observeHistogram(string $name,float $value,array $labels=[]):void {$this->records[]=['name'=>$name,'labels'=>$labels,'value'=>$value];}
    public function setGauge(string $name,float $value,array $labels=[]):void {$this->records[]=['name'=>$name,'labels'=>$labels,'value'=>$value];}
    public function values(string $name):array {return array_column(array_values(array_filter($this->records,fn($r)=>$r['name']===$name)),'value');}
    public function count(string $name):int {return array_sum($this->values($name));}
}
