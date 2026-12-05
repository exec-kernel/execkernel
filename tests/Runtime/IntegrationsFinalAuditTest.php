<?php

declare(strict_types=1);

use ExecKernel\Application\Api\Controllers\ExecKernelController;
use ExecKernel\Application\Api\Middleware\ExecKernelHttpMiddleware;
use ExecKernel\Application\Api\Middleware\HttpRequest;
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Engine\SchedulerEvent;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Scheduler\SchedulerDispatcher;
use ExecKernel\Infrastructure\Webhooks\AsyncWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\InMemoryWebhookQueue;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListenerFactory;
use ExecKernel\SessionStore\SessionPersistenceResult;
use ExecKernel\SessionStore\SessionStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntegrationsFinalAuditTest extends TestCase
{
    private static function payload(array $rules=[]): array
    {
        return [
            'graph_code'=>'final-integrations','graph_version'=>'1.0.0','root_node_id'=>-7,
            'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'labels'=>[['edge_id'=>0,'lang'=>'es','text'=>'Continuar']],
            'metadata'=>[['id'=>1,'node_id'=>-7,'lang'=>'es','title'=>'Inicio'],['id'=>2,'node_id'=>0,'lang'=>'es','title'=>'Fin']],
            'conditions'=>array_map(fn($p)=>['edge_id'=>0]+$p,$rules),
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
            'webhooks'=>[['url'=>'https://example.test/final','events'=>[
                'execkernel.node.enter','execkernel.session.update','execkernel.edge.traverse','execkernel.node.terminal',
            ]]],
        ];
    }

    public function testEventBatchCannotBeClonedAndEngineResultCopiesShareConsumption(): void
    {
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0));
        $g=(new ArrayGraphLoader(self::payload()))->load('final-integrations');
        $seen=0;
        $engine->on('runtime.session_started',function()use(&$seen){++$seen;});
        $start=$engine->start($g,'es',sessionId:'s',deferEvents:true);
        $error=null;
        try {
            $duplicate=clone $start->eventBatch;
        } catch (Error $e) {
            $error=$e;
        }
        self::assertInstanceOf(Error::class,$error);
        self::assertSame(0,$seen);
        $copy=clone $start;
        self::assertSame($copy->eventBatch,$start->eventBatch);
        self::assertTrue($copy->eventBatch->publish());
        self::assertFalse($start->eventBatch->publish());
        self::assertFalse($start->eventBatch->discard());
        self::assertSame(1,$seen);
    }

    public static function adapters(): iterable
    {
        foreach (['http','sdk'] as $adapter) {
            foreach (['throw','stateless','success'] as $mode) {
                yield $adapter.' '.$mode=>[$adapter,$mode];
            }
        }
    }

    #[DataProvider('adapters')]
    public function testBundledAdaptersRespectActualPersistenceConfirmation(string $adapter,string $mode): void
    {
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0));
        $loader=new ArrayGraphLoader(self::payload());
        $store=new FinalIntegrationStore();
        $seen=[];
        foreach (['runtime.session_started','engine.transitioned','terminal.reached'] as $event) {
            $engine->on($event,function(array $p)use(&$seen,$store,$event){
                $seen[]=[$event,$store->state?->currentNodeId];
            });
        }
        if ($adapter==='http') {
            $client=new ExecKernelHttpMiddleware($engine,$loader,$store);
            $start=fn()=> $client->start(new HttpRequest('POST','/execkernel/session/start',[
                'flow'=>'final-integrations','session_id'=>'s','lang'=>'es',
            ]));
            $next=fn($sid)=> $client->next(new HttpRequest('POST','/execkernel/session/next',[
                'session_id'=>$sid,'edge_id'=>0,
            ]));
        } else {
            $client=new ExecKernelLocalAdapter($engine,$loader,$store,fn()=> 's');
            $start=fn()=> $client->start('final-integrations',[],'es');
            $next=fn($sid)=> $client->next(['session_id'=>$sid],0);
        }
        $store->beforeSave=function()use(&$seen){self::assertSame([],$seen);};
        $store->mode=$mode;
        $reply=self::invokeAdapter($start,$adapter,$mode);
        self::assertSame($mode==='success' ? [['runtime.session_started',-7]] : [],$seen);
        self::assertSame($mode==='success' ? -7 : null,$store->state?->currentNodeId);
        if ($mode!=='success') {
            $seen=[];$store->mode='success';
            $reply=self::invokeAdapter($start,$adapter,'success');
        }
        $sid=$adapter==='http' ? $reply->getBody()['session_id'] : $reply['session_id'];
        $before=$store->state->toArray();
        $seen=[];$store->mode=$mode;
        self::invokeAdapter(fn()=> $next($sid),$adapter,$mode);
        self::assertSame($mode==='success' ? [['engine.transitioned',0],['terminal.reached',0]] : [],$seen);
        if ($mode==='success') {
            self::assertSame(0,$store->state->currentNodeId);
        } else {
            self::assertSame($before,$store->state->toArray());
        }
    }

    private static function invokeAdapter(callable $operation,string $adapter,string $mode): mixed
    {
        $reply=null;$failure=null;
        try { $reply=$operation(); } catch (Throwable $e) { $failure=$e; }
        if ($adapter==='sdk' && in_array($mode,['throw','stateless'],true)) {
            self::assertInstanceOf(\ExecKernel\Exceptions\ExecKernelException::class,$failure);
            self::assertSame('EK-SYS-002',$failure->code());
        } else {
            if ($failure!==null) { throw $failure; }
            if ($adapter==='http') {
                self::assertSame($mode==='throw'?500:200,$reply->getStatus());
            } else {
                self::assertIsArray($reply);
            }
        }
        return $reply;
    }

    public static function compositeCases(): iterable
    {
        yield 'failed save'=>['throw',true,1,500,false];
        yield 'stateless fallback'=>['stateless',true,1,200,false];
        yield 'committed'=>['success',true,1,200,true];
        yield 'explicitly local'=>['success',false,1,200,true];
        yield 'failed choice'=>['success',true,999,400,false];
    }

    #[DataProvider('compositeCases')]
    public function testCompositeControllerDoesNotPublishCreationOfFailedRequest(
        string $mode,bool $persist,int $edge,int $status,bool $published,
    ): void {
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(0));
        $store=new FinalIntegrationStore();$store->mode=$mode;
        $seen=[];
        foreach (['runtime.session_started','engine.transitioned'] as $event) {
            $engine->on($event,function(array $p)use(&$seen,$store,$event){$seen[]=[$event,$store->state?->currentNodeId];});
        }
        $store->beforeSave=function()use(&$seen){self::assertSame([],$seen);};
        $controller=new ExecKernelController($engine,dirname(__DIR__,2),$store);
        $response=$controller->handleNext(['scenario'=>'S1','session'=>'s','edge'=>$edge,'lang'=>'es',
            'timestamp'=>0,'persist'=>$persist]);
        if ($edge===999) {
            self::assertGreaterThanOrEqual(400,$response['status']);
        } else {
            self::assertSame($status,$response['status']);
        }
        $node=$persist ? 2:null;
        self::assertSame($published ? [['runtime.session_started',$node],['engine.transitioned',$node]] : [],$seen);
        self::assertSame($published && $persist ? 2:null,$store->state?->currentNodeId);
        if (!$persist || $edge===999) { self::assertSame(0,$store->saveCalls); }
    }

    public function testCrossLayerPluginsTemporalObservationsAndWebhookQueueRespectDeferredBatch(): void
    {
        $registry=new PluginRegistry();
        $rules=[];$queue=new InMemoryWebhookQueue();
        $registry->addRule(FinalIntegrationRule::class,function()use(&$rules){return $rules[]=new FinalIntegrationRule();});
        $registry->addOutputHook(FinalIntegrationHook::class);
        $registry->addWebhookDispatcher(AsyncWebhookDispatcher::class,fn()=>new AsyncWebhookDispatcher($queue));
        $loader=new ArrayGraphLoader(self::payload([
            ['rule'=>'time_window','params'=>['start_time'=>'00:00','end_time'=>'00:00']],
            ['rule'=>'final-external-rule','params'=>[]],
        ])+['strict_validation'=>true],pluginRegistry:$registry);
        $g=$loader->load('final-integrations');
        $bridge=new InMemoryEventBridge();
        $engine=(new ExecKernelFactory())->build(pluginRegistry:$registry,timeProvider:FixedTimeProvider::fromTimestamp(0),eventBridge:$bridge);
        (new WebhookRuntimeListenerFactory())->attachToEngine($engine,$g,$registry);
        $observations=[];$scheduler=[];
        $engine->on('runtime.temporal.rule_evaluated',function($p)use(&$observations){$observations[]=$p;});
        $engine->on('cron_trigger_fired',function($p)use(&$scheduler){$scheduler[]=$p;});
        $start=$engine->start($g,'es',new Context(['channel'=>'web']),sessionId:'s',deferEvents:true);
        self::assertSame('pending',$start->payload['edges'][0]['availability']);
        self::assertSame([], $queue->items());
        self::assertSame([], $bridge->events());
        self::assertSame(0,array_sum(array_map(fn($r)=>$r->calls,$rules)));
        $start->eventBatch->publish();
        self::assertCount(2,$queue->items());
        $next=$engine->choose($g,$start->state,0,'es',sessionId:'s',deferEvents:true);
        self::assertSame('terminal',$next->payload['type']);
        self::assertSame('Plugin presentation',$next->payload['outputs'][0]['content']);
        self::assertSame(1,array_sum(array_map(fn($r)=>$r->calls,$rules)));
        self::assertCount(2,$queue->items());
        self::assertSame([],$observations);
        $next->eventBatch->discard(); // simulate unsuccessful persistence
        self::assertCount(2,$queue->items());
        self::assertSame([], $observations);
        $next=$engine->choose($g,$start->state,0,'es',sessionId:'s',deferEvents:true);
        self::assertTrue($next->eventBatch->publish());
        self::assertFalse($next->eventBatch->publish());
        self::assertCount(6,$queue->items());
        $payloads=array_column($queue->items(),'payload');
        self::assertSame(['execkernel.node.enter','execkernel.session.update','execkernel.edge.traverse',
            'execkernel.session.update','execkernel.node.enter','execkernel.node.terminal'],array_column($payloads,'event'));
        self::assertCount(6,array_unique(array_column($payloads,'delivery_id')));
        self::assertSame('Plugin presentation',$payloads[5]['outputs'][0]['content']);
        self::assertCount(1,$observations);
        self::assertSame($payloads[2]['operation_id'],$observations[0]['operation_id']);
        self::assertSame('diagnostic',$observations[0]['event_phase']);
        self::assertSame([],$scheduler);
        $engine->resume($g,$next->state,'es',sessionId:'s');
        self::assertCount(6,$queue->items());
        self::assertCount(1,$observations);
        self::assertSame([], $scheduler);
        $d=new FlowEventsDispatcher();$external=[];
        $d->on('cron_trigger_fired',function($p)use(&$external){$external[]=$p;});
        (new SchedulerDispatcher($d))->publishTemporalEvent(SchedulerEvent::cronTriggerFired(
            'actual-worker-event','1970-01-01T00:00:00Z','worker','job','1970-01-01T00:00:00Z','final-integrations','s'
        ));
        self::assertCount(1,$external);
        self::assertSame('external',$external[0]['event_phase']);
        self::assertCount(6,$queue->items());
        self::assertSame(-7,$start->state->currentNodeId);
    }
}

final class FinalIntegrationStore implements SessionStoreInterface
{
    public ?SessionState $state=null;
    public string $mode='success';
    public int $saveCalls=0;
    public ?Closure $beforeSave=null;
    public function save(string $sessionId,SessionState $state):SessionPersistenceResult
    {
        ++$this->saveCalls;
        if ($this->beforeSave!==null) { ($this->beforeSave)(); }
        if ($this->mode==='throw') { throw new RuntimeException('store unavailable'); }
        if ($this->mode==='stateless') { return SessionPersistenceResult::stateless($state); }
        $this->state=$state;
        return SessionPersistenceResult::persisted($state);
    }
    public function load(string $sessionId):?SessionState { return $this->state; }
    public function delete(string $sessionId):void { $this->state=null; }
}

final class FinalIntegrationRule implements RuleInterface
{
    public int $calls=0;
    public function getType():string {return 'final-external-rule';}
    public function evaluate(array $params,Edge $edge,SessionState $state,?DateTimeImmutable $now=null):ConditionEvaluationResult
    {
        ++$this->calls;
        return ConditionEvaluationResult::allowed();
    }
}

final class FinalIntegrationHook implements PayloadOutputHookInterface
{
    public function apply(Graph $g,SessionState $s,string $lang,array $p):array
    {
        if ($s->currentNodeId===0) { $p['outputs'][0]['content']='Plugin presentation'; }
        return $p;
    }
}
