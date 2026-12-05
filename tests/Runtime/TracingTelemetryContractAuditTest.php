<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ArrayExecKernelLogger;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\ErrorTelemetrySanitizer;
use ExecKernel\Observability\ErrorTelemetrySeverityMapper;
use ExecKernel\Observability\OpenTelemetryErrorEmitter;
use ExecKernel\Observability\OpenTelemetryTraceAdapter;
use ExecKernel\Observability\RateLimitedErrorTelemetryEmitter;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Observability\TraceContextProviderInterface;
use ExecKernel\Observability\TraceIdentity;
use ExecKernel\Observability\TraceLevel;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context as OtelContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TracingTelemetryContractAuditTest extends TestCase
{
    private const TRACE_A='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const TRACE_B='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SPAN_A='aaaaaaaaaaaaaaaa';
    private const SPAN_B='bbbbbbbbbbbbbbbb';

    private static function graph(string $code='trace-audit'): \ExecKernel\Domain\Graph\Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>$code,'graph_version'=>'1.0.0','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
        ]))->load($code);
    }

    public function testParentIsCapturedOncePerOperationAndSharedByDeferredLogsAndTraces():void
    {
        $trace=new TelemetryAuditTraceAdapter();
        $logger=new ArrayExecKernelLogger();
        $engine=(new ExecKernelFactory())->build(traceEmitter:$trace,logger:$logger,timeProvider:FixedTimeProvider::fromTimestamp(0));
        $g=self::graph();
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'session-not-a-trace',
            deferEvents:true,operationId:'first-op');
        self::assertSame(1,$trace->captures);
        self::assertSame([],$trace->records);
        self::assertSame([],$logger->entries());
        $trace->identity=['trace_id'=>self::TRACE_B,'span_id'=>self::SPAN_B,'trace_flags'=>0];
        self::assertTrue($start->eventBatch->publish());
        self::assertNotEmpty($trace->records);
        foreach (array_merge($trace->records,array_column($logger->entries(),'context')) as $record) {
            self::assertSame(self::TRACE_A,$record['trace_id']);
            self::assertSame(self::SPAN_A,$record['span_id']);
            self::assertSame(1,$record['trace_flags']);
            self::assertSame('first-op',$record['operation_id']);
            self::assertSame(0,$record['timestamp']);
        }
        $trace->records=[];
        $end=$engine->choose($g,$start->state,0,'es',sessionId:'session-not-a-trace',timestamp:1,operationId:'second-op');
        self::assertSame(0,$end->state->currentNodeId);
        self::assertSame(2,$trace->captures);
        foreach ($trace->records as $record) {
            self::assertSame(self::TRACE_B,$record['trace_id']);
            self::assertSame(self::SPAN_B,$record['span_id']);
            self::assertSame('second-op',$record['operation_id']);
        }
    }

    public function testOperationWithoutParentOrSessionStillTracesAndNeverFabricatesIds():void
    {
        $trace=new TelemetryAuditTraceAdapter();$trace->identity=[];
        $engine=(new ExecKernelFactory())->build(traceEmitter:$trace,timeProvider:FixedTimeProvider::fromTimestamp(0));
        $engine->start(self::graph(),'es',operationId:'anonymous-operation');
        self::assertNotEmpty($trace->records);
        foreach ($trace->records as $record) {
            self::assertArrayNotHasKey('trace_id',$record);
            self::assertArrayNotHasKey('span_id',$record);
            self::assertSame('anonymous-operation',$record['operation_id']);
        }
        $error=ErrorTelemetryEventBuilder::build('EK-RULE-002','secret',[
            'trace_id'=>self::TRACE_A,'span_id'=>self::SPAN_A,
        ],sessionId:'not-a-trace',timestamp:0);
        self::assertArrayNotHasKey('trace_id',$error);
        self::assertArrayNotHasKey('span_id',$error);
        self::assertArrayNotHasKey('context',$error);
        self::assertSame('not-a-trace',$error['session_id']);
        $error=ErrorTelemetryEventBuilder::build('EK-RULE-002','secret',traceId:self::TRACE_A,spanId:self::SPAN_A,timestamp:0);
        self::assertSame(self::TRACE_A,$error['trace_id']);
        self::assertSame(self::SPAN_A,$error['span_id']);
        foreach ([PHP_INT_MIN,-1,0,PHP_INT_MAX] as $timestamp) {
            self::assertSame($timestamp,ErrorTelemetryEventBuilder::build('EK-RULE-002','error',timestamp:$timestamp)['timestamp']);
        }
    }

    public function testErrorsAndTraceObservationsUseSameParentEvenIfAdapterChangesDuringDelivery():void
    {
        $trace=new TelemetryAuditTraceAdapter();$sink=new TelemetryAuditErrorSink();
        $engine=(new ExecKernelFactory())->build(traceEmitter:$trace,errorTelemetryEmitter:$sink,timeProvider:FixedTimeProvider::fromTimestamp(0));
        $g=self::graph();$s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s')->state;
        $trace->records=[];
        $trace->onEmit=static function()use($trace){$trace->identity=['trace_id'=>self::TRACE_B,'span_id'=>self::SPAN_B];};
        try {
            $engine->choose($g,$s,0,'es',new Context(['age'=>10]),sessionId:'s',timestamp:1,operationId:'blocked-op');
            self::fail('Expected rejection');
        } catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-002',$e->ekCode); }
        self::assertNotEmpty($sink->records);
        foreach (array_merge($trace->records,$sink->records) as $record) {
            self::assertSame(self::TRACE_A,$record['trace_id']);
            self::assertSame(self::SPAN_A,$record['span_id']);
            self::assertSame('blocked-op',$record['operation_id']);
            self::assertSame('trace-audit',$record['graph_code']);
        }
        self::assertSame(2,$trace->captures);
    }

    public function testDeliveryClockNotEventTimestampControlsDedupAndGraphScope():void
    {
        $sink=new TelemetryAuditErrorSink();$clock=0;
        $limiter=new RateLimitedErrorTelemetryEmitter($sink,5,2,clock:static function()use(&$clock){return $clock;});
        $event=['graph_code'=>'a','graph_version'=>'1.0.0','session_id'=>'same','error_code'=>'EK-TIME-002',
            'timestamp'=>0,'node_id'=>0,'edge_id'=>0];
        $limiter->emit($event);
        $limiter->emit(array_replace($event,['timestamp'=>PHP_INT_MAX])); // not a new quota window
        $limiter->emit(array_replace($event,['graph_code'=>'b','timestamp'=>0]));
        $limiter->emit(array_replace($event,['graph_version'=>'2.0.0']));
        $limiter->emit(array_replace($event,['edge_id'=>-7]));
        $limiter->emit(array_replace($event,['edge_id'=>1]));
        self::assertCount(4,$sink->records);
        self::assertSame(1,$limiter->statistics()['suppressed_duplicate']);
        self::assertSame(1,$limiter->statistics()['suppressed_quota']);
        $clock=-1;$limiter->emit($event);
        self::assertCount(4,$sink->records);
        $clock=5;$limiter->emit(array_replace($event,['timestamp'=>-1]));
        self::assertCount(5,$sink->records);
        self::assertSame(-1,$sink->records[4]['timestamp']);
        self::assertSame(1,$limiter->statistics()['buckets']);
        self::assertSame(1,$limiter->statistics()['fingerprints']);
    }

    public function testBoundedLimiterRejectsNewLiveKeysAndReclaimsExpiredCapacity():void
    {
        $sink=new TelemetryAuditErrorSink();$clock=0;
        $limiter=new RateLimitedErrorTelemetryEmitter($sink,5,1,clock:static function()use(&$clock){return $clock;},
            maxBuckets:2,maxFingerprints:2);
        for ($i=0;$i<100;++$i) {
            $limiter->emit(['graph_code'=>'g','session_id'=>'session-'.$i,'error_code'=>'EK-RULE-002','timestamp'=>0]);
        }
        self::assertCount(2,$sink->records);
        self::assertSame(2,$limiter->statistics()['buckets']);
        self::assertSame(2,$limiter->statistics()['fingerprints']);
        self::assertSame(98,$limiter->statistics()['suppressed_capacity']);
        $clock=5;$limiter->emit(['graph_code'=>'g','session_id'=>'new','error_code'=>'EK-RULE-002']);
        self::assertCount(3,$sink->records);
        self::assertSame(1,$limiter->statistics()['buckets']);
        self::assertSame(1,$limiter->statistics()['fingerprints']);
    }

    public function testWrapDoesNotChangeExplicitPolicyAndDebugNeverBypassesRedaction():void
    {
        $sink=new TelemetryAuditErrorSink();
        $limiter=new RateLimitedErrorTelemetryEmitter($sink,debug:true,allowedSeverities:[]);
        self::assertSame($limiter,RateLimitedErrorTelemetryEmitter::wrap($limiter));
        $raw=['error_code'=>'EK-INFO-001','message'=>'secret-message','context'=>['authorization'=>'secret-token']];
        $limiter->emit($raw);$limiter->emit($raw);
        self::assertCount(2,$sink->records);
        self::assertStringNotContainsString('secret-',json_encode($sink->records,JSON_THROW_ON_ERROR));
        $limiter->setDebug(false);$limiter->emit($raw);
        self::assertCount(2,$sink->records); // explicit empty allowlist
        self::assertSame(1,$limiter->statistics()['suppressed_severity']);
        self::assertSame(RateLimitedErrorTelemetryEmitter::wrap($sink),RateLimitedErrorTelemetryEmitter::wrap($sink));
    }

    public function testFailedAndReentrantSinksDoNotEscapeOrRetryInfinitely():void
    {
        $reports=[];$limiter=null;
        $sink=new class implements ErrorTelemetryEmitterInterface {
            public int $calls=0;
            public ?RateLimitedErrorTelemetryEmitter $limiter=null;
            public function emit(array $event):void {
                ++$this->calls;$this->limiter->emit($event);throw new RuntimeException('secret-export-error');
            }
        };
        $limiter=new RateLimitedErrorTelemetryEmitter($sink,clock:static fn()=>0,
            failureObserver:static function(array $report)use(&$reports,&$limiter){
                $reports[]=$report;$limiter->emit(['error_code'=>'EK-RULE-002']);throw new RuntimeException('observer failure');
            });
        $sink->limiter=$limiter;
        $event=['graph_code'=>'g','session_id'=>'s','error_code'=>'EK-RULE-002'];
        $limiter->emit($event);$limiter->emit($event);
        self::assertSame(1,$sink->calls);
        self::assertSame(1,$limiter->statistics()['failed']);
        self::assertSame(2,$limiter->statistics()['suppressed_reentrant']);
        self::assertSame(1,$limiter->statistics()['suppressed_duplicate']);
        self::assertSame([['channel'=>'error_telemetry','exception'=>RuntimeException::class]],$reports);
    }

    public static function severityCases():iterable
    {
        yield ['EK-TIME-001','RULE_FAILURE'];
        yield ['EK-TIME-002','BLOCKER'];
        yield ['EK-SEC-NAV-002','RULE_FAILURE'];
        yield ['EK-SEC-NAV-001','BLOCKER'];
        yield ['EK-WARN-001','WARNING'];
        yield ['EK-INFO-001','INFO'];
        yield ['EK-GRAPH-001','FATAL'];
    }

    #[DataProvider('severityCases')]
    public function testSanitizerAndMapperAgreeWhenSeverityMissingOrInvalid(string $code,string $severity):void
    {
        self::assertSame($severity,ErrorTelemetrySeverityMapper::resolve($code));
        self::assertSame($severity,ErrorTelemetrySanitizer::sanitizeEvent(['error_code'=>$code])['severity']);
        self::assertSame($severity,ErrorTelemetrySanitizer::sanitizeEvent(['error_code'=>$code,'severity'=>'invalid'])['severity']);
    }

    public function testExporterFailureReporterIsMinimalAndNonRecursive():void
    {
        $reports=[];$emitter=null;$calls=0;
        $emitter=new \ExecKernel\Observability\WebhookErrorEmitter(
            'https://example.test/errors',['content-type'=>'text/plain'],1.0,
            static function(string $url,array $headers,string $body)use(&$calls):void {
                ++$calls;
                self::assertSame(['Content-Type'=>'application/json'],$headers);
                throw new RuntimeException('secret-delivery-error');
            },
            static function(array $report)use(&$reports,&$emitter):void {
                $reports[]=$report;
                $emitter->emit(['error_code'=>'EK-RULE-002']);
                throw new RuntimeException('report failed');
            },
        );
        $emitter->emit(['error_code'=>'EK-RULE-002','message'=>'secret']);
        self::assertSame(1,$calls);
        self::assertSame([['channel'=>'webhook_error','stage'=>'emit','exception'=>RuntimeException::class]],$reports);
    }

    public static function invalidWebhookConfigurations():iterable
    {
        yield ['file:///etc/passwd',[],1.0];
        yield ['https://user:pass@example.test/x',[],1.0];
        yield ['https://example.test/x#fragment',[],1.0];
        yield ['https://example.test/x',['Bad'=>"a\r\nb"],1.0];
        yield ['https://example.test/x',['X-Test'=>'a','x-test'=>'b'],1.0];
        yield ['https://example.test/x',[],INF];
        yield ['https://example.test/x',[],0.0];
    }

    #[DataProvider('invalidWebhookConfigurations')]
    public function testInvalidErrorTransportConfigurationRejectedBeforeDelivery(string $url,array $headers,float $timeout):void
    {
        $this->expectException(InvalidArgumentException::class);
        new \ExecKernel\Observability\WebhookErrorEmitter($url,$headers,$timeout,static fn()=>null);
    }

    public function testInvalidTraceIdentifiersAreRemovedWithoutAcceptingOrphanSpan():void
    {
        foreach (['session-id',str_repeat('0',32),str_repeat('A',32),str_repeat('a',31)] as $trace) {
            $p=ErrorTelemetrySanitizer::sanitizeEvent(['trace_id'=>$trace,'span_id'=>self::SPAN_A]);
            self::assertArrayNotHasKey('trace_id',$p);self::assertArrayNotHasKey('span_id',$p);
        }
        self::assertSame(['trace_id'=>self::TRACE_A],TraceIdentity::fields(['trace_id'=>self::TRACE_A,'span_id'=>str_repeat('0',16)]));
        self::assertSame([],TraceIdentity::fields(['span_id'=>self::SPAN_A]));
    }

    public function testOtelUsesCapturedParentNotAmbientAndAlwaysEndsCreatedSpan():void
    {
        $parents=[];$ends=0;$reports=[];
        $span=$this->createMock(SpanInterface::class);
        $span->method('addEvent')->willThrowException(new RuntimeException('export failure'));
        $span->method('end')->willReturnCallback(static function()use(&$ends){++$ends;});
        $builder=$this->createMock(SpanBuilderInterface::class);
        $builder->method('setParent')->willReturnCallback(static function($context)use(&$parents,$builder){
            $parents[]=Span::fromContext($context)->getContext();return $builder;
        });
        $builder->method('setAttributes')->willReturnSelf();
        $builder->method('startSpan')->willReturn($span);
        $builder->expects(self::never())->method('setStartTimestamp');
        $tracer=$this->createMock(TracerInterface::class);$tracer->method('spanBuilder')->willReturn($builder);
        $report=static function(array $r)use(&$reports){$reports[]=$r;};
        $adapter=new OpenTelemetryTraceAdapter($tracer,TraceLevel::DEBUG,$report);
        $scope=Span::wrap(SpanContext::create(self::TRACE_A,self::SPAN_A,1))->activate();
        try { $captured=$adapter->captureTraceContext(); } finally { $scope->detach(); }
        $ambient=Span::wrap(SpanContext::create(self::TRACE_B,self::SPAN_B,0))->activate();
        try {
            $adapter->emit($captured+['event'=>'NodeEnter','timestamp'=>0,'payload'=>['node_id'=>0]]);
            (new OpenTelemetryErrorEmitter($tracer,$report))->emit($captured+['error_code'=>'EK-RULE-002','timestamp'=>0]);
            $adapter->emit(['event'=>'NodeEnter','session_id'=>'no-parent','timestamp'=>0]);
        } finally {$ambient->detach();}
        self::assertCount(3,$parents);
        self::assertSame(3,$ends);
        self::assertSame(['otel_trace','otel_error','otel_trace'],array_column($reports,'channel'));
        self::assertSame(['emit','emit','emit'],array_column($reports,'stage'));
        foreach (array_slice($parents,0,2) as $context) {
            self::assertSame(self::TRACE_A,$context->getTraceId());
            self::assertSame(self::SPAN_A,$context->getSpanId());
            self::assertSame(1,$context->getTraceFlags());
        }
        self::assertFalse($parents[2]->isValid());
    }
}

final class TelemetryAuditTraceAdapter implements TraceAdapterInterface,TraceContextProviderInterface
{
    public int $captures=0;
    public array $records=[];
    public array $identity=['trace_id'=>'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','span_id'=>'aaaaaaaaaaaaaaaa','trace_flags'=>1];
    public ?Closure $onEmit=null;
    public function captureTraceContext():array {++$this->captures;return $this->identity;}
    public function emit(array $trace):void {$this->records[]=$trace;if ($this->onEmit!==null) {($this->onEmit)();}}
    public function level():string {return TraceLevel::DEBUG;}
    public function shouldEmit(string $event):bool {return true;}
    public function getCurrentTraceId():?string {return $this->identity['trace_id']??null;}
    public function getCurrentSpanId():?string {return $this->identity['span_id']??null;}
}
final class TelemetryAuditErrorSink implements ErrorTelemetryEmitterInterface
{
    public array $records=[];
    public function emit(array $event):void {$this->records[]=$event;}
}
