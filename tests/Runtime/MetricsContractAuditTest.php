<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;
use ExecKernel\Observability\MetricsAdapterInterface;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use ExecKernel\Observability\RuntimeMetricNames as M;
use ExecKernel\Observability\RuntimeMetricsListener;
use PHPUnit\Framework\TestCase;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;

final class MetricsContractAuditTest extends TestCase
{
    private static function payload(string $code='metrics-audit',?int $id=null,string $version='1.0.0',array $rules=[]):array
    {
        $p=[
            'graph_code'=>$code,'graph_version'=>$version,'root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>array_map(fn($r)=>['edge_id'=>0]+$r,$rules),
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
        ];
        if ($id!==null) { $p['graph_id']=$id; }
        return $p;
    }

    private static function graph(string $code='metrics-audit',?int $id=null,string $version='1.0.0',array $rules=[]):Graph
    {
        return (new ArrayGraphLoader(self::payload($code,$id,$version,$rules)))->load($code);
    }

    private static function engine(MetricsAdapterInterface $collector,?FlowEventsDispatcher $d=null,?PluginRegistry $plugins=null,int $ttl=100):ExecKernel
    {
        $clock=FixedTimeProvider::fromTimestamp(0);
        if ($d===null) {
            return (new ExecKernelFactory())->build(metricsCollector:$collector,timeProvider:$clock,
                sessionTtlSeconds:$ttl,pluginRegistry:$plugins);
        }
        $eval=new \ExecKernel\Domain\Engine\ConditionEvaluator([],$d,$clock,sessionTtlSeconds:$ttl,metricsCollector:$collector);
        $nav=new \ExecKernel\Domain\Engine\Navigator($eval,new \ExecKernel\Domain\Engine\CycleBreaker($d,metricsCollector:$collector),$d,metricsCollector:$collector);
        return new ExecKernel($nav,new \ExecKernel\Domain\Engine\PayloadBuilder(),$d,
            pluginRegistry:$plugins,metricsCollector:$collector,timeProvider:$clock);
    }

    private static function labels(string $code='metrics-audit',string $version='1.0.0',array $extra=[]):array
    {
        return ['graph_code'=>$code,'graph_version'=>$version]+$extra;
    }

    public function testCanonicalProjectionCountsOnePublishedOperationWithNoNumericId():void
    {
        $c=new MetricAuditCollector();$d=new FlowEventsDispatcher();
        $listener=new RuntimeMetricsListener($c);
        $listener->subscribe($d);
        $engine=self::engine($c,$d);
        (new RuntimeMetricsListener($c))->subscribe($d);
        $g=self::graph(rules:[['rule'=>'session_age','params'=>['min'=>0]]]);
        $start=$engine->start($g,'es',sessionId:'secret-session',deferEvents:true);
        self::assertSame([],$c->calls);
        self::assertTrue($start->eventBatch->publish());
        self::assertSame(1,$c->counter(M::SESSION_STARTED,self::labels(extra:['lang'=>'es'])));
        self::assertSame(1,$c->counter(M::NODE_VISITS,self::labels(extra:['node_id'=>-7])));
        $before=$c->calls;
        $candidate=$engine->choose($g,$start->state,0,'es',sessionId:'secret-session',timestamp:12,deferEvents:true);
        self::assertSame($before,$c->calls);
        $candidate->eventBatch->discard();
        self::assertSame($before,$c->calls);
        $end=$engine->choose($g,$start->state,0,'es',sessionId:'secret-session',timestamp:12,deferEvents:true);
        self::assertTrue($end->eventBatch->publish());
        self::assertFalse($end->eventBatch->publish());
        foreach ([M::NAVIGATION_ATTEMPTS,M::NAVIGATION_SUCCESS,M::TRANSITION_COUNT] as $metric) {
            self::assertSame(1,$c->counter($metric,self::labels(extra:['node_id'=>-7,'edge_id'=>0])));
        }
        self::assertSame(1,$c->counter(M::EDGE_USAGE,self::labels(extra:['edge_id'=>0,'from_node'=>-7,'to_node'=>0])));
        self::assertSame(1,$c->counter(M::NODE_VISITS,self::labels(extra:['node_id'=>0])));
        self::assertSame(1,$c->counter(M::RULE_EVALUATIONS,self::labels(extra:['edge_id'=>0,'rule_type'=>'session_age'])));
        self::assertSame(1,$c->counter(M::TIME_RULE_EVALUATIONS,self::labels(extra:['rule'=>'session_age','edge_id'=>0])));
        self::assertSame(1,$c->counter(M::TERMINAL_REACHED,self::labels(extra:['node_id'=>0])));
        self::assertSame(1,$c->counter(M::SESSION_COMPLETED,self::labels(extra:['terminal_node_id'=>0])));
        self::assertSame([12.0],$c->histogram(M::SESSION_DURATION_SECONDS,self::labels()));
        self::assertSame(0.0,$c->gauge(M::SESSION_ACTIVE,self::labels()));
        $engine->resume($g,$end->state,'es',sessionId:'secret-session',timestamp:12);
        self::assertSame(1,$c->counter(M::SESSION_RESTORED,self::labels(extra:['lang'=>'es'])));
        self::assertSame(1,$c->counter(M::NODE_VISITS,self::labels(extra:['node_id'=>0])));
        self::assertSame(1,$c->counter(M::SESSION_COMPLETED,self::labels(extra:['terminal_node_id'=>0])));
        self::assertSame(0.0,$c->gauge(M::SESSION_ACTIVE,self::labels()));
        self::assertStringNotContainsString('secret-session',json_encode($c->calls,JSON_THROW_ON_ERROR));
    }

    public function testSharedCollectorKeepsGraphIdentityAndTracksDistinctSessionsAcrossDispatchers():void
    {
        $c=new MetricAuditCollector();
        $a=self::engine($c);$b=self::engine($c);
        $ga=self::graph('alpha',42);$gb=self::graph('beta',42);
        $sa=$a->start($ga,'es',sessionId:'same')->state;
        $b->start($gb,'es',sessionId:'same');
        $b->start($ga,'es',sessionId:'other');
        $b->resume($ga,$sa,'es',sessionId:'same');
        self::assertSame(2.0,$c->gauge(M::SESSION_ACTIVE,self::labels('alpha')));
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels('beta')));
        self::assertSame(2,$c->counter(M::SESSION_STARTED,self::labels('alpha',extra:['lang'=>'es'])));
        self::assertSame(1,$c->counter(M::SESSION_STARTED,self::labels('beta',extra:['lang'=>'es'])));
        self::assertSame(2,$c->counter(M::NODE_VISITS,self::labels('alpha',extra:['node_id'=>-7])));
        $a->choose($ga,$sa,0,'es',sessionId:'same',timestamp:1);
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels('alpha')));
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels('beta')));
    }

    public function testExpiredObservationsAreNotDurableAbandonmentAndDoNotDoubleDecrement():void
    {
        $c=new MetricAuditCollector();$engine=self::engine($c,ttl:10);
        $g=self::graph();
        $s=$engine->start($g,'es',sessionId:'expired')->state;
        $engine->start($g,'es',sessionId:'active',timestamp:9);
        for ($i=0;$i<2;++$i) {
            try { $engine->resume($g,$s,'es',sessionId:'expired',timestamp:10);self::fail('Expected expiry'); }
            catch (ExecKernelException $e) { self::assertSame('EK-TIME-002',$e->ekCode); }
        }
        self::assertSame(2,$c->counter(M::SESSION_EXPIRATION_OBSERVED,self::labels(extra:['reason'=>'ttl'])));
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels()));
        self::assertSame(0,$c->counter(M::SESSION_COMPLETED,self::labels(extra:['terminal_node_id'=>0])));
        self::assertSame(0,$c->counter('ek_session_abandoned_total',self::labels()));
    }

    public function testFailedPresentationAndBlockedConditionDoNotCountSuccessfulNavigation():void
    {
        $c=new MetricAuditCollector();$r=new PluginRegistry();$r->addOutputHook(MetricAuditFailingHook::class);
        $engine=self::engine($c,plugins:$r);
        $g=self::graph(rules:[['rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]]);
        $s=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s')->state;
        try { $engine->choose($g,$s,0,'es',sessionId:'s');self::fail('Expected hook failure'); }
        catch (RuntimeException $e) { self::assertSame('hook failure',$e->getMessage()); }
        try { $engine->choose($g,$s,0,'es',new Context(['age'=>16]),sessionId:'s');self::fail('Expected rejection'); }
        catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-002',$e->ekCode); }
        $edge=self::labels(extra:['node_id'=>-7,'edge_id'=>0]);
        self::assertSame(2,$c->counter(M::NAVIGATION_ATTEMPTS,$edge));
        self::assertSame(0,$c->counter(M::NAVIGATION_SUCCESS,$edge));
        self::assertSame(0,$c->counter(M::TRANSITION_COUNT,$edge));
        self::assertSame(1,$c->counter(M::NAVIGATION_BLOCKED,$edge));
        self::assertSame(2,$c->counter(M::RULE_EVALUATIONS,self::labels(extra:['edge_id'=>0,'rule_type'=>'context_value'])));
        self::assertSame(1,$c->counter(M::RULE_BLOCKS,self::labels(extra:['edge_id'=>0,'rule_type'=>'context_value'])));
        self::assertCount(2,$c->histogram(M::CONDITION_EVAL_TIME,self::labels(extra:['edge_id'=>0,'rule_type'=>'context_value'])));
        self::assertSame(0,$c->counter(M::NODE_VISITS,self::labels(extra:['node_id'=>0])));
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels()));
    }

    public function testSeriesAndSessionTrackingAreBoundedAndNoPrivateLabelsAreExported():void
    {
        $d=new FlowEventsDispatcher();$c=new MetricAuditCollector();
        $listener=new RuntimeMetricsListener($c,maxSeriesPerMetric:2,maxTrackedSessions:2);
        $listener->subscribe($d);
        foreach (['a','b','c','d'] as $code) {
            $d->dispatch('runtime.session_started',['graph_code'=>$code,'graph_version'=>'1.0.0','node'=>0,
                'lang'=>'es','session_id'=>'secret-session-'.$code,'operation_id'=>'secret-operation','payload_type'=>'node']);
        }
        self::assertSame(2,$listener->trackedSessions());
        self::assertSame(2,$listener->untrackedSessions());
        self::assertGreaterThan(0,$listener->droppedSeries());
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels('a')));
        self::assertSame(1.0,$c->gauge(M::SESSION_ACTIVE,self::labels('b')));
        self::assertSame(0,$c->counter(M::SESSION_STARTED,self::labels('c',extra:['lang'=>'es'])));
        $d->dispatch('runtime.session_started',['graph_code'=>'a','graph_version'=>'1.0.0','node'=>0,
            'lang'=>'es','session_id'=>'secret-session-a','payload_type'=>'node']);
        self::assertSame(2,$c->counter(M::SESSION_STARTED,self::labels('a',extra:['lang'=>'es'])));
        self::assertSame(2,$listener->trackedSessions());
        self::assertStringNotContainsString('secret-',json_encode($c->calls,JSON_THROW_ON_ERROR));
        $d->dispatch('runtime.session_finished',['graph_code'=>'a','graph_version'=>'1.0.0','node'=>0,'session_id'=>'secret-session-a']);
        self::assertSame(1,$listener->trackedSessions());
        self::assertSame(0.0,$c->gauge(M::SESSION_ACTIVE,self::labels('a')));
    }

    public function testLoaderAndExternalSchedulerUseSourceMeasurementsAndBoundedDimensions():void
    {
        $d=new FlowEventsDispatcher();$c=new MetricAuditCollector();
        (new RuntimeMetricsListener($c))->subscribe($d);
        $g=(new ArrayGraphLoader(self::payload(),$d))->load('metrics-audit');
        (new DslGraphLoader(dispatcher:$d))->load((new FlowDslExporter())->export($g));
        foreach ([ArrayGraphLoader::class,DslGraphLoader::class] as $loader) {
            $labels=self::labels(extra:['loader'=>$loader]);
            self::assertSame(2,$c->counter(M::LOADER_NODES_TOTAL,$labels));
            self::assertSame(1,$c->counter(M::LOADER_EDGES_TOTAL,$labels));
            self::assertCount(1,$c->histogram(M::LOADER_LATENCY_SECONDS,$labels));
            self::assertGreaterThanOrEqual(0,$c->histogram(M::LOADER_LATENCY_SECONDS,$labels)[0]);
        }
        $p=new SchedulerDispatcher($d);
        $p->publishTemporalEvent(SchedulerEvent::cronTriggerFired('one','1970-01-01T00:00:00Z','worker',
            'secret-trigger','1970-01-01T00:00:00Z','metrics-audit'));
        $labels=self::labels(version:'',extra:['scheduler_instance_id'=>'worker']);
        self::assertSame(1,$c->counter(M::SCHEDULER_TICK,$labels));
        self::assertStringNotContainsString('secret-trigger',json_encode($c->calls,JSON_THROW_ON_ERROR));
    }

    public function testRealPrometheusRegistryRecordsAmountsLabelsHistogramsAndGauge():void
    {
        $registry=new CollectorRegistry(new InMemory(),false);
        $adapter=new PrometheusMetricsAdapter($registry,maxSeriesPerMetric:2);
        $adapter->incrementCounter('audit_count_total',['z'=>'z','a'=>'a'],3);
        $adapter->incrementCounter('audit_count_total',['a'=>'a','z'=>'z'],4);
        $adapter->incrementCounter('audit_count_total',['a'=>'b','z'=>'z'],2);
        $adapter->incrementCounter('audit_count_total',['a'=>'c','z'=>'z'],9);
        $adapter->observeHistogram('audit_latency_seconds',0.25,['graph_code'=>'a']);
        $adapter->setGauge('audit_active',2.0,['graph_code'=>'a']);
        $samples=[];
        foreach ($registry->getMetricFamilySamples() as $family) {
            foreach ($family->getSamples() as $sample) {
                $samples[$sample->getName()][]=['labels'=>$sample->getLabelValues(),'value'=>(float)$sample->getValue()];
            }
        }
        self::assertCount(2,$samples['audit_count_total']);
        $values=array_column($samples['audit_count_total'],'value');sort($values);
        self::assertSame([2.0,7.0],$values);
        self::assertSame(['a','z'],$samples['audit_count_total'][0]['labels']);
        self::assertSame(1,$adapter->droppedSeries());
        self::assertSame(0.25,$samples['audit_latency_seconds_sum'][0]['value']);
        self::assertSame(1.0,$samples['audit_latency_seconds_count'][0]['value']);
        self::assertSame(2.0,$samples['audit_active'][0]['value']);
    }

    public function testThrowingCollectorDoesNotAffectRuntimeOrOriginalRejection():void
    {
        $collector=new class implements MetricsAdapterInterface {
            public function incrementCounter(string $name,array $labels=[],int $amount=1):void {throw new RuntimeException('sink failed');}
            public function observeHistogram(string $name,float $value,array $labels=[]):void {throw new RuntimeException('sink failed');}
            public function setGauge(string $name,float $value,array $labels=[]):void {throw new RuntimeException('sink failed');}
        };
        $engine=self::engine($collector);$g=self::graph();
        $s=$engine->start($g,'es',sessionId:'s')->state;
        try { $engine->choose($g,$s,999,'es',sessionId:'s');self::fail('Expected bad edge'); }
        catch (ExecKernelException $e) { self::assertSame('EK-SEC-NAV-001',$e->ekCode); }
        self::assertSame(0,$engine->choose($g,$s,0,'es',sessionId:'s')->state->currentNodeId);
    }
}

final class MetricAuditCollector implements MetricsAdapterInterface
{
    public array $calls=[];
    private array $counters=[];
    private array $histograms=[];
    private array $gauges=[];
    private function key(string $name,array $labels):string { ksort($labels);return $name.'|'.json_encode($labels,JSON_THROW_ON_ERROR); }
    public function incrementCounter(string $name,array $labels=[],int $amount=1):void {
        $this->calls[]=['name'=>$name,'labels'=>$labels,'value'=>$amount];$k=$this->key($name,$labels);$this->counters[$k]=($this->counters[$k]??0)+$amount;
    }
    public function observeHistogram(string $name,float $value,array $labels=[]):void {
        $this->calls[]=['name'=>$name,'labels'=>$labels,'value'=>$value];$this->histograms[$this->key($name,$labels)][]=$value;
    }
    public function setGauge(string $name,float $value,array $labels=[]):void {
        $this->calls[]=['name'=>$name,'labels'=>$labels,'value'=>$value];$this->gauges[$this->key($name,$labels)]=$value;
    }
    public function counter(string $n,array $l):int {return $this->counters[$this->key($n,$l)]??0;}
    public function histogram(string $n,array $l):array {return $this->histograms[$this->key($n,$l)]??[];}
    public function gauge(string $n,array $l):?float {return $this->gauges[$this->key($n,$l)]??null;}
}
final class MetricAuditFailingHook implements PayloadOutputHookInterface
{
    public function apply(Graph $g,SessionState $s,string $lang,array $p):array {
        if ($s->currentNodeId===0) {throw new RuntimeException('hook failure');}
        return $p;
    }
}
