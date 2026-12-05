<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\ArrayAuditLogger;
use ExecKernel\Observability\ArrayExecKernelLogger;
use ExecKernel\Observability\AuditEvent;
use ExecKernel\Observability\AuditLoggerInterface;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use ExecKernel\Observability\ErrorTelemetryEventBuilder;
use ExecKernel\Observability\ErrorTelemetrySanitizer;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\ObservationData;
use ExecKernel\Observability\PsrLoggerErrorTelemetryEmitter;
use ExecKernel\Observability\TraceAdapterInterface;
use ExecKernel\Observability\TraceLevel;
use PHPUnit\Framework\TestCase;

final class ObservabilityContractAuditTest extends TestCase
{
    private static function graph(): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'obs-contract','graph_version'=>'1.0.0','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>[
                'key'=>'credential','operator'=>'==','value'=>'private-condition-marker',
            ]]],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'private-output-marker']],
        ]))->load('obs-contract');
    }

    private static function runtime(?PluginRegistry $registry=null):array
    {
        $log=new ArrayExecKernelLogger();
        $audit=new ArrayAuditLogger();
        $trace=new ObservationAuditTrace();
        $error=new ObservationAuditErrors();
        $engine=(new ExecKernelFactory())->build(
            pluginRegistry:$registry,timeProvider:FixedTimeProvider::fromTimestamp(0),
            logger:$log,auditLogger:$audit,traceEmitter:$trace,errorTelemetryEmitter:$error,
        );
        return [$engine,$log,$audit,$trace,$error];
    }

    private static function context():Context
    {
        return new Context(['credential'=>'private-condition-marker','password'=>'private-password-marker']);
    }

    private static function records(ArrayExecKernelLogger $log,ArrayAuditLogger $audit,
        ObservationAuditTrace $trace,ObservationAuditErrors $error):array
    {
        return array_merge(array_column($log->entries(),'context'),
            array_map(fn(AuditEvent $event)=>$event->data,$audit->events()),$trace->records,$error->records);
    }

    private static function assertPrivateMarkersAbsent(array $records):void
    {
        $json=json_encode($records,JSON_THROW_ON_ERROR);
        foreach (['private-condition-marker','private-password-marker','private-output-marker','private-exception-marker'] as $marker) {
            self::assertStringNotContainsString($marker,$json);
        }
    }

    private static function assertOperation(array $records,string $op,string $session,int $timestamp):void
    {
        self::assertNotEmpty($records);
        $ids=[];
        foreach ($records as $data) {
            self::assertSame('obs-contract',$data['graph_code']);
            self::assertSame('1.0.0',$data['graph_version']);
            self::assertSame($op,$data['operation_id']);
            self::assertSame($session,$data['session_id']);
            self::assertSame($timestamp,$data['timestamp']);
            self::assertContains($data['event_phase'],['result','diagnostic']);
            self::assertIsInt($data['observation_sequence']);
            $ids[]=$data['observation_id'];
        }
        self::assertCount(count($ids),array_unique($ids));
        self::assertPrivateMarkersAbsent($records);
    }

    public function testDeferredStartAndTransitionSharePublicationBoundaryWithoutExposingSidecars():void
    {
        [$engine,$log,$audit,$trace,$error]=self::runtime();$g=self::graph();
        $start=$engine->start($g,'es',self::context(),sessionId:'s',deferEvents:true,operationId:'start-1');
        self::assertSame([],self::records($log,$audit,$trace,$error));
        foreach ($start->eventBatch->events as $row) {
            self::assertArrayNotHasKey('observation_id',$row['payload']);
        }
        self::assertTrue($start->eventBatch->publish());
        $initial=self::records($log,$audit,$trace,$error);
        self::assertOperation($initial,'start-1','s',0);
        self::assertSame(['SESSION_STARTED','NODE_VISITED'],array_map(fn($e)=>$e->event,$audit->events()));
        $discard=$engine->choose($g,$start->state,0,'es',sessionId:'s',timestamp:1,deferEvents:true,operationId:'discarded');
        self::assertSame($initial,self::records($log,$audit,$trace,$error));
        self::assertTrue($discard->eventBatch->discard());
        self::assertSame($initial,self::records($log,$audit,$trace,$error));
        $end=$engine->choose($g,$start->state,0,'es',sessionId:'s',timestamp:1,deferEvents:true,operationId:'committed');
        self::assertSame($initial,self::records($log,$audit,$trace,$error));
        self::assertTrue($end->eventBatch->publish());
        self::assertFalse($end->eventBatch->publish());
        $committed=array_values(array_filter(self::records($log,$audit,$trace,$error),
            fn($p)=>($p['operation_id'] ?? null)==='committed'));
        self::assertOperation($committed,'committed','s',1);
        self::assertSame(0,$end->state->currentNodeId);
        self::assertSame('private-output-marker',$end->payload['outputs'][0]['content']);
        self::assertSame('private-condition-marker',$end->state->context->get('credential'));
        self::assertSame(-7,$start->state->currentNodeId);
        $names=array_map(fn($e)=>$e->event,$audit->events());
        self::assertSame(['SESSION_STARTED','NODE_VISITED','EDGE_TAKEN','NODE_VISITED','TERMINAL_REACHED','SESSION_TERMINATED'],$names);
    }

    public function testLogicalFailureKeepsDiagnosticsButNeverAnnouncesSuccess():void
    {
        $registry=new PluginRegistry();
        $registry->addOutputHook(ObservationAuditFailingHook::class);
        [$engine,$log,$audit,$trace,$error]=self::runtime($registry);$g=self::graph();
        $s=$engine->start($g,'es',self::context(),sessionId:'s')->state;
        $before=$s->toArray();
        try {
            $engine->choose($g,$s,0,'es',sessionId:'s',timestamp:2,operationId:'failed');
            self::fail('Expected hook failure');
        } catch (RuntimeException $e) { self::assertSame('private-exception-marker',$e->getMessage()); }
        $rows=array_values(array_filter(self::records($log,$audit,$trace,$error),
            fn($p)=>($p['operation_id']??null)==='failed'));
        self::assertOperation($rows,'failed','s',2);
        foreach ($rows as $p) { self::assertSame('diagnostic',$p['event_phase']); }
        self::assertSame(['SESSION_STARTED','NODE_VISITED'],array_map(fn($a)=>$a->event,$audit->events()));
        self::assertSame(['Session started'],array_column($log->entries(),'message'));
        self::assertSame($before,$s->toArray());
    }

    public function testRuleRejectionPreservesErrorAndCorrelatedMinimalDiagnostics():void
    {
        [$engine,$log,$audit,$trace,$error]=self::runtime();$g=self::graph();
        $s=$engine->start($g,'es',self::context(),sessionId:'s')->state;
        try {
            $engine->choose($g,$s,0,'es',new Context(['credential'=>'private-exception-marker']),
                sessionId:'s',timestamp:1,deferEvents:true,operationId:'blocked');
            self::fail('Expected rule rejection');
        } catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-002',$e->ekCode); }
        $rows=array_values(array_filter(self::records($log,$audit,$trace,$error),fn($p)=>($p['operation_id']??null)==='blocked'));
        self::assertOperation($rows,'blocked','s',1);
        foreach ($rows as $p) { self::assertSame('diagnostic',$p['event_phase']); }
        self::assertNotEmpty($error->records);
        self::assertContains('RULE_BLOCKED_EDGE',array_map(fn($a)=>$a->event,$audit->events()));
        self::assertSame('private-condition-marker',$s->context->get('credential'));
        self::assertSame(-7,$s->currentNodeId);
    }

    public function testResumeAuditReportsRestorationAndNeverAnotherVisit():void
    {
        [$engine,$log,$audit,$trace,$error]=self::runtime();$g=self::graph();
        $s=$engine->start($g,'es',self::context(),sessionId:'s')->state;
        $end=$engine->choose($g,$s,0,'es',sessionId:'s')->state;
        $engine->resume($g,$end,'es',sessionId:'s',operationId:'restore');
        $events=array_values(array_filter($audit->events(),fn($a)=>($a->data['operation_id']??null)==='restore'));
        self::assertSame(['SESSION_RESTORED'],array_map(fn($a)=>$a->event,$events));
        self::assertOperation(array_map(fn($a)=>$a->data,$events),'restore','s',0);
        self::assertSame([],array_filter($trace->records,fn($p)=>($p['operation_id']??null)==='restore'&&$p['event']==='NodeEnter'));
    }

    public function testAllowlistDoesNotTraverseArbitraryDataOrCoerceIds():void
    {
        $object=new ObservationAuditStringable();
        $recursive=[];$recursive['self']=&$recursive;
        $data=ErrorTelemetrySanitizer::sanitizeEvent([
            'error_code'=>'ek-rule-002','message'=>'private-exception-marker','flow_id'=>'42','edge_id'=>'0.5',
            'node_id'=>-7,'graph_code'=>'obs-contract','graph_version'=>'1.0.0','operation_id'=>'op','timestamp'=>0,
            'context'=>['password'=>'private-password-marker','nested'=>['authorization'=>'private-condition-marker'],
                'actual'=>$object,'object'=>$object,'recursive'=>$recursive,'duration_ms'=>1.5,
                'node_id'=>0,'reason'=>'ttl','message'=>'private-exception-marker'],
        ]);
        self::assertSame(0,$object->calls);
        self::assertSame('EK-RULE-002',$data['error_code']);
        self::assertSame('ExecKernel error',$data['message']);
        self::assertArrayNotHasKey('edge_id',$data);
        self::assertArrayNotHasKey('flow_id',$data);
        self::assertSame(-7,$data['node_id']);
        self::assertSame('obs-contract',$data['graph_code']);
        self::assertSame('op',$data['operation_id']);
        self::assertSame(0,$data['timestamp']);
        self::assertSame(0,$data['context']['node_id']);
        self::assertSame(1.5,$data['context']['duration_ms']);
        self::assertSame('ttl',$data['context']['reason']);
        self::assertCount(3,$data['context']);
        self::assertPrivateMarkersAbsent([$data]);
        self::assertArrayNotHasKey('timestamp',ErrorTelemetrySanitizer::sanitizeEvent(['timestamp'=>'tomorrow']));
        self::assertSame(0,ErrorTelemetrySanitizer::sanitizeEvent(['timestamp'=>'1970-01-01T01:00:00+01:00'])['timestamp']);
    }

    public function testBuilderAndPsrExporterPreserveIdentityWithoutPrivateExceptionMessage():void
    {
        $event=ErrorTelemetryEventBuilder::build('EK-RULE-002','private-exception-marker',[
            'edge_id'=>'0.5','password'=>'private-password-marker','node_id'=>0,
        ],sessionId:'s',timestamp:0);
        self::assertArrayNotHasKey('edge_id',$event);
        self::assertSame(0,$event['node_id']);
        self::assertPrivateMarkersAbsent([$event]);
        $logger=new ArrayExecKernelLogger();
        (new PsrLoggerErrorTelemetryEmitter($logger))->emit($event+[
            'graph_code'=>'obs-contract','graph_version'=>'1.0.0','operation_id'=>'op','observation_id'=>'obs',
            'event_phase'=>'diagnostic','observation_sequence'=>1,
        ]);
        $entry=$logger->entries()[0];
        self::assertSame('op',$entry['context']['operation_id']);
        self::assertSame('obs',$entry['context']['observation_id']);
        self::assertSame('obs-contract',$entry['context']['graph_code']);
        self::assertSame('1.0.0',$entry['context']['graph_version']);
        self::assertPrivateMarkersAbsent([$entry]);
    }

    public function testAuditFailureDoesNotLeakExceptionMessageOrPreventPublishedResult():void
    {
        $audit=new ObservationAuditFailingLogger();
        $engine=(new ExecKernelFactory())->build(auditLogger:$audit,timeProvider:FixedTimeProvider::fromTimestamp(0));
        $s=$engine->start(self::graph(),'es',self::context(),sessionId:'s',deferEvents:true,operationId:'audit-fail');
        self::assertSame([],$audit->records);
        self::assertTrue($s->eventBatch->publish());
        self::assertSame(['AUDIT_LOG_FAILURE','NODE_VISITED'],array_map(fn($e)=>$e->event,$audit->records));
        self::assertSame('audit-fail',$audit->records[0]->data['operation_id']);
        self::assertPrivateMarkersAbsent(array_map(fn($e)=>$e->data,$audit->records));
        self::assertSame(-7,$s->state->currentNodeId);
    }

    public function testDataPolicyPreservesOnlyBoundedSafeOperationalShape():void
    {
        $data=ObservationData::fields([
            'graph_code'=>str_repeat('x',257),'trace_id'=>"id\nforged",'node_id'=>0,'edge_id'=>-2,
            'flow_id'=>0,'duration_ms'=>INF,'latency_ms'=>0.25,'state'=>['current_node'=>0,'context'=>['password'=>'private-password-marker']],
            'payload'=>['content'=>'private-output-marker'],'languages'=>['es','en',new stdClass()],
        ]);
        self::assertSame(['flow_id'=>0,'node_id'=>0,'edge_id'=>-2,'latency_ms'=>0.25],array_intersect_key($data,array_flip(['node_id','edge_id','flow_id','latency_ms'])));
        self::assertArrayNotHasKey('graph_code',$data);
        self::assertArrayNotHasKey('trace_id',$data);
        self::assertArrayNotHasKey('duration_ms',$data);
        self::assertSame(['current_node'=>0],$data['state']);
        self::assertSame(['es','en'],$data['languages']);
        self::assertPrivateMarkersAbsent([$data]);
    }
}

final class ObservationAuditTrace implements TraceAdapterInterface
{
    public array $records=[];
    public function emit(array $trace):void { $this->records[]=$trace; }
    public function level():string { return TraceLevel::DEBUG; }
    public function shouldEmit(string $event):bool { return true; }
    public function getCurrentTraceId():?string { return 'trace-audit'; }
    public function getCurrentSpanId():?string { return 'span-audit'; }
}
final class ObservationAuditErrors implements ErrorTelemetryEmitterInterface
{
    public array $records=[];
    public function emit(array $event):void { $this->records[]=$event; }
}
final class ObservationAuditFailingHook implements PayloadOutputHookInterface
{
    public function apply(Graph $g,SessionState $s,string $lang,array $payload):array
    {
        if ($s->currentNodeId===0) { throw new RuntimeException('private-exception-marker'); }
        return $payload;
    }
}
final class ObservationAuditStringable
{
    public int $calls=0;
    public function __toString():string { ++$this->calls;return 'private-password-marker'; }
}
final class ObservationAuditFailingLogger implements AuditLoggerInterface
{
    public array $records=[];
    public function log(AuditEvent $event):void
    {
        if ($event->event==='SESSION_STARTED') { throw new RuntimeException('private-exception-marker'); }
        $this->records[]=$event;
    }
}
