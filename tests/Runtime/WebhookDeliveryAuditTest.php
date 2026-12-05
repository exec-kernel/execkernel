<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Webhooks\AsyncWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\CompositeWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\DefaultWebhookIdempotencyKeyGenerator;
use ExecKernel\Infrastructure\Webhooks\InMemoryWebhookQueue;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\ResilientWebhookDispatcherConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitBreakerConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookCircuitOpenException;
use ExecKernel\Infrastructure\Webhooks\WebhookClockInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookDispatchException;
use ExecKernel\Infrastructure\Webhooks\WebhookIdempotencyConfig;
use ExecKernel\Infrastructure\Webhooks\WebhookRequest;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryExceededException;
use ExecKernel\Infrastructure\Webhooks\WebhookRetryPolicy;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;
use ExecKernel\Infrastructure\Webhooks\WebhookSleeperInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookTimeoutException;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookTransportResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhookDeliveryAuditTest extends TestCase
{
    private const EVENTS=['execkernel.node.enter','execkernel.session.update','execkernel.edge.traverse',
        'execkernel.node.terminal','execkernel.rule.block'];

    private static function graph(string $code='webhook-audit',?int $id=null,?string $version=null,array $overrides=[]): Graph
    {
        $p=[
            'graph_code'=>$code,'graph_version'=>$version,'root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
            'webhooks'=>[['url'=>'https://example.test/hook','events'=>self::EVENTS,'secret'=>'test-secret']],
        ];
        if ($id!==null) { $p['graph_id']=$id; }
        return (new ArrayGraphLoader(array_replace($p,$overrides)))->load($code);
    }

    private static function engine(?FlowEventsDispatcher $d=null): array
    {
        $d??=new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(0);
        $nav=new Navigator(new ConditionEvaluator([],$d,$clock),new CycleBreaker($d),$d);
        return [new ExecKernel($nav,new PayloadBuilder(),$d,timeProvider:$clock),$d];
    }

    private static function sender(DeliveryAuditTransport $transport,?DeliveryAuditClock $clock=null,
        ?DeliveryAuditSleeper $sleeper=null,int $attempts=3,int $threshold=2,int $successes=1): ResilientWebhookDispatcher
    {
        return new ResilientWebhookDispatcher(new ResilientWebhookDispatcherConfig(
            new WebhookRetryPolicy($attempts,10,2.0,100),500,
            new WebhookCircuitBreakerConfig($threshold,1000,$successes),
            new WebhookIdempotencyConfig(true,'Idempotency-Key',new DefaultWebhookIdempotencyKeyGenerator())
        ),$transport,$clock ?? new DeliveryAuditClock(),$sleeper ?? new DeliveryAuditSleeper());
    }

    private static function failure(callable $fn,string $type): void
    {
        try { $fn(); self::fail('Expected delivery failure'); }
        catch (\Throwable $e) { self::assertInstanceOf($type,$e); }
    }

    public function testGraphCodeAndVersionScopeRejectsNumericCollisionAndOldRevision(): void
    {
        [$engine,$d]=self::engine();
        $sink=new DeliveryAuditSink();
        $g=self::graph('alpha',null,'1.0.0');
        $listener=new WebhookRuntimeListener($g,$sink);
        $listener->subscribe($d);
        $listener->subscribe($d);
        $engine->start(self::graph('beta',42,'1.0.0'),'es',sessionId:'b');
        $engine->start(self::graph('alpha',42,'1.0.1'),'es',sessionId:'old-revision');
        self::assertSame([],$sink->calls);
        $engine->start(self::graph('alpha',42,'1.0.0'),'es',sessionId:'a');
        self::assertCount(2,$sink->calls);
        self::assertSame(['alpha','alpha'],array_column(array_column($sink->calls,'payload'),'graph'));
        self::assertSame(['a','a'],array_column(array_column($sink->calls,'payload'),'session_id'));
        self::assertSame('1.0.0',$sink->calls[0]['payload']['graph_version']);
        self::assertSame('1970-01-01T00:00:00Z',$sink->calls[0]['payload']['timestamp']);
    }

    public function testStatelessListenerWorksWithRestoredSessionAndDeferredResult(): void
    {
        $g=self::graph();
        [$old]=self::engine();
        $start=$old->start($g,'es',new Context(['age'=>16]),sessionId:'s');
        $state=SessionState::fromArray($start->state->toArray());
        [$engine,$d]=self::engine();
        $sink=new DeliveryAuditSink();
        (new WebhookRuntimeListener($g,$sink))->subscribe($d);
        $before=$state->toArray();
        $result=$engine->choose($g,$state,0,'es',new Context(['age'=>20]),
            sessionId:'s',timestamp:1,deferEvents:true);
        self::assertSame([],$sink->calls);
        self::assertTrue($result->eventBatch->publish());
        self::assertFalse($result->eventBatch->publish());
        $payloads=array_column($sink->calls,'payload');
        self::assertSame(['execkernel.edge.traverse','execkernel.session.update','execkernel.node.enter','execkernel.node.terminal'],array_column($payloads,'event'));
        self::assertSame([0,0,0],array_column(array_slice($payloads,1),'node_id'));
        self::assertSame(0,$payloads[0]['edge_id']);
        self::assertSame(-7,$payloads[0]['from']);
        self::assertSame([['age'=>20],['age'=>20],['age'=>20],['age'=>20]],array_column($payloads,'context'));
        self::assertCount(4,array_unique(array_column($payloads,'event_id')));
        self::assertCount(4,array_unique(array_column($payloads,'delivery_id')));
        self::assertSame(['result','result','result','result'],array_column($payloads,'context_scope'));
        self::assertSame($before,$state->toArray());
        $engine->resume($g,$result->state,'es',sessionId:'s',timestamp:1);
        $engine->getPayload($g,$result->state,'es',timestamp:1);
        self::assertCount(4,$sink->calls);
    }

    public function testRuleBlockUsesCandidateNotCachedContextAndNeverRunsInPreview(): void
    {
        $g=self::graph();
        [$engine,$d]=self::engine();
        $state=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s')->state;
        $sink=new DeliveryAuditSink();
        (new WebhookRuntimeListener($g,$sink))->subscribe($d);
        self::assertFalse($engine->getPayload($g,$state,'es',timestamp:0,contextUpdates:new Context(['age'=>16]))['edges'][0]['enabled']);
        self::assertSame([],$sink->calls);
        self::failure(fn()=> $engine->choose($g,$state,0,'es',new Context(['age'=>16]),sessionId:'s'),ExecKernelException::class);
        self::assertCount(1,$sink->calls);
        $p=$sink->calls[0]['payload'];
        self::assertSame('execkernel.rule.block',$p['event']);
        self::assertSame('candidate',$p['context_scope']);
        self::assertSame(['age'=>16],$p['context']);
        self::assertSame(20,$state->context->get('age'));
    }

    public function testPrecedenceIsPerEventAndRecipientsHaveDistinctDeliveryIds(): void
    {
        $g=self::graph(overrides:[
            'webhooks'=>[['url'=>'https://graph.test/h','events'=>self::EVENTS]],
            'nodes'=>[
                ['id'=>-7,'is_terminal'=>false,'webhooks'=>[
                    ['url'=>'https://source.test/h','events'=>['execkernel.edge.traverse']],
                    ['url'=>'https://source.test/h','events'=>['execkernel.edge.traverse']],
                ]],
                ['id'=>0,'is_terminal'=>true,'webhooks'=>[
                    ['url'=>'https://target.test/h','events'=>['execkernel.node.enter']],
                ]],
            ],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0,'webhooks'=>[
                ['url'=>'https://edge.test/h','events'=>['execkernel.rule.block']],
            ]]],
        ]);
        [$engine,$d]=self::engine();$sink=new DeliveryAuditSink();
        (new WebhookRuntimeListener($g,$sink))->subscribe($d);
        $start=$engine->start($g,'es',new Context(['age'=>20]),sessionId:'s');
        self::assertSame(['https://graph.test/h','https://graph.test/h'],array_column(array_column($sink->calls,'config'),'url'));
        $sink->calls=[];
        $engine->choose($g,$start->state,0,'es',sessionId:'s');
        self::assertSame(['https://source.test/h','https://source.test/h','https://graph.test/h','https://target.test/h','https://graph.test/h'],array_column(array_column($sink->calls,'config'),'url'));
        $a=$sink->calls[0]['payload'];$b=$sink->calls[1]['payload'];
        self::assertSame($a['event_id'],$b['event_id']);
        self::assertNotSame($a['delivery_id'],$b['delivery_id']);
        self::assertNotSame($a['subscription_id'],$b['subscription_id']);
    }

    public function testRecipientFailureDoesNotAbortOtherDeliveriesAndReportsOnlyIdentity(): void
    {
        $g=self::graph(overrides:['webhooks'=>[
            ['url'=>'https://fail.test/h','events'=>['execkernel.node.enter'],'secret'=>'secret-one'],
            ['url'=>'https://ok.test/h','events'=>['execkernel.node.enter'],'secret'=>'secret-two'],
        ]]);
        [$engine,$d]=self::engine();$sink=new DeliveryAuditSink('https://fail.test/h');$failures=[];
        (new WebhookRuntimeListener($g,$sink,failureObserver:function(array $failure)use(&$failures){
            $failures[]=$failure;throw new RuntimeException('observer fails');
        }))->subscribe($d);
        $result=$engine->start($g,'es',sessionId:'s');
        self::assertSame(-7,$result->state->currentNodeId);
        self::assertCount(2,$sink->calls);
        self::assertSame([[
            'delivery_id'=>$sink->calls[0]['payload']['delivery_id'],
            'event'=>'execkernel.node.enter','exception'=>RuntimeException::class,
        ]],$failures);
    }

    public function testSignedBodyAndIdentityAreIdenticalAcrossRetries(): void
    {
        $transport=new DeliveryAuditTransport([500,429,new WebhookTimeoutException('test timeout'),204]);
        $sleeper=new DeliveryAuditSleeper();
        $sender=self::sender($transport,sleeper:$sleeper,attempts:4);
        $sender->dispatch(['url'=>'https://example.test/h','secret'=>'test-secret','headers'=>[
            'content-type'=>'text/plain','x-execkernel-signature'=>'forged','idempotency-key'=>'forged',
        ]],['event'=>'test','event_id'=>'one','context'=>['city'=>'València','amount'=>1.0]]);
        self::assertCount(4,$transport->requests);
        $first=$transport->requests[0];
        foreach ($transport->requests as $r) {
            self::assertSame($first,$r);
            self::assertSame('sha256='.hash_hmac('sha256',$r->body,'test-secret'),$r->headers['X-ExecKernel-Signature']);
            self::assertSame('application/json',$r->headers['Content-Type']);
            self::assertArrayNotHasKey('x-execkernel-signature',$r->headers);
            self::assertArrayNotHasKey('idempotency-key',$r->headers);
            self::assertSame(500,$r->timeoutMs);
        }
        self::assertStringContainsString('"amount":1.0',$first->body);
        self::assertStringContainsString('València',$first->body);
        self::assertSame([10,20,40],$sleeper->delays);
    }

    public function testQueuePreservesIdentityAndExplicitRedeliveryDiffersFromNewOccurrence(): void
    {
        $queue=new InMemoryWebhookQueue();$async=new AsyncWebhookDispatcher($queue);
        $config=['url'=>'https://example.test/h','secret'=>'test-secret'];
        $async->dispatch($config,['event'=>'probe']);
        $async->dispatch($config,['event'=>'probe']);
        [$a,$b]=$queue->items();
        self::assertNotSame($a['payload']['event_id'],$b['payload']['event_id']);
        self::assertNotSame($a['payload']['delivery_id'],$b['payload']['delivery_id']);
        $transport=new DeliveryAuditTransport([204,204,204,204]);$sender=self::sender($transport);
        $sender->dispatch($a['config'],$a['payload']);
        $sender->dispatch($a['config'],$a['payload']);
        $sender->dispatch($b['config'],$b['payload']);
        $sender->dispatch(['url'=>'https://other.test/h','secret'=>'test-secret'],$a['payload']);
        $keys=array_map(fn($r)=>$r->headers['Idempotency-Key'],$transport->requests);
        self::assertSame($keys[0],$keys[1]);
        self::assertNotSame($keys[0],$keys[2]);
        self::assertNotSame($keys[0],$keys[3]);
        self::assertSame($transport->requests[0]->body,$transport->requests[1]->body);
    }

    public static function invalidConfigs(): iterable
    {
        yield 'wrong scheme'=>[['url'=>'file:///etc/passwd'],['event'=>'x']];
        yield 'userinfo'=>[['url'=>'https://u:p@example.test/h'],['event'=>'x']];
        yield 'fragment'=>[['url'=>'https://example.test/h#frag'],['event'=>'x']];
        yield 'bad secret'=>[['url'=>'https://example.test/h','secret'=>123],['event'=>'x']];
        yield 'empty secret'=>[['url'=>'https://example.test/h','secret'=>''],['event'=>'x']];
        yield 'injected header'=>[['url'=>'https://example.test/h','headers'=>['X-Test'=>"bad\r\nX-Forged: yes"]],['event'=>'x']];
        yield 'duplicate header'=>[['url'=>'https://example.test/h','headers'=>['X-Test'=>'a','x-test'=>'b']],['event'=>'x']];
        yield 'nonstring header'=>[['url'=>'https://example.test/h','headers'=>['X-Test'=>1]],['event'=>'x']];
        yield 'invalid JSON'=>[['url'=>'https://example.test/h'],['event'=>'x','value'=>INF]];
        yield 'invalid ID'=>[['url'=>'https://example.test/h'],['event'=>'x','delivery_id'=>0]];
    }

    #[DataProvider('invalidConfigs')]
    public function testLocalInvalidDeliveryDoesNotClaimCircuitOrEnqueue(array $config,array $payload): void
    {
        $transport=new DeliveryAuditTransport([204]);$sender=self::sender($transport,threshold:1);
        self::failure(fn()=> $sender->dispatch($config,$payload),WebhookDispatchException::class);
        self::assertSame([],$transport->requests);
        $queue=new InMemoryWebhookQueue();
        self::failure(fn()=> (new AsyncWebhookDispatcher($queue))->dispatch($config,$payload),WebhookDispatchException::class);
        self::assertSame([],$queue->items());
        $sender->dispatch(['url'=>'https://example.test/h'],['event'=>'valid']);
        self::assertCount(1,$transport->requests);
    }

    public function testNonRetryableFailureCountsExactlyOnceAndCircuitIsPerEndpoint(): void
    {
        $transport=new DeliveryAuditTransport([400,400,204]);
        $sleeper=new DeliveryAuditSleeper();$sender=self::sender($transport,sleeper:$sleeper);
        $config=['url'=>'https://example.test/h'];
        for ($i=0;$i<2;++$i) {
            self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookRetryExceededException::class);
            self::assertCount($i+1,$transport->requests);
        }
        self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookCircuitOpenException::class);
        $sender->dispatch(['url'=>'https://other.test/h'],['event'=>'x']);
        self::assertCount(3,$transport->requests);
        self::assertSame([],$sleeper->delays);
    }

    public function testRecoveryFailureReopensImmediatelyAndSuccessThresholdUsesSingleTrials(): void
    {
        $clock=new DeliveryAuditClock();$sleeper=new DeliveryAuditSleeper();
        $transport=new DeliveryAuditTransport([500,500,500,500,500,500,500,204,204,204]);
        $sender=self::sender($transport,$clock,$sleeper,attempts:3,threshold:2,successes:2);
        $config=['url'=>'https://example.test/h'];
        for($i=0;$i<2;++$i) {
            self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookRetryExceededException::class);
        }
        self::assertCount(6,$transport->requests);
        $clock->now=999;
        self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookCircuitOpenException::class);
        $clock->now=1000;
        self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookRetryExceededException::class);
        self::assertCount(7,$transport->requests);
        $clock->now=1999;
        self::failure(fn()=> $sender->dispatch($config,['event'=>'x']),WebhookCircuitOpenException::class);
        $clock->now=2000;
        $sender->dispatch($config,['event'=>'x']);
        $sender->dispatch($config,['event'=>'x']);
        $sender->dispatch($config,['event'=>'x']);
        self::assertCount(10,$transport->requests);
        self::assertSame([10,20,10,20],$sleeper->delays);
    }

    public function testBackoffClampsBeforeOverflowAndRejectsNonFiniteMultiplier(): void
    {
        self::assertSame(500,(new WebhookRetryPolicy(10,100,2.0,500))->delayForAttempt(PHP_INT_MAX));
        self::assertSame(0,(new WebhookRetryPolicy(10,0,2.0,0))->delayForAttempt(PHP_INT_MAX));
        self::assertSame(PHP_INT_MAX,(new WebhookRetryPolicy(10,PHP_INT_MAX,2.0,0))->delayForAttempt(10));
        $this->expectException(InvalidArgumentException::class);
        new WebhookRetryPolicy(3,10,INF,500);
    }

    public function testCompositeKeepsSameIdentityAndAttemptsAllAdapters(): void
    {
        $fail=new DeliveryAuditSink('https://example.test/h');$ok=new DeliveryAuditSink();
        $composite=new CompositeWebhookDispatcher([$fail,$ok]);
        self::failure(fn()=> $composite->dispatch(['url'=>'https://example.test/h'],['event'=>'x']),WebhookDispatchException::class);
        self::assertCount(1,$fail->calls);
        self::assertCount(1,$ok->calls);
        self::assertSame($fail->calls[0]['payload'],$ok->calls[0]['payload']);
    }

    public static function invalidSubscriptions(): iterable
    {
        yield [['url'=>'https://example.test/h','events'=>['execkernel.node.enter'],'secret'=>123]];
        yield [['url'=>'https://example.test/h','events'=>['execkernel.node.enter',false]]];
        yield [['url'=>'https://example.test/h','events'=>['execkernel.node.enter'],'headers'=>['X-Test'=>'not-persisted']]];
        yield [['url'=>'file:///etc/passwd','events'=>['execkernel.node.enter']]];
    }

    #[DataProvider('invalidSubscriptions')]
    public function testGraphSubscriptionCannotSilentlyDiscardInvalidFields(array $config): void
    {
        self::failure(fn()=> self::graph(overrides:['webhooks'=>[$config]]),ExecKernelException::class);
    }
}

final class DeliveryAuditSink implements WebhookDispatcherInterface
{
    public array $calls=[];
    public function __construct(private ?string $failUrl=null) {}
    public function dispatch(array $webhookConfig,array $payload): void
    {
        $this->calls[]=['config'=>$webhookConfig,'payload'=>$payload];
        if ($webhookConfig['url']===$this->failUrl) { throw new RuntimeException('secret failure'); }
    }
}

final class DeliveryAuditTransport implements WebhookTransportInterface
{
    public array $requests=[];
    public function __construct(private array $responses) {}
    public function send(WebhookRequest $request): WebhookTransportResponse
    {
        $this->requests[]=$request;
        $next=array_shift($this->responses);
        if ($next instanceof Throwable) { throw $next; }
        if (!is_int($next)) { throw new LogicException('No simulated response'); }
        return new WebhookTransportResponse($next,'');
    }
}

final class DeliveryAuditClock implements WebhookClockInterface
{
    public int $now=0;
    public function nowMs():int { return $this->now; }
}

final class DeliveryAuditSleeper implements WebhookSleeperInterface
{
    public array $delays=[];
    public function sleepMs(int $milliseconds):void { $this->delays[]=$milliseconds; }
}
