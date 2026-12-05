<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\BoundedRuntimeMonitor;
use ExecKernel\Domain\Engine\ConditionCostMonitor;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\ConversionDiveMonitor;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\CycleStormMonitor;
use ExecKernel\Domain\Engine\CycleSuspicionMonitor;
use ExecKernel\Domain\Engine\ErrorRateMonitor;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\FlowEventsMonitorTelemetrySink;
use ExecKernel\Domain\Engine\HotNodeMonitor;
use ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink;
use ExecKernel\Domain\Engine\LatencyMonitor;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\NodeDropMonitor;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PerformanceMonitor;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\RuleBlockMonitor;
use ExecKernel\Domain\Engine\RulePressureMonitor;
use ExecKernel\Domain\Engine\RuntimeMonitorFactory;
use ExecKernel\Domain\Engine\RuntimeMonitorInterface;
use ExecKernel\Domain\Engine\ThroughputMonitor;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Observability\GraphHealthCheck;
use ExecKernel\Observability\HealthCheckInterface;
use ExecKernel\Observability\HealthCheckRegistry;
use ExecKernel\Observability\HealthReport;
use ExecKernel\Observability\LoaderHealthCheck;
use ExecKernel\Observability\SchedulerHealthCheck;
use ExecKernel\Observability\SessionPersistenceHealthCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationalMonitorAuditTest extends TestCase
{
    private static function graph(string $code='monitor-audit',?int $id=null):Graph
    {
        $p=['graph_code'=>$code,'graph_version'=>'1.0.0','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]]];
        if ($id!==null) { $p['graph_id']=$id; }
        return (new ArrayGraphLoader($p))->load($code);
    }

    private static function runtime(FlowEventsDispatcher $d,?PluginRegistry $plugins=null):ExecKernel
    {
        $clock=FixedTimeProvider::fromTimestamp(0);
        $e=new ConditionEvaluator([],$d,$clock);
        return new ExecKernel(new Navigator($e,new CycleBreaker($d),$d),new PayloadBuilder(),$d,
            pluginRegistry:$plugins,timeProvider:$clock);
    }

    private static function scope(string $code='g',string $revision='1.0.0'):array
    {
        return ['graph_code'=>$code,'graph_version'=>$revision,'flow_id'=>42];
    }

    private static function values(InMemoryMonitorTelemetrySink $sink,string $name):array
    {
        return array_values(array_filter($sink->metrics(),fn($m)=>$m['name']===$name));
    }

    public function testOperationOutcomeIsPrivateAndFollowsPublicationBoundary():void
    {
        $d=new FlowEventsDispatcher();$sink=new InMemoryMonitorTelemetrySink();
        $rate=new ErrorRateMonitor(0.25,1,['start','choose'],$sink,windowSize:10);
        $throughput=new ThroughputMonitor(60,2,['start','choose'],$sink);
        $record=new OperationalAuditRecorder();
        foreach ([$rate,$throughput,$record,$record] as $m) { $d->addMonitor($m); }
        $public=0;$d->on('runtime.operation.outcome',function()use(&$public){++$public;});
        $engine=self::runtime($d);$g=self::graph();
        $d->startCapture();
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s',deferEvents:true,operationId:'start');
        self::assertSame([],$sink->metrics());self::assertSame([],$record->events);
        self::assertTrue($start->eventBatch->publish());
        self::assertSame(1,count($rate->stats()) ? $rate->stats()[0]['total_count']:0);
        $candidate=$engine->choose($g,$start->state,0,'es',sessionId:'s',timestamp:1,deferEvents:true);
        $before=$sink->metrics();
        self::assertTrue($candidate->eventBatch->discard());
        self::assertSame($before,$sink->metrics());
        try {
            $engine->choose($g,$start->state,0,'es',new Context(['age'=>10]),sessionId:'s',timestamp:1,operationId:'blocked');
            self::fail('Expected rejection');
        } catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-002',$e->ekCode); }
        $end=$engine->choose($g,$start->state,0,'es',sessionId:'s',timestamp:1,operationId:'valid');
        $engine->resume($g,$end->state,'es',sessionId:'s',timestamp:1);
        $engine->getPayload($g,$end->state,'es',timestamp:1);
        $stats=$rate->stats()[0];
        self::assertSame(3,$stats['total_count']);self::assertSame(1,$stats['error_count']);
        self::assertEqualsWithDelta(1/3,$stats['error_rate'],1e-12);
        self::assertSame(3,$throughput->currentWindow()[0]['count']);
        self::assertSame(0,$public);
        $rows=$d->stopCapture();
        self::assertNotContains('runtime.operation.outcome',array_column($rows,'event'));
        $outcomes=array_column(array_values(array_filter($record->events,fn($r)=>$r['event']==='runtime.operation.outcome')),'payload');
        self::assertSame([true,false,true,true,true],array_column($outcomes,'success'));
        self::assertSame(['start','choose','choose','resume','preview'],array_column($outcomes,'operation_kind'));
        self::assertNotContains('condition.evaluate',array_column($record->events,'event'));
        self::assertSame(-7,$start->state->currentNodeId);
        $this->expectException(InvalidArgumentException::class);
        $d->dispatch('runtime.operation.outcome',self::scope()+['success'=>true]);
    }

    public function testFailedPresentationIsFailedOutcomeAndNeverAVisitOrCompletion():void
    {
        $d=new FlowEventsDispatcher();$sink=new InMemoryMonitorTelemetrySink();
        $rate=new ErrorRateMonitor(0.1,1,['start','choose'],$sink);
        $hot=new HotNodeMonitor(1,sink:$sink);
        $d->addMonitor($rate);$d->addMonitor($hot);
        $plugins=new PluginRegistry();$plugins->addOutputHook(OperationalFailingHook::class);
        $engine=self::runtime($d,$plugins);$g=self::graph();
        $s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s')->state;
        try { $engine->choose($g,$s,0,'es',sessionId:'s',timestamp:1);self::fail('Expected failure'); }
        catch (RuntimeException $e) {self::assertSame('hook failed',$e->getMessage());}
        self::assertSame(2,$rate->stats()[0]['total_count']);
        self::assertSame(1,$rate->stats()[0]['error_count']);
        self::assertSame([['graph_code'=>'monitor-audit','graph_version'=>'1.0.0','node_id'=>-7,'visits'=>1]],$hot->visitCounts());
    }

    public function testRuleAndLatencyWindowsDoNotMixGraphOrRevisionAndIgnoreInvalidSamples():void
    {
        $sink=new InMemoryMonitorTelemetrySink();
        $rule=new RuleBlockMonitor(0.5,2,$sink,windowSize:3,maxBuckets:3);
        $latency=new LatencyMonitor(100,[0.95],2,1.5,$sink,maxBuckets:3);
        foreach ([['alpha','1.0.0'],['beta','1.0.0'],['alpha','2.0.0']] as [$g,$v]) {
            $p=self::scope($g,$v)+['edge'=>0,'rule'=>'age','latency_ms'=>10];
            $rule->onEvent('navigation.condition.pass',$p);
            $latency->onEvent('navigation.end',$p);
        }
        $rule->onEvent('navigation.condition.fail',self::scope('beta')+['edge'=>0,'rule'=>'age']);
        $rule->onEvent('navigation.condition.fail',self::scope('alpha')+['edge'=>0,'rule'=>'age']);
        self::assertCount(0,$sink->events());
        $rule->onEvent('navigation.condition.fail',self::scope('alpha')+['edge'=>0,'rule'=>'age']);
        self::assertSame('alpha',$sink->events()[0]['payload']['graph_code']);
        self::assertSame('1.0.0',$sink->events()[0]['payload']['graph_version']);
        $rule->onEvent('navigation.condition.fail',['flow_id'=>42,'edge'=>0,'rule'=>'age']);
        $rule->onEvent('navigation.condition.fail',self::scope('extra')+['edge'=>0,'rule'=>'age']);
        self::assertSame(3,$rule->diagnostics()['buckets']);
        self::assertSame(1,$rule->diagnostics()['dropped']);
        foreach ([-1,INF,NAN,'150'] as $value) {
            $latency->onEvent('navigation.end',self::scope('alpha')+['edge'=>0,'latency_ms'=>$value]);
        }
        self::assertCount(3,self::values($sink,'ek_monitor_latency_ms'));
        $latency->onEvent('navigation.end',self::scope('alpha')+['edge'=>0,'latency_ms'=>20]);
        $latency->onEvent('navigation.end',self::scope('alpha')+['edge'=>0,'latency_ms'=>30]);
        $samples=self::values($sink,'ek_monitor_latency_percentile_ms');
        self::assertSame(30.0,$samples[count($samples)-1]['value']);
    }

    public function testExpiryRatioUsesResolvedStaysAndNeverDuplicatesAbandonment():void
    {
        $sink=new InMemoryMonitorTelemetrySink();
        $monitor=new NodeDropMonitor(1,1,$sink,windowSize:4,maxBuckets:8,maxSessions:2);
        $a=self::scope('a');$b=self::scope('b');
        foreach ([$a,$b] as $scope) {
            $monitor->onEvent('runtime.session_started',$scope+['node'=>0,'session_id'=>'same','payload_type'=>'node']);
        }
        $monitor->onEvent('runtime.session_started',self::scope('c')+['node'=>0,'session_id'=>'other','payload_type'=>'node']);
        self::assertSame(2,$monitor->diagnostics()['tracked_sessions']);
        self::assertSame(1,$monitor->diagnostics()['dropped']);
        $monitor->onEvent('runtime.session_expired',$a+['node_id'=>0,'session_id'=>'same']);
        $monitor->onEvent('runtime.session_expired',$a+['node_id'=>0,'session_id'=>'same']);
        $monitor->onEvent('runtime.session_expired',$b+['node_id'=>99,'session_id'=>'same']); // not observed node
        $monitor->onEvent('navigation.session.updated',$b+['from_node'=>0,'to_node'=>-7,'terminal'=>true,'session_id'=>'same']);
        $rows=self::values($sink,'ek_monitor_node_expiry_ratio');
        self::assertSame(['a','b'],array_map(fn($r)=>$r['labels']['graph_code'],$rows));
        self::assertSame([1,0],array_column($rows,'value'));
        self::assertSame([],self::values($sink,'ek_session_abandoned_total'));
        self::assertSame(0,$monitor->diagnostics()['tracked_sessions']);
        self::assertStringNotContainsString('"session_id"',json_encode($sink->metrics(),JSON_THROW_ON_ERROR));
    }

    public function testCompletionRatioUsesDistinctObservedStartsAndBoundedResolvedCohort():void
    {
        $sink=new InMemoryMonitorTelemetrySink();$monitor=new ConversionDiveMonitor(2,0.7,1.0,2,$sink,maxSessions:2);
        $scope=self::scope('a');
        $monitor->onEvent('runtime.session_finished',$scope+['session_id'=>'unknown']);
        foreach (['one','one','two','three'] as $sid) {
            $monitor->onEvent('runtime.session_started',$scope+['session_id'=>$sid]);
        }
        self::assertSame(2,$monitor->diagnostics()['tracked_sessions']);
        self::assertSame(1,$monitor->diagnostics()['dropped']);
        $monitor->onEvent('runtime.session_expired',self::scope('b')+['session_id'=>'two']);
        $monitor->onEvent('runtime.session_finished',$scope+['session_id'=>'one']);
        $monitor->onEvent('runtime.session_finished',$scope+['session_id'=>'one']);
        $monitor->onEvent('runtime.session_expired',$scope+['session_id'=>'two']);
        $monitor->onEvent('runtime.session_expired',$scope+['session_id'=>'two']);
        $rows=self::values($sink,'ek_monitor_observed_completion_ratio');
        self::assertCount(1,$rows);self::assertSame(0.5,$rows[0]['value']);
        self::assertSame(0,$monitor->diagnostics()['tracked_sessions']);
        self::assertSame('EK:monitor.conversion.dive',$sink->events()[0]['name']);
    }

    public function testTemporalWindowsRejectRetrodatedSamplesAndExpireAtBoundary():void
    {
        $sink=new InMemoryMonitorTelemetrySink();
        $cycle=new CycleStormMonitor(2,60,$sink,maxSamples:2,maxBuckets:2);
        foreach ([0,10,-1,60,70] as $at) {
            $cycle->onEvent('navigation.cycle.detected',self::scope()+['timestamp'=>$at]);
        }
        self::assertSame([1,2,2,2],array_column(self::values($sink,'ek_monitor_cycle_window_count'),'value'));
        self::assertSame(1,$cycle->diagnostics()['dropped']);
        self::assertSame(3,count($sink->events()));
        $hot=new HotNodeMonitor(1,60,2,$sink);
        $hot->onEvent('runtime.session_started',self::scope()+['node'=>0,'timestamp'=>0]);
        $hot->onEvent('runtime.node_visited',self::scope()+['node'=>0,'timestamp'=>0]);
        $hot->onEvent('runtime.session_resumed',self::scope()+['node'=>0,'timestamp'=>0]);
        $hot->onEvent('navigation.session.updated',self::scope()+['to_node'=>0,'timestamp'=>60]);
        self::assertSame(1,$hot->visitCounts()[0]['visits']);
    }

    public function testCyclePatternStateIsScopedBoundedAndRemovedOnExpiry():void
    {
        $sink=new InMemoryMonitorTelemetrySink();
        $monitor=new CycleSuspicionMonitor(2,4,$sink,maxSessions:1);
        $p=self::scope('a')+['session_id'=>'same','session'=>['history'=>['nodes'=>[-7,0,-7,0]]]];
        $monitor->onEvent('navigation.session.updated',$p);
        $monitor->onEvent('navigation.session.updated',array_replace($p,['graph_code'=>'b']));
        self::assertSame([], $sink->events());
        self::assertSame(1,$monitor->diagnostics()['dropped']);
        $monitor->onEvent('navigation.session.updated',$p);
        self::assertCount(1,$sink->events());
        self::assertArrayNotHasKey('session_id',$sink->events()[0]['payload']);
        $monitor->onEvent('runtime.session_expired',$p);
        self::assertSame(0,$monitor->diagnostics()['tracked_sessions']);
        $limited=new CycleSuspicionMonitor(1,4,$sink,maxSessions:1,maxBuckets:1);
        $limited->onEvent('navigation.session.updated',$p);
        $limited->onEvent('runtime.session_expired',$p);
        $limited->onEvent('navigation.session.updated',array_replace($p,['graph_code'=>'b']));
        self::assertSame(1,$limited->diagnostics()['buckets']);
        self::assertSame(1,$limited->diagnostics()['dropped']);
    }

    public function testPressureUsesDeclaredCountNotPartialOrInterleavedEvaluation():void
    {
        $sink=new InMemoryMonitorTelemetrySink();
        $m=new RulePressureMonitor(1.5,2,$sink,windowSize:2);
        $p=self::scope()+['edge'=>0];
        $m->onEvent('navigation.conditions.start',$p+['conditions_total'=>2]);
        $m->onEvent('navigation.condition.fail',$p+['rule'=>'first']);
        $m->onEvent('navigation.conditions.start',$p+['conditions_total'=>4]);
        self::assertSame([2,3],array_column(self::values($sink,'ek_monitor_declared_conditions_per_edge'),'value'));
        self::assertSame(1,count($sink->events()));
        $m->onEvent('navigation.conditions.start',$p+['conditions_total'=>'99']);
        self::assertCount(2,self::values($sink,'ek_monitor_declared_conditions_per_edge'));
    }

    public function testFactoryRejectsInvalidConfigurationAtomicallyAndDoesNotDoubleInstall():void
    {
        $d=new FlowEventsDispatcher();$sink=new InMemoryMonitorTelemetrySink();
        $factory=new RuntimeMonitorFactory($d,['monitors'=>[
            'latency'=>['enabled'=>true],'hot_nodes'=>['enabled'=>'false'],
        ]]);
        try { $factory->registerMonitors($sink);self::fail('Invalid config accepted'); }
        catch (InvalidArgumentException) {}
        $d->dispatch('navigation.end',self::scope()+['latency_ms'=>50]);
        self::assertSame([],$sink->metrics());
        $factory=new RuntimeMonitorFactory($d,['monitors'=>['latency'=>['enabled'=>true,'max_buckets'=>1]]]);
        $factory->registerMonitors($sink);$factory->registerMonitors($sink);
        $d->dispatch('navigation.end',self::scope()+['latency_ms'=>50]);
        self::assertCount(1,self::values($sink,'ek_monitor_latency_ms'));
        try {
            (new RuntimeMonitorFactory($d,['monitors'=>['latency'=>['enabled'=>true]]]))->registerMonitors($sink);
            self::fail('Second configured monitor set accepted');
        } catch (InvalidArgumentException) {}
        $d->dispatch('navigation.end',self::scope()+['latency_ms'=>60]);
        self::assertCount(2,self::values($sink,'ek_monitor_latency_ms'));
    }

    public function testMonitorOutputCannotFeedCanonicalCountersOrRecursivelyNotifyAgents():void
    {
        $d=new FlowEventsDispatcher();$sink=new FlowEventsMonitorTelemetrySink($d);$monitor=new OperationalAuditRecorder();
        $d->addMonitor($monitor);
        $seen=0;$d->on('EK:monitor.metric',function(array $p)use(&$seen,$sink){
            ++$seen;$sink->recordMetric('ek_monitor_latency_ms',20,['graph_code'=>'g']);
        });
        $d->startCapture();
        $sink->recordMetric('ek_graph_node_visits_total',1,self::scope());
        $sink->recordMetric('ek_monitor_latency_ms',10,self::scope()+['session_id'=>'secret-session','trace_id'=>'secret','password'=>'secret']);
        $sink->emitEvent('EK:monitor.test',self::scope()+['message'=>'secret-message','context'=>['password'=>'secret']]);
        $rows=$d->stopCapture();
        self::assertSame(1,$seen);self::assertSame([],$monitor->events);
        self::assertSame(['EK:monitor.metric','EK:monitor.test'],array_column($rows,'event'));
        self::assertStringNotContainsString('secret',json_encode($rows,JSON_THROW_ON_ERROR));
        self::assertSame('g',$rows[0]['payload']['graph_code']);
    }

    public function testAllMonitorsInRealRuntimeArePassiveAndDoNotRepeatCanonicalCounters():void
    {
        $d=new FlowEventsDispatcher();$sink=new InMemoryMonitorTelemetrySink();$report=[];
        $d->onDeliveryFailure(function(array $p)use(&$report){$report[]=$p;});
        $d->addMonitor(new class implements RuntimeMonitorInterface {
            public function onEvent(string $eventName,array $payload):void {throw new RuntimeException('observer failed');}
            public function flush():void {}
        });
        $config=[];
        foreach (['latency','hot_nodes','condition_cost','cycle_suspicion','throughput','error_rate',
            'NodeDropAgent','RuleBlockAgent','ConversionDiveAgent','CycleStormAgent','PerformanceAgent','RulePressureAgent'] as $key) {
            $config[$key]=['enabled'=>true];
        }
        (new RuntimeMonitorFactory($d,['monitors'=>$config]))->registerMonitors($sink);
        $engine=self::runtime($d);$g=self::graph();
        $s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'private-session')->state;
        $end=$engine->choose($g,$s,0,'es',sessionId:'private-session',timestamp:1);
        self::assertSame(0,$end->state->currentNodeId);
        self::assertSame(-7,$s->currentNodeId);
        self::assertNotEmpty($report);
        $names=array_column($sink->metrics(),'name');
        foreach (['ek_monitor_node_heat_score','ek_monitor_rule_block_ratio','ek_monitor_declared_conditions_per_edge',
            'ek_monitor_latency_ms','ek_monitor_condition_duration_ms','ek_monitor_error_rate','ek_monitor_throughput_per_sec',
            'ek_monitor_node_expiry_ratio'] as $metric) {
            self::assertContains($metric,$names);
        }
        foreach ($names as $name) { self::assertStringStartsWith('ek_monitor_',$name); }
        self::assertStringNotContainsString('private-session',json_encode($sink->metrics(),JSON_THROW_ON_ERROR));
    }

    public function testHealthChecksAreIndependentAndDoNotExposeArbitraryData():void
    {
        $registry=new HealthCheckRegistry();$calls=0;
        $registry->register(new OperationalHealthProbe('fail',static fn()=>throw new RuntimeException('secret-exception')));
        $registry->register(new OperationalHealthProbe('later',function()use(&$calls){
            ++$calls;return HealthReport::healthy('forged-name',['graph_code'=>'g','password'=>'secret','message'=>'secret']);
        }));
        $registry->register(new SchedulerHealthCheck(),false);
        $registry->register(new SessionPersistenceHealthCheck(static fn()=> 'false'));
        self::assertTrue($registry->liveness()->healthy);
        self::assertSame(0,$calls);
        $report=$registry->readiness();
        self::assertSame(1,$calls);
        self::assertFalse($report->healthy);self::assertSame('unhealthy',$report->status);
        self::assertSame(4,$report->details['total_checks']);
        self::assertSame(2,$report->details['failed_checks']);
        self::assertSame(1,$report->details['skipped_checks']);
        self::assertSame(['fail','later','scheduler','session_persistence'],array_map(fn($r)=>$r->name,$report->checks));
        self::assertStringNotContainsString('secret',json_encode($report,JSON_THROW_ON_ERROR));
        self::assertContains('fail:check_exception',$report->reasons);
    }

    public function testRequiredMissingCheckAndEmptyReadinessAreNotVerifiedHealthy():void
    {
        $r=new HealthCheckRegistry();
        self::assertFalse($r->readiness()->healthy);
        self::assertSame('skipped',$r->readiness()->status);
        $r->register(new SchedulerHealthCheck());
        self::assertSame(['scheduler:check_not_configured'],$r->run()->reasons);
        $this->expectException(InvalidArgumentException::class);
        $r->register(new SchedulerHealthCheck());
    }

    public function testLoaderHealthChecksCanonicalIdentityWithoutLeakingExceptionMessage():void
    {
        $g=self::graph('alpha');
        $loader=new class($g) implements GraphLoaderInterface {
            public function __construct(private Graph $g) {}
            public function load(string|int $graphCode):Graph {return $this->g;}
        };
        self::assertFalse((new LoaderHealthCheck($loader,'beta'))->check()->healthy);
        $report=(new LoaderHealthCheck($loader,'alpha'))->check();
        self::assertTrue($report->healthy);
        self::assertSame('alpha',$report->details['graph_code']);
        self::assertSame(-7,$report->details['root_node_id']);
    }

    public function testBoundedInMemorySinkAndFlush():void
    {
        $sink=new InMemoryMonitorTelemetrySink(2);$monitor=new RuleBlockMonitor(0.5,1,$sink,windowSize:2,maxBuckets:1);
        for ($i=0;$i<10;++$i) { $monitor->onEvent('navigation.condition.fail',self::scope()+['edge'=>0,'rule'=>'x']); }
        self::assertCount(2,$sink->metrics());
        self::assertSame(1,$monitor->diagnostics()['buckets']);
        $monitor->flush();self::assertSame(['buckets'=>0,'tracked_sessions'=>0,'dropped'=>0],$monitor->diagnostics());
    }
}

final class OperationalAuditRecorder implements RuntimeMonitorInterface
{
    public array $events=[];
    public function onEvent(string $eventName,array $payload):void {$this->events[]=['event'=>$eventName,'payload'=>$payload];}
    public function flush():void {$this->events=[];}
}
final class OperationalFailingHook implements PayloadOutputHookInterface
{
    public function apply(Graph $g,SessionState $s,string $lang,array $p):array
    {
        if ($s->currentNodeId===0) {throw new RuntimeException('hook failed');}
        return $p;
    }
}
final class OperationalHealthProbe implements HealthCheckInterface
{
    public function __construct(private string $name,private Closure $probe) {}
    public function name():string {return $this->name;}
    public function check():HealthReport {return ($this->probe)();}
}
