<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;
use PHPUnit\Framework\TestCase;

final class EventBoundaryAuditTest extends TestCase
{
    private static function graph(string $code='events',?int $id=42): Graph
    {
        $p=[
            'graph_code'=>$code,'root_node_id'=>-1,
            'nodes'=>[['id'=>-1,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>-42,'from'=>-1,'to'=>0]],
            'conditions'=>[['edge_id'=>-42,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Done']],
            'webhooks'=>[['url'=>'https://example.test/events','events'=>['execkernel.session.update','execkernel.edge.traverse','execkernel.node.terminal']]],
        ];
        if ($id!==null) {
            $p['graph_id']=$id;
        }
        return (new ArrayGraphLoader($p))->load($code);
    }

    private static function runtime(?PluginRegistry $registry=null): array
    {
        $bridge=new InMemoryEventBridge();
        $d=new FlowEventsDispatcher($bridge);
        $clock=FixedTimeProvider::fromTimestamp(0);
        $nav=new Navigator(new ConditionEvaluator([],$d,$clock),new CycleBreaker($d),$d);
        return [new ExecKernel($nav,new PayloadBuilder(),$d,pluginRegistry:$registry,timeProvider:$clock),$d,$bridge];
    }

    public function testFailedResultDiscardsSuccessEventsAndWebhooksButRetainsDiagnostics(): void
    {
        $registry=new PluginRegistry();
        $registry->addOutputHook(BoundaryFailingHook::class);
        [$engine,$d,$bridge]=self::runtime($registry);
        $g=self::graph();
        $sink=new BoundaryWebhookSink();
        (new WebhookRuntimeListener($g,$sink))->subscribe($d);
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s',timestamp:0);
        $sink->calls=[];
        $bridge->reset();
        $d->startCapture();
        try {
            $engine->choose($g,$start->state,-42,'es',sessionId:'s',timestamp:1);
            self::fail('Expected output hook failure');
        } catch (RuntimeException $e) {
            self::assertSame('presentation failed',$e->getMessage());
        }
        $rows=$d->stopCapture();
        self::assertContains('navigation.condition.pass',array_column($rows,'event'));
        foreach ($rows as $row) {
            self::assertSame('diagnostic',$row['payload']['event_phase']);
        }
        self::assertSame([],$sink->calls);
        self::assertNotContains('edge.selected',array_map(fn($x)=>$x->type->value,$bridge->events()));
        self::assertSame(-1,$start->state->currentNodeId);
        self::assertFalse($d->hasOperation());
    }

    public function testDeferredBatchIsUnpublishedUntilExplicitReleaseAndOnlyPublishesOnce(): void
    {
        [$engine,$d,$bridge]=self::runtime();
        $g=self::graph();
        $d->startCapture();
        $result=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s',
            timestamp:0,deferEvents:true,operationId:'operation-start');
        self::assertSame(-1,$result->state->currentNodeId);
        self::assertSame([],$bridge->events());
        self::assertFalse($result->eventBatch->isConsumed());
        self::assertSame('operation-start',$result->eventBatch->operationId);
        self::assertTrue($result->eventBatch->publish());
        self::assertFalse($result->eventBatch->publish());
        $rows=$d->stopCapture();
        self::assertContains('runtime.session_started',array_column($rows,'event'));
        foreach ($rows as $row) {
            self::assertSame('events',$row['payload']['graph_code']);
            self::assertSame('s',$row['payload']['session_id']);
            self::assertSame(0,$row['payload']['timestamp']);
            self::assertSame('operation-start',$row['payload']['operation_id']);
        }
        $bridge->reset();
        $end=$engine->choose($g,$result->state,-42,'es',sessionId:'s',timestamp:1,deferEvents:true);
        self::assertSame(0,$end->state->currentNodeId);
        self::assertSame([],$bridge->events());
        self::assertTrue($end->eventBatch->discard());
        self::assertFalse($end->eventBatch->publish());
        self::assertSame([],$bridge->events());
    }

    public function testCanonicalGraphSubscriptionDoesNotDependOnNumericId(): void
    {
        [$engine,$d,$bridge]=self::runtime();
        $seen=[];
        $engine->onGraph('runtime.session_started','alpha',function(array $p)use(&$seen){$seen[]=$p;});
        $engine->start(self::graph('beta'),'es',sessionId:'b',timestamp:0);
        $engine->start(self::graph('alpha',null),'es',sessionId:'a',timestamp:0);
        $engine->start(self::graph('alpha',99),'es',sessionId:'c',timestamp:0);
        self::assertSame(['a','c'],array_column($seen,'session_id'));
        self::assertSame(['alpha','alpha'],array_column($seen,'graph_code'));
        $last=$bridge->events()[count($bridge->events())-1];
        self::assertSame('alpha',$last->graphCode);
        self::assertSame(99,$last->flowId);
        self::assertNotNull($last->operationId);
        self::assertNotNull($last->eventId);
    }

    public function testEventIdentityIsPerOccurrenceAndAliasesShareIdentity(): void
    {
        [$engine,$d,$bridge]=self::runtime();
        $g=self::graph();
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s');
        $d->startCapture();
        $end=$engine->choose($g,$start->state,-42,'es',sessionId:'s',operationId:'choose-a');
        $rows=$d->stopCapture();
        $byName=array_column($rows,'payload','event');
        self::assertSame($byName['navigation.condition.pass']['runtime_event_id'],$byName['condition.evaluate']['runtime_event_id']);
        self::assertSame('navigation.condition.pass',$byName['condition.evaluate']['canonical_event']);
        $canonical=array_values(array_filter($rows,fn($r)=>$r['event']===$r['payload']['canonical_event']));
        $ids=array_map(fn($r)=>$r['payload']['runtime_event_id'],$canonical);
        self::assertCount(count($ids),array_unique($ids));
        $seq=array_map(fn($r)=>$r['payload']['event_sequence'],$canonical);
        self::assertSame(range(1,count($seq)),$seq);
        $d->startCapture();
        $engine->resume($g,$end->state,'es',sessionId:'s',timestamp:0);
        $a=$d->stopCapture();
        $d->startCapture();
        $engine->resume($g,$end->state,'es',sessionId:'s',timestamp:0);
        $b=$d->stopCapture();
        self::assertNotSame($a[0]['payload']['operation_id'],$b[0]['payload']['operation_id']);
        self::assertNotSame($a[0]['payload']['runtime_event_id'],$b[0]['payload']['runtime_event_id']);
    }

    public function testInvalidChoiceAndTerminalResumeAreNotNewTransitions(): void
    {
        [$engine,$d,$bridge]=self::runtime();
        $g=self::graph();
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s');
        $bridge->reset();
        try {
            $engine->choose($g,$start->state,999,'es',sessionId:'s');
            self::fail('invalid choice accepted');
        } catch (\ExecKernel\Exception\ExecKernelException) {}
        self::assertNotContains('edge.selected',array_map(fn($x)=>$x->type->value,$bridge->events()));
        $end=$engine->choose($g,$start->state,-42,'es',sessionId:'s');
        $bridge->reset();
        $d->startCapture();
        $result=$engine->resume($g,$end->state,'es',sessionId:'s');
        $names=array_column($d->stopCapture(),'event');
        self::assertContains('runtime.session_resumed',$names);
        foreach (['terminal.reached','engine.terminal.reached','runtime.session_finished','runtime.node_visited','engine.transitioned'] as $name) {
            self::assertNotContains($name,$names);
        }
        self::assertSame($end->state,$result->state);
        self::assertSame($end->payload,$result->payload);
        self::assertContains('session.resumed',array_map(fn($x)=>$x->type->value,$bridge->events()));
        self::assertNotContains('node.enter',array_map(fn($x)=>$x->type->value,$bridge->events()));
    }

    public function testStandaloneNavigatorAndEvaluatorHaveCanonicalOperationScope(): void
    {
        $d=new FlowEventsDispatcher(new InMemoryEventBridge());
        $clock=FixedTimeProvider::fromTimestamp(0);
        $evaluator=new ConditionEvaluator([],$d,$clock);
        $nav=new Navigator($evaluator,new CycleBreaker($d),$d);
        $g=self::graph('direct',null);
        $state=new SessionState('direct',-1,new Context(['age'=>20]),
            new \ExecKernel\Domain\Session\History([],[-1]),0,0,0);
        $d->startCapture();
        self::assertTrue($evaluator->evaluateEdge($g,$g->edgesById[-42],$state,'direct-session',0)->allowed);
        $rows=$d->stopCapture();
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertSame('direct',$row['payload']['graph_code']);
            self::assertSame('evaluate',$row['payload']['operation_kind']);
        }
        $d->startCapture();
        self::assertSame(0,$nav->navigate($g,$state,-42,sessionId:'direct-session',timestamp:0)->currentNodeId);
        $rows=$d->stopCapture();
        self::assertContains('navigation.session.updated',array_column($rows,'event'));
        foreach ($rows as $row) {
            self::assertSame('direct',$row['payload']['graph_code']);
            self::assertSame('navigate',$row['payload']['operation_kind']);
        }
    }

    public function testSplitDispatcherCannotBypassLogicalResultBoundary(): void
    {
        $d=new FlowEventsDispatcher();
        $other=new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(0);
        try {
            new Navigator(new ConditionEvaluator([],$other,$clock),new CycleBreaker($d),$d);
            self::fail('Accepted split event dispatchers');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('one event dispatcher',$e->getMessage());
        }
        $nav=new Navigator(new ConditionEvaluator([],$d,$clock),new CycleBreaker($d),$d);
        $this->expectException(InvalidArgumentException::class);
        new ExecKernel($nav,new PayloadBuilder(),$other);
    }

    public function testDeclarativeSnapshotBreaksReferencesAndReportsObserverFailureWithoutDataLeak(): void
    {
        $d=new FlowEventsDispatcher();
        $failures=[];$seen=null;
        $d->onDeliveryFailure(function(array $failure)use(&$failures){$failures[]=$failure;throw new RuntimeException('report failed');});
        $d->on('probe',function(array &$payload){$payload['x']['value']=999;throw new Error('secret');});
        $d->on('probe',function(array $payload)use(&$seen){$seen=$payload;});
        $value=7;
        $p=['x'=>['value'=>&$value]];
        $d->dispatch('probe',$p);
        self::assertSame(7,$value);
        self::assertSame(7,$seen['x']['value']);
        self::assertSame([['channel'=>'global','event'=>'probe','exception'=>Error::class]],$failures);
        $d->dispatch('probe',['object'=>new stdClass()]);
        self::assertSame('payload',$failures[1]['channel']);
        self::assertSame(7,$seen['x']['value']);
    }
}

final class BoundaryFailingHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph,SessionState $state,string $lang,array $payload): array
    {
        if ($state->currentNodeId===0) {
            throw new RuntimeException('presentation failed');
        }
        return $payload;
    }
}

final class BoundaryWebhookSink implements WebhookDispatcherInterface
{
    public array $calls=[];
    public function dispatch(array $webhookConfig,array $payload): void
    {
        $this->calls[]=$payload;
    }
}
