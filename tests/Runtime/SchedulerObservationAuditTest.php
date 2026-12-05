<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchedulerObservationAuditTest extends TestCase
{
    private const OBSERVATION = 'runtime.temporal.rule_evaluated';
    private const FIRST = 1761438600; // 2025-10-26T00:30:00Z (Madrid 02:30 CEST)
    private const SECOND = self::FIRST+3600;

    private static function graph(array $conditions): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'scheduler-audit','graph_version'=>'1.0.0','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>array_map(fn($c)=>['edge_id'=>0]+$c,$conditions),
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
        ]))->load('scheduler-audit');
    }

    private static function runtime(?SessionExpirationPolicy $policy=null,?PluginRegistry $plugins=null): array
    {
        $dispatcher=new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(self::FIRST);
        $evaluator=new ConditionEvaluator([],$dispatcher,$clock,new DateTimeEvaluator('Europe/Madrid'),
            sessionExpirationPolicy:$policy ?? new SessionExpirationPolicy());
        $navigator=new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher);
        $engine=new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,pluginRegistry:$plugins,timeProvider:$clock);
        return [$engine,$dispatcher,$evaluator];
    }

    private static function rejected(callable $f,string $class,?string $code=null): Throwable
    {
        try { $f(); } catch (Throwable $e) {
            self::assertInstanceOf($class,$e);
            if ($code!==null) {
                self::assertSame($code,$e->ekCode);
            }
            return $e;
        }
        self::fail('Expected rejection: '.$class);
    }

    private static function observations(array $rows): array
    {
        return array_column(array_values(array_filter($rows,fn($r)=>$r['event']===self::OBSERVATION)),'payload');
    }

    private static function assertNoScheduler(array $rows): void
    {
        self::assertSame([],array_values(array_filter($rows,static fn($row)=>
            str_starts_with($row['event'],'SCHED.') || $row['event']==='cron_trigger_fired')));
    }

    private static function windowRules(): array
    {
        return [
            ['rule'=>'time_window','params'=>['start_date'=>'2025-10-26','end_date'=>'2025-10-26',
                'start_time'=>'02:30','end_time'=>'02:30','window_id'=>'fold']],
            ['rule'=>'time_window','params'=>['start_time'=>'02:00','end_time'=>'02:59','window_id'=>'fold']],
            ['rule'=>'cron','params'=>['expression'=>'30 2 * * *']],
        ];
    }

    public function testRepeatedRulesSessionsAndOperationsHaveDistinctObservationIdentities(): void
    {
        [$engine,$d]=self::runtime();
        $g=self::graph(self::windowRules());
        $a=$engine->start($g,'es',sessionId:'a')->state;
        $b=$engine->start($g,'es',sessionId:'b')->state;
        $d->startCapture();
        foreach ([[$a,'a','op1'],[$b,'b','op1'],[$a,'a','op2']] as [$s,$sid,$op]) {
            $engine->choose($g,$s,0,'es',sessionId:$sid,timestamp:self::FIRST,operationId:$op);
        }
        $rows=$d->stopCapture();
        self::assertNoScheduler($rows);
        $p=self::observations($rows);
        self::assertCount(9,$p);
        self::assertCount(9,array_unique(array_column($p,'runtime_event_id')));
        self::assertSame([0,1,2,0,1,2,0,1,2],array_column($p,'rule_index'));
        self::assertSame(['a','a','a','b','b','b','a','a','a'],array_column($p,'session_id'));
        self::assertSame(['op1','op1','op1','op1','op1','op1','op2','op2','op2'],array_column($p,'operation_id'));
        foreach ($p as $item) {
            self::assertSame('scheduler-audit',$item['graph_code']);
            self::assertSame('1.0.0',$item['graph_version']);
            self::assertSame(0,$item['edge_id']);
            self::assertSame(-7,$item['node_id']);
            self::assertTrue($item['allowed']);
            self::assertSame('diagnostic',$item['event_phase']);
            self::assertSame('candidate',$item['context_scope']);
            self::assertSame('2025-10-26T00:30:00Z',$item['occurred_at']);
            self::assertSame('2025-10-26T02:30:00+02:00',$item['local_time']);
            self::assertSame('Europe/Madrid',$item['evaluation_timezone']);
            self::assertArrayNotHasKey('scheduler_instance_id',$item);
        }
        self::assertSame(-7,$a->currentNodeId);
        self::assertSame(-7,$b->currentNodeId);
    }

    public function testDstRepeatedMinuteIsTwoObservationsNotOpeningEvents(): void
    {
        [$engine,$d]=self::runtime();
        $g=self::graph(self::windowRules());
        $s=$engine->start($g,'es',sessionId:'s')->state;
        $d->startCapture();
        $engine->choose($g,$s,0,'es',sessionId:'s',timestamp:self::FIRST);
        $engine->choose($g,$s,0,'es',sessionId:'s',timestamp:self::SECOND);
        $rows=$d->stopCapture();
        self::assertNoScheduler($rows);
        $p=self::observations($rows);
        self::assertCount(6,$p);
        self::assertSame(['2025-10-26T02:30:00+02:00','2025-10-26T02:30:00+01:00'],array_column([$p[0],$p[3]],'local_time'));
        self::assertSame(['2025-10-26T00:30:00Z','2025-10-26T01:30:00Z'],array_column([$p[0],$p[3]],'occurred_at'));
        self::assertSame('02:30',$p[0]['params']['start_time']);
        self::assertArrayNotHasKey('from',$p[0]); // no invented absolute boundary
        self::assertNotSame($p[0]['runtime_event_id'],$p[3]['runtime_event_id']);
    }

    public static function temporalFamilies(): iterable
    {
        yield ['date_equals',['value'=>'2025-10-26']];
        yield ['date_before',['value'=>'2025-10-26']];
        yield ['date_after',['value'=>'2025-10-26']];
        yield ['absolute',['equals'=>'2025-10-26']];
        yield ['date_range',['start_date'=>'2025-10-26','end_date'=>'2025-10-26']];
        yield ['time_range',['start_time'=>'22:00','end_time'=>'06:00']];
        yield ['weekday',['weekdays'=>['sunday']]];
        yield ['session_age',['min'=>0,'max'=>0]];
        yield ['time_window',['min_session_age'=>0,'max_session_age'=>0]];
        yield ['time',['source'=>'now','operator'=>'between','target'=>[self::FIRST,self::FIRST]]];
        yield ['cron',['expression'=>'30 2 * * *']];
    }

    #[DataProvider('temporalFamilies')]
    public function testAllTemporalFamiliesProduceObservationOnlyOnEvaluation(string $rule,array $params): void
    {
        [$engine,$d,$evaluator]=self::runtime();
        $g=self::graph([['rule'=>$rule,'params'=>$params]]);
        $d->startCapture();
        $s=$engine->start($g,'es',sessionId:'s')->state;
        $view=$engine->getPayload($g,$s,'es');
        $engine->resume($g,$s,'es',sessionId:'s');
        self::assertTrue($view['edges'][0]['enabled']);
        $rows=$d->stopCapture();
        self::assertSame([],self::observations($rows));
        self::assertNoScheduler($rows);
        $d->startCapture();
        self::assertTrue($evaluator->evaluateEdge($g,$g->edgesById[0],$s,'s',self::FIRST)->allowed);
        $rows=$d->stopCapture();
        $p=self::observations($rows);
        self::assertCount(1,$p);
        self::assertSame($rule,$p[0]['rule']);
        self::assertSame('evaluate',$p[0]['operation_kind']);
        self::assertSame(0,$p[0]['rule_index']);
        self::assertTrue($p[0]['allowed']);
        self::assertNoScheduler($rows);
    }

    public function testBlockedPredicateAndShortCircuitObserveOnlyRulesActuallyEvaluated(): void
    {
        [$engine,$d]=self::runtime();
        $g=self::graph([
            ['rule'=>'time_range','params'=>['start_time'=>'00:00','end_time'=>'23:59']],
            ['rule'=>'time_window','params'=>['start_time'=>'03:00','end_time'=>'03:59']],
            ['rule'=>'cron','params'=>['expression'=>'30 2 * * *']],
        ]);
        $state=$engine->start($g,'es')->state;
        $before=$state->toArray();
        $d->startCapture();
        self::rejected(fn()=> $engine->choose($g,$state,0,'es',sessionId:'s',deferEvents:true),ExecKernelException::class,'EK-SEC-NAV-002');
        $rows=$d->stopCapture();
        $p=self::observations($rows);
        self::assertSame([0,1],array_column($p,'rule_index'));
        self::assertSame([true,false],array_column($p,'allowed'));
        self::assertSame('EK-TIME-001',$p[1]['ek_code']);
        self::assertNotContains('navigation.session.updated',array_column($rows,'event'));
        self::assertNoScheduler($rows);
        self::assertSame($before,$state->toArray());
    }

    public function testDeferredObservationBatchAndFailedPresentationKeepCausalBoundary(): void
    {
        [$engine,$d]=self::runtime();
        $g=self::graph(self::windowRules());
        $s=$engine->start($g,'es')->state;
        $d->startCapture();
        $end=$engine->choose($g,$s,0,'es',sessionId:'s',deferEvents:true);
        self::assertSame([],$d->stopCapture());
        $d->startCapture();
        self::assertTrue($end->eventBatch->publish());
        self::assertFalse($end->eventBatch->publish());
        $rows=$d->stopCapture();
        self::assertCount(3,self::observations($rows));
        self::assertContains('terminal.reached',array_column($rows,'event'));
        self::assertNoScheduler($rows);
        $discard=$engine->choose($g,$s,0,'es',sessionId:'s',deferEvents:true);
        $d->startCapture();
        self::assertTrue($discard->eventBatch->discard());
        self::assertFalse($discard->eventBatch->publish());
        self::assertSame([],$d->stopCapture());

        $registry=new PluginRegistry();
        $registry->addOutputHook(SchedulerAuditFailingHook::class);
        [$other,$d2]=self::runtime(plugins:$registry);
        $s=$other->start($g,'es')->state;
        $d2->startCapture();
        self::rejected(fn()=> $other->choose($g,$s,0,'es',sessionId:'s'),RuntimeException::class);
        $rows=$d2->stopCapture();
        self::assertCount(3,self::observations($rows));
        self::assertNotContains('terminal.reached',array_column($rows,'event'));
        self::assertNotContains('navigation.session.updated',array_column($rows,'event'));
        self::assertNoScheduler($rows);
    }

    public function testExpiryDetectionIsOneObservationPerRejectedOperationNotPersistentExpiry(): void
    {
        [$engine,$d,$evaluator]=self::runtime(new SessionExpirationPolicy(ttl:10));
        $g=self::graph(self::windowRules());
        $a=$engine->start($g,'es',sessionId:'a')->state;
        $b=$engine->start($g,'es',sessionId:'b')->state;
        $before=$a->toArray();
        $d->startCapture();
        self::assertFalse($engine->getPayload($g,$a,'es',timestamp:self::FIRST+10)['edges'][0]['enabled']);
        $rows=$d->stopCapture();
        self::assertSame(['payload.build'],array_column($rows,'event'));
        $d->startCapture();
        foreach ([[$a,'a'],[$b,'b'],[$a,'a']] as [$state,$sid]) {
            self::rejected(fn()=> $engine->resume($g,$state,'es',sessionId:$sid,timestamp:self::FIRST+10),ExecKernelException::class,'EK-TIME-002');
        }
        self::rejected(fn()=> $evaluator->assertSessionIsActive($a,'a',self::FIRST+10),ExecKernelException::class,'EK-TIME-002');
        $rows=$d->stopCapture();
        self::assertNoScheduler($rows);
        self::assertSame([],self::observations($rows));
        $p=array_column(array_values(array_filter($rows,fn($r)=>$r['event']==='runtime.session_expired')),'payload');
        self::assertCount(4,$p);
        self::assertCount(4,array_unique(array_column($p,'runtime_event_id')));
        self::assertSame(['a','b','a','a'],array_column($p,'session_id'));
        self::assertSame(['resume','resume','resume','session_check'],array_column($p,'operation_kind'));
        foreach ($p as $item) {
            self::assertSame(self::FIRST+10,$item['observed_at']);
            self::assertSame(self::FIRST,$item['last_activity_at']);
            self::assertSame('2025-10-26T00:30:10Z',$item['occurred_at']);
            self::assertSame('ttl',$item['reason']);
            self::assertArrayNotHasKey('scheduler_event',$item);
        }
        self::assertSame($before,$a->toArray());
    }

    public function testExternalPublisherPreservesIdentityAndCorrelationWithoutInventingRuntimeOperation(): void
    {
        $d=new FlowEventsDispatcher();
        $publisher=new SchedulerDispatcher($d);
        $graphs=[];$sessions=[];
        $d->onGraph('SCHED.CRON.TRIGGER_FIRED','external',function($p)use(&$graphs){$graphs[]=$p;});
        $d->onSession('SCHED.CRON.TRIGGER_FIRED','worker-session',function($p)use(&$sessions){$sessions[]=$p;});
        $event=SchedulerEvent::cronTriggerFired('worker-event','1970-01-01T01:00:00+01:00','worker-1',
            'trigger-1','1970-01-01T00:00:00Z','external','worker-session');
        $d->startCapture();
        $publisher->publishTemporalEvent($event,0);
        $publisher->publishTemporalEvent($event,0,sessionId:'worker-session',timestamp:0);
        $rows=$d->stopCapture();
        self::assertSame(['SCHED.CRON.TRIGGER_FIRED','cron_trigger_fired','SCHED.CRON.TRIGGER_FIRED','cron_trigger_fired'],array_column($rows,'event'));
        self::assertSame($rows[0]['payload'],$rows[1]['payload']);
        self::assertSame($rows[0],$rows[2]); // same external occurrence can be redelivered
        self::assertCount(2,$graphs);self::assertSame($graphs,$sessions);
        $p=$rows[0]['payload'];
        self::assertSame('worker-event',$p['event_id']);
        self::assertSame('worker-1',$p['scheduler_instance_id']);
        self::assertSame('external',$p['event_phase']);
        self::assertSame('scheduler',$p['event_source']);
        self::assertSame('external',$p['graph_code']);
        self::assertSame('worker-session',$rows[0]['session_id']);
        self::assertSame(0,$rows[0]['timestamp']);
        self::assertSame(0,$p['flow_id']);
        self::assertSame('1970-01-01T00:00:00Z',$p['occurred_at']);
        self::assertArrayNotHasKey('operation_id',$p);
        self::assertArrayNotHasKey('runtime_event_id',$p);
    }

    public function testExternalTemporalFactsDoNotImplyCronOrStartAnOperation(): void
    {
        $d=new FlowEventsDispatcher();$publisher=new SchedulerDispatcher($d);
        $window=SchedulerEvent::timeWindowOpened('window','2025-10-26T02:30:00+02:00','worker',
            'g',-7,0,'fold','2025-10-26T02:30:00+02:00','2025-10-26T02:30:59+01:00');
        $expired=SchedulerEvent::sessionExpired('expire','2025-10-26T02:30:00+01:00','worker','s','g',
            '2025-10-26T02:30:00+02:00','ttl');
        $d->startCapture();
        $publisher->publishTemporalEvent($window);
        $publisher->publishTemporalEvent($expired);
        $rows=$d->stopCapture();
        self::assertSame(['SCHED.TIME.WINDOW_OPENED','SCHED.TIME.SESSION_EXPIRED'],array_column($rows,'event'));
        self::assertSame('2025-10-26T00:30:00Z',$rows[0]['payload']['context']['from']);
        self::assertSame('2025-10-26T01:30:59Z',$rows[0]['payload']['context']['to']);
        self::assertSame('2025-10-26T00:30:00Z',$rows[1]['payload']['context']['expired_at']);
        self::assertSame('s',$rows[1]['session_id']);
        self::assertFalse($d->hasOperation());
    }

    public static function malformedExternal(): iterable
    {
        yield 'unknown type'=>[['type'=>'SCHED.TASK.UNKNOWN']];
        yield 'bad severity'=>[['severity'=>'debug']];
        yield 'relative'=>[['at'=>'now']];
        yield 'missing offset'=>[['at'=>'2025-10-26T02:30:00']];
        yield 'invalid calendar'=>[['at'=>'2025-02-30T10:00:00Z']];
        yield 'bad offset'=>[['at'=>'2025-10-26T02:30:00+24:00']];
        yield 'blank event'=>[['id'=>' ']];
        yield 'blank scheduler'=>[['instance'=>' ']];
        yield 'numeric node string'=>[['context'=>['node_id'=>'0']]];
        yield 'graph conflict'=>[['context'=>['graph_code'=>'a','flow_code'=>'b']]];
        yield 'wrong session type'=>[['context'=>['session_id'=>0]]];
        yield 'bad window bounds'=>[['type'=>'SCHED.TIME.WINDOW_OPENED','context'=>['from'=>'2025-10-26']]];
        yield 'inverted window'=>[['type'=>'SCHED.TIME.WINDOW_CLOSED','context'=>['from'=>'2025-10-27T00:00:00Z','to'=>'2025-10-26T00:00:00Z']]];
        yield 'missing cron identity'=>[['type'=>'SCHED.CRON.TRIGGER_FIRED','context'=>[]]];
        yield 'future cron'=>[['type'=>'SCHED.CRON.TRIGGER_FIRED','context'=>['trigger_id'=>'t','scheduled_for'=>'2025-10-27T00:00:00Z']]];
        yield 'expiry without session'=>[['type'=>'SCHED.TIME.SESSION_EXPIRED','context'=>['flow_code'=>'g','reason'=>'ttl','expired_at'=>'2025-10-26T00:00:00Z']]];
    }

    #[DataProvider('malformedExternal')]
    public function testInvalidExternalEventEnvelopeIsRejected(array $overrides): void
    {
        $p=array_replace(['type'=>'SCHED.LIFECYCLE.START','id'=>'e','at'=>'2025-10-26T00:30:00Z',
            'instance'=>'worker','severity'=>'info','context'=>[]],$overrides);
        self::rejected(fn()=> new SchedulerEvent($p['type'],$p['id'],$p['at'],$p['instance'],$p['severity'],$p['context']),InvalidArgumentException::class);
    }

    public function testExternalPublisherRejectsConflictingTimestampSessionFamilyAndRuntimeInjection(): void
    {
        $d=new FlowEventsDispatcher();$publisher=new SchedulerDispatcher($d);
        $e=SchedulerEvent::cronTriggerFired('event','1970-01-01T00:00:00Z','worker','t','1970-01-01T00:00:00Z','g','s');
        $d->startCapture();
        self::rejected(fn()=> $publisher->publishTemporalEvent($e,timestamp:1),InvalidArgumentException::class);
        self::rejected(fn()=> $publisher->publishTemporalEvent($e,sessionId:'other'),InvalidArgumentException::class);
        self::rejected(fn()=> $publisher->publishTaskEvent($e),InvalidArgumentException::class);
        self::rejected(fn()=> $d->dispatch('SCHED.CRON.TRIGGER_FIRED'),InvalidArgumentException::class);
        self::rejected(fn()=> $d->dispatch('cron_trigger_fired'),InvalidArgumentException::class);
        self::rejected(fn()=> $d->collectOperation('choose','g','s',0,fn()=> $publisher->publishTemporalEvent($e)),LogicException::class);
        self::assertSame([],$d->stopCapture());
        self::assertFalse($d->hasOperation());
        $d->startCapture();
        $publisher->publishTemporalEvent($e);
        self::assertCount(2,$d->stopCapture());
    }

    public function testSchedulerContextSnapshotCannotMutateExternalIdentity(): void
    {
        $value='g';
        $e=new SchedulerEvent('SCHED.LIFECYCLE.START','e','1970-01-01T00:00:00Z','worker','info',
            ['metadata'=>['value'=>&$value]]);
        $value='changed';
        self::assertSame('g',$e->context['metadata']['value']);
        self::rejected(fn()=> new SchedulerEvent('SCHED.LIFECYCLE.START','e','1970-01-01T00:00:00Z','worker','info',
            ['metadata'=>new stdClass()]),ExecKernelException::class);
    }
}

final class SchedulerAuditFailingHook implements PayloadOutputHookInterface
{
    public function apply(Graph $g,SessionState $s,string $lang,array $payload): array
    {
        if ($s->currentNodeId===0) {
            throw new RuntimeException('presentation failed');
        }
        return $payload;
    }
}
