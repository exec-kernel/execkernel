<?php
declare(strict_types=1);

use ExecKernel\Observability\{HealthCheckInterface,HealthCheckRegistry,HealthReport,LoaderHealthCheck,SchedulerHealthCheck,SessionPersistenceHealthCheck};
use ExecKernel\Domain\Graph\{Graph,GraphLoaderInterface};
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\Domain\Session\{SessionState,Context,History};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OperationalReadinessAuditTest extends TestCase
{
    public static function contradictoryReports():iterable {
        yield 'healthy but unavailable'=>[HealthReport::healthy('x',['status'=>'unavailable'])];
        yield 'healthy but failed reason'=>[new HealthReport('x',true,['check_failed'])];
        yield 'skipped but active'=>[new HealthReport('x',true,[],['status'=>'active'],status:'skipped')];
        yield 'healthy parent hides failure'=>[new HealthReport('x',true,checks:[HealthReport::unhealthy('child',['check_failed'])])];
        yield 'healthy parent only skipped'=>[new HealthReport('x',true,checks:[HealthReport::skipped('child')])];
        yield 'non-report child'=>[new HealthReport('x',true,checks:['invalid'])];
        yield 'unhealthy but available'=>[HealthReport::unhealthy('x',['check_failed'],['status'=>'available'])];
        yield 'aggregate count contradiction'=>[new HealthReport('x',true,details:['total_checks'=>0],checks:[HealthReport::healthy('child')])];
    }
    #[DataProvider('contradictoryReports')]
    public function testContradictoryProbeIsNotReadinessEvidence(HealthReport $bad):void {
        $registry=new HealthCheckRegistry();
        $registry->register(new ReadinessAuditProbe('bad',fn()=>$bad),false);
        $registry->register(new ReadinessAuditProbe('valid',fn()=>HealthReport::healthy('valid')));
        $report=$registry->readiness();
        self::assertFalse($report->healthy);
        self::assertSame('unhealthy',$report->status);
        self::assertSame(['bad:check_invalid_response'],$report->reasons);
        self::assertSame(1,$report->details['passed_checks']);
        self::assertSame(1,$report->details['failed_checks']);
    }

    public function testNestedAggregatesRemainValidButDoNotLeakPluginDetails():void {
        $valid=HealthReport::aggregate('plugin',[
            HealthReport::healthy('internal',['password'=>'synthetic-secret']),
            HealthReport::skipped('optional'),
        ]);
        $registry=new HealthCheckRegistry();
        $registry->register(new ReadinessAuditProbe('group',fn()=>$valid));
        $r=$registry->readiness();
        self::assertTrue($r->healthy);
        self::assertSame(1,$r->details['passed_checks']);
        self::assertStringNotContainsString('synthetic-secret',json_encode($r,JSON_THROW_ON_ERROR));
        self::assertSame([],$r->checks[0]->checks);
    }

    public function testReportDepthAndChildBudgetAreBounded():void {
        $deep=HealthReport::healthy('leaf');
        for($i=0;$i<10;++$i)$deep=HealthReport::aggregate('group',[$deep]);
        $wide=HealthReport::aggregate('group',array_fill(0,129,HealthReport::healthy('leaf')));
        foreach([$deep,$wide] as $bad) {
            $registry=new HealthCheckRegistry();
            $registry->register(new ReadinessAuditProbe('bounded',fn()=>$bad));
            $r=$registry->run();
            self::assertFalse($r->healthy);
            self::assertSame(['bounded:check_invalid_response'],$r->reasons);
        }
    }

    public function testHealthDetailsDoNotAcceptNegativeOperationalCountsOrDurations():void {
        $registry=new HealthCheckRegistry();
        $registry->register(new ReadinessAuditProbe('custom',fn()=>HealthReport::healthy('x',[
            'node_count'=>-1,'duration_ms'=>-0.1,'latency_ms'=>INF,'graph_id'=>-7,'graph_code'=>'demo',
            'state'=>['session'=>['context'=>['token'=>'synthetic-secret']]],
        ])));
        $report=$registry->readiness();
        self::assertTrue($report->healthy);
        self::assertSame(['graph_id'=>-7,'graph_code'=>'demo'],$report->checks[0]->details);
        self::assertStringNotContainsString('synthetic-secret',json_encode($report,JSON_THROW_ON_ERROR));
    }

    public function testActualLocalDependenciesRecoverWithoutTouchingExistingSession():void {
        $dir=sys_get_temp_dir().'/ek-health-audit-'.bin2hex(random_bytes(8));
        $store=new FilesystemSessionStore($dir);
        $s=new SessionState('ops-health',-1,new Context(['v'=>1.0]),new History([],[-1]),1,1,1,flowId:0);
        $store->save('existing',$s);
        $file=$dir.'/'.hash('sha256','existing').'.json';
        $original=file_get_contents($file);
        $graph=(new ArrayGraphLoader(['graph_code'=>'ops-health','graph_id'=>0,'root_node_id'=>-1,
            'nodes'=>[['id'=>-1],['id'=>0,'is_terminal'=>true]],'edges'=>[['id'=>0,'from'=>-1,'to'=>0]]]))->load('ops-health');
        $loader=new class($graph) implements GraphLoaderInterface {
            public bool $available=true;
            public function __construct(private Graph $graph){}
            public function load(string|int $id):Graph {
                if(!$this->available)throw new RuntimeException('synthetic-secret');
                return $this->graph;
            }
        };
        $registry=new HealthCheckRegistry();
        $registry->register(new LoaderHealthCheck($loader,'ops-health'));
        $registry->register(new SessionPersistenceHealthCheck(fn()=> $store->load('existing')?->toArray()===$s->toArray()));
        $registry->register(new SchedulerHealthCheck(),false);
        try {
            self::assertTrue($registry->readiness()->healthy);
            $loader->available=false;file_put_contents($file,'{');
            self::assertTrue($registry->liveness()->healthy);
            $r=$registry->readiness();
            self::assertFalse($r->healthy);
            self::assertSame(2,$r->details['failed_checks']);
            self::assertSame(1,$r->details['skipped_checks']);
            self::assertStringNotContainsString('synthetic-secret',json_encode($r,JSON_THROW_ON_ERROR));
            self::assertSame('{',file_get_contents($file));
            $loader->available=true;file_put_contents($file,$original);
            self::assertTrue($registry->readiness()->healthy);
            self::assertSame($original,file_get_contents($file));
        } finally {unlink($file);rmdir($dir);}
    }
}
final class ReadinessAuditProbe implements HealthCheckInterface {
    public function __construct(private string $id,private \Closure $probe){}
    public function name():string{return $this->id;}
    public function check():HealthReport{return ($this->probe)();}
}
