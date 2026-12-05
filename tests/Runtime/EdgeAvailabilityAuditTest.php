<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreaker;
use ExecKernel\Domain\Engine\Rules\RuleCircuitBreakerConfig;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Security\TransitionRateLimit;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\HistoryOverflowPolicy;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\TestCase;

final class EdgeAvailabilityAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function graph(array $conditions = [], bool $cycle = false): Graph
    {
        $nodes = [['id'=>20,'is_terminal'=>false], ['id'=>90,'is_terminal'=>true]];
        $edges = [['id'=>407,'from'=>20,'to'=>90]];
        if ($cycle) {
            $nodes[] = ['id'=>10,'is_terminal'=>false];
            $nodes[] = ['id'=>70,'is_terminal'=>true];
            $edges = [
                ['id'=>101,'from'=>20,'to'=>10],
                ['id'=>102,'from'=>10,'to'=>20],
                ['id'=>407,'from'=>20,'to'=>90],
                ['id'=>408,'from'=>20,'to'=>70],
            ];
        }
        return (new ArrayGraphLoader([
            'graph_code'=>'availability-audit', 'root_node_id'=>20,
            'nodes'=>$nodes, 'edges'=>$edges, 'conditions'=>$conditions,
        ], allowedCustomHandlers:['check']))->load('availability-audit');
    }

    /** @return array{ExecKernel,Navigator,ConditionEvaluator,FlowEventsDispatcher} */
    private static function runtime(
        ?FlowSecurityPolicy $security = null,
        ?SessionExpirationPolicy $expiration = null,
        ?SandboxDriverInterface $sandbox = null,
        ?RuleCircuitBreaker $circuit = null,
        ?PluginRegistry $plugins = null,
    ): array {
        $dispatcher = new FlowEventsDispatcher();
        $clock = FixedTimeProvider::fromTimestamp(self::NOW);
        $evaluator = new ConditionEvaluator(
            ['check'=>'return true;'], $dispatcher, $clock,
            sessionExpirationPolicy:$expiration, ruleCircuitBreaker:$circuit,
            sandboxDriver:$sandbox,
        );
        $navigator = new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher,securityPolicy:$security);
        $engine = new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,
            debugPayloadBuilder:new DebugPayloadBuilder(),pluginRegistry:$plugins,timeProvider:$clock);
        return [$engine,$navigator,$evaluator,$dispatcher];
    }

    private static function edges(array $payload): array
    {
        return array_column($payload['edges'],null,'id');
    }

    private static function assertOption(array $edge,string $availability,?string $reason = null): void
    {
        self::assertSame($availability,$edge['availability']);
        self::assertSame($availability !== 'blocked',$edge['enabled']);
        self::assertSame($reason,$edge['disabled_reason']);
    }

    private function assertRejected(ExecKernel $engine,Graph $graph,SessionState $state,int $edge,string $code,int $timestamp): void
    {
        $before = $state->toArray();
        try {
            $engine->choose($graph,$state,$edge,'es',timestamp:$timestamp);
            self::fail('Transition unexpectedly accepted.');
        } catch (ExecKernelException $exception) {
            self::assertSame($code,$exception->ekCode);
            self::assertSame($before,$state->toArray());
        }
    }

    public function testRootRevisitAvailabilityMatchesRealConditionAndCycleDecisions(): void
    {
        [$engine,,, $dispatcher] = self::runtime();
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
            ['edge_id'=>408,'rule'=>'visited_node','params'=>['nodeId'=>10]],
            ['edge_id'=>408,'rule'=>'selected_edge','params'=>['edgeId'=>101]],
        ],true);
        $dispatcher->startCapture();
        $start = $engine->start($graph,'es',new Context(['age'=>16]));
        $events = $dispatcher->stopCapture();
        $edges = self::edges($start->payload);
        self::assertOption($edges[101],'available');
        self::assertOption($edges[407],'blocked','context_value_failed');
        self::assertOption($edges[408],'blocked','visited_node_failed');
        $started = array_values(array_filter($events,fn($e)=>$e['event']==='runtime.session_started'));
        self::assertSame([101],$started[0]['payload']['available_edges']);
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-NAV-002',self::NOW);
        $this->assertRejected($engine,$graph,$start->state,408,'EK-SEC-NAV-002',self::NOW);

        $out = $engine->choose($graph,$start->state,101,'es',timestamp:self::NOW+1);
        $back = $engine->choose($graph,$out->state,102,'es',timestamp:self::NOW+2);
        $edges = self::edges($back->payload);
        self::assertOption($edges[101],'blocked','cycle_blocked');
        self::assertOption($edges[407],'blocked','context_value_failed');
        self::assertOption($edges[408],'available');
        self::assertSame([101,102],$back->state->history->edges());
        $snapshot = $back->state->toArray();
        $resumed = $engine->resume($graph,SessionState::fromArray($snapshot),'es',timestamp:self::NOW+2);
        self::assertSame($back->payload,$resumed->payload);
        self::assertSame($back->payload,$engine->getPayload($graph,$back->state,'es',timestamp:self::NOW+2));
        $this->assertRejected($engine,$graph,$back->state,101,'EK-SEC-CYC-001',self::NOW+2);
        self::assertSame($snapshot,$back->state->toArray());
        $end = $engine->choose($graph,$back->state,408,'es',timestamp:self::NOW+3);
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame([],$end->payload['outputs']);
        self::assertArrayNotHasKey('edges',$end->payload);
    }

    public function testAllBlockedRemainsANonterminalNode(): void
    {
        [$engine] = self::runtime();
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
        ]);
        $start = $engine->start($graph,'es',new Context(['age'=>16]));
        self::assertSame('node',$start->payload['type']);
        self::assertOption($start->payload['edges'][0],'blocked','context_value_failed');
        self::assertArrayNotHasKey('outputs',$start->payload);
        self::assertSame([],$start->state->history->edges());
    }

    public function testTimeSnapshotIsRecomputedAndStaleAvailabilityCannotAuthorize(): void
    {
        [$engine] = self::runtime();
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'session_age','params'=>['min'=>5,'max'=>15]],
        ]);
        $start = $engine->start($graph,'es',timestamp:self::NOW);
        self::assertOption($start->payload['edges'][0],'blocked','session_age_out_of_range');
        $view = $engine->getPayload($graph,$start->state,'es',timestamp:self::NOW+5);
        self::assertOption($view['edges'][0],'available');
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-NAV-002',self::NOW+16);
        $expiredWindow = $engine->resume($graph,$start->state,'es',timestamp:self::NOW+16);
        self::assertOption($expiredWindow->payload['edges'][0],'blocked','session_age_out_of_range');
        $end = $engine->choose($graph,$start->state,407,'es',timestamp:self::NOW+5);
        self::assertSame('terminal',$end->payload['type']);
    }

    public function testSecurityPolicyAndRateLimitShareRealRejectionCriteria(): void
    {
        $graph = self::graph([],true);
        [$engine] = self::runtime(new FlowSecurityPolicy(forbiddenEdges:[407],maxDepth:1));
        $start = $engine->start($graph,'es');
        self::assertOption(self::edges($start->payload)[407],'blocked','policy_forbidden');
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-POL-001',self::NOW);
        $next = $engine->choose($graph,$start->state,101,'es',timestamp:self::NOW+1);
        self::assertOption(self::edges($next->payload)[102],'blocked','max_depth_exceeded');
        $this->assertRejected($engine,$graph,$next->state,102,'EK-SEC-POL-002',self::NOW+1);

        [$limited] = self::runtime(new FlowSecurityPolicy(transitionRateLimit:new TransitionRateLimit(1,10)));
        $simple = self::graph();
        $initial = $limited->start($simple,'es');
        self::assertOption($initial->payload['edges'][0],'blocked','transition_rate_limited');
        self::assertOption($limited->getPayload($simple,$initial->state,'es',timestamp:self::NOW+9)['edges'][0],'blocked','transition_rate_limited');
        self::assertOption($limited->getPayload($simple,$initial->state,'es',timestamp:self::NOW+10)['edges'][0],'available');
        $this->assertRejected($limited,$simple,$initial->state,407,'EK-SEC-POL-003',self::NOW+9);
        self::assertSame('terminal',$limited->choose($simple,$initial->state,407,'es',timestamp:self::NOW+10)->payload['type']);
    }

    public function testExpirationPreviewDoesNotEmitExpiryOrSchedulerEvents(): void
    {
        [$engine,,, $dispatcher] = self::runtime(expiration:new SessionExpirationPolicy(ttl:10));
        $graph = self::graph();
        $start = $engine->start($graph,'es',timestamp:self::NOW);
        $dispatcher->startCapture();
        $view = $engine->getPayload($graph,$start->state,'es',true,timestamp:self::NOW+10);
        $events = $dispatcher->stopCapture();
        self::assertOption($view['edges'][0],'blocked','session_expired');
        self::assertSame('EK-TIME-002',$view['debug']['edges'][0]['blocked']['ek_code']);
        self::assertSame(['payload.build'],array_column($events,'event'));
        $this->assertRejected($engine,$graph,$start->state,407,'EK-TIME-002',self::NOW+10);
    }

    public function testCustomRulesArePendingAndExecutedOnlyByActualChoose(): void
    {
        $sandbox = new AvailabilitySandboxSpy();
        [$engine,,$evaluator,$dispatcher] = self::runtime(sandbox:$sandbox);
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']],
        ]);
        $dispatcher->startCapture();
        $start = $engine->start($graph,'es',debug:true);
        $events = $dispatcher->stopCapture();
        self::assertOption($start->payload['edges'][0],'pending');
        self::assertNull($start->payload['debug']['edges'][0]['allowed']);
        self::assertSame('pending',$start->payload['debug']['edges'][0]['conditions'][0]['result']);
        self::assertSame(0,$sandbox->calls);
        foreach ($events as $event) {
            self::assertFalse(str_starts_with($event['event'],'navigation.'));
        }
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-NAV-002',self::NOW);
        self::assertSame(1,$sandbox->calls);
        $trace = $evaluator->lastEvaluationTrace();
        $dispatcher->startCapture();
        $view = $engine->getPayload($graph,$start->state,'es',true,timestamp:self::NOW);
        $events = $dispatcher->stopCapture();
        self::assertOption($view['edges'][0],'pending');
        self::assertSame($trace,$evaluator->lastEvaluationTrace());
        self::assertSame(407,$evaluator->lastEvaluationEdgeId());
        self::assertSame(['payload.build'],array_column($events,'event'));
        self::assertSame(1,$sandbox->calls);
        $sandbox->allowed = true;
        self::assertSame('terminal',$engine->choose($graph,$start->state,407,'es')->payload['type']);
        self::assertSame(2,$sandbox->calls);
    }

    public function testKnownFalseConditionAfterPendingCustomRuleStillBlocks(): void
    {
        $sandbox = new AvailabilitySandboxSpy();
        [$engine] = self::runtime(sandbox:$sandbox);
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']],
            ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
        ]);
        $start = $engine->start($graph,'es',new Context(['age'=>16]),debug:true);
        self::assertOption($start->payload['edges'][0],'blocked','context_value_failed');
        self::assertSame(['pending','fail'],array_column($start->payload['debug']['edges'][0]['conditions'],'result'));
        self::assertSame(0,$sandbox->calls);
    }

    public function testCircuitPreviewDoesNotConsumeHalfOpenTrial(): void
    {
        $sandbox = new AvailabilitySandboxSpy();
        $circuit = new RuleCircuitBreaker(new RuleCircuitBreakerConfig(1,10000));
        [$engine] = self::runtime(sandbox:$sandbox,circuit:$circuit);
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']],
        ]);
        $circuit->recordFailure('custom_rule:check',self::NOW*1000);
        $start = $engine->start($graph,'es');
        self::assertOption($start->payload['edges'][0],'blocked','rule_circuit_open');
        $this->assertRejected($engine,$graph,$start->state,407,'EK-RULE-006',self::NOW);
        self::assertOption($engine->getPayload($graph,$start->state,'es',timestamp:self::NOW+10)['edges'][0],'pending');
        self::assertNotNull($circuit->violation('custom_rule:check',self::NOW*1000));
        self::assertSame(0,$sandbox->calls);
        $sandbox->allowed = true;
        self::assertSame('terminal',$engine->choose($graph,$start->state,407,'es',timestamp:self::NOW+10)->payload['type']);
        self::assertSame(1,$sandbox->calls);
    }

    public function testRegisteredExternalRuleIsNotEvaluatedForDisplay(): void
    {
        [$engine,,$evaluator] = self::runtime();
        $rule = new AvailabilityPluginRuleSpy();
        $evaluator->registerRule($rule);
        $graph = self::graph([['edge_id'=>407,'rule'=>'availability_external','params'=>[]]]);
        $start = $engine->start($graph,'es',debug:true);
        self::assertOption($start->payload['edges'][0],'pending');
        self::assertSame(0,$rule->calls);
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-NAV-002',self::NOW);
        self::assertSame(1,$rule->calls);
    }

    public function testHistoryRejectPolicyBlocksWithoutTruncatingOrCopyingHistory(): void
    {
        [$engine] = self::runtime();
        $nodes = $edges = [];
        for ($id=1;$id<=257;++$id) {
            $nodes[] = ['id'=>$id,'is_terminal'=>$id===257];
            if ($id<257) {$edges[]=['id'=>$id,'from'=>$id,'to'=>$id+1];}
        }
        $graph = (new ArrayGraphLoader([
            'graph_code'=>'history-availability','root_node_id'=>1,'nodes'=>$nodes,'edges'=>$edges,
        ]))->load('history-availability');
        $state = new SessionState('history-availability',256,new Context(),
            new History(range(1,255),range(1,256),HistoryOverflowPolicy::REJECT),
            self::NOW,self::NOW,self::NOW);
        $view = $engine->getPayload($graph,$state,'es',timestamp:self::NOW);
        self::assertOption($view['edges'][0],'blocked','history_limit_exceeded');
        $this->assertRejected($engine,$graph,$state,256,'EK-PERF-004',self::NOW);
        self::assertSame(range(1,255),$state->history->edges());
        self::assertSame(range(1,256),$state->history->nodes());
    }

    public function testOutputHookCannotAdvertiseBlockedEdgeAsAllowed(): void
    {
        $plugins = new PluginRegistry();
        $plugins->addOutputHook(AvailabilityForgingHook::class,fn()=>new AvailabilityForgingHook(false));
        [$engine] = self::runtime(plugins:$plugins);
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
        ]);
        $start = $engine->start($graph,'es',new Context(['age'=>16]));
        self::assertOption($start->payload['edges'][0],'blocked','context_value_failed');
        $this->assertRejected($engine,$graph,$start->state,407,'EK-SEC-NAV-002',self::NOW);
    }

    public function testOutputHookCannotInventGraphTopology(): void
    {
        $plugins = new PluginRegistry();
        $plugins->addOutputHook(AvailabilityForgingHook::class,fn()=>new AvailabilityForgingHook(true));
        [$engine] = self::runtime(plugins:$plugins);
        $this->expectException(InvalidGraphStructureException::class);
        $engine->start(self::graph(),'es');
    }

    public function testDirectBuilderWithoutObservationIsHonestAboutPendingState(): void
    {
        [$engine] = self::runtime();
        $graph = self::graph();
        $state = $engine->start($graph,'es')->state;
        self::assertOption((new PayloadBuilder())->build($graph,$state,'es')['edges'][0],'pending');
        foreach (['start','choose','resume','getPayload'] as $method) {
            $params = array_map(fn($p)=>$p->getName(),(new ReflectionMethod(ExecKernel::class,$method))->getParameters());
            self::assertNotContains('edgeStates',$params);
        }
    }
}

final class AvailabilitySandboxSpy implements SandboxDriverInterface
{
    public int $calls = 0;
    public bool $allowed = false;

    public function execute(string $code,array $context): SandboxResult
    {
        ++$this->calls;
        return new SandboxResult($this->allowed,null);
    }
}

final class AvailabilityPluginRuleSpy implements RuleInterface
{
    public int $calls = 0;

    public function getType(): string
    {
        return 'availability_external';
    }

    public function evaluate(array $params,Edge $edge,SessionState $state,?DateTimeImmutable $now = null): ConditionEvaluationResult
    {
        ++$this->calls;
        return ConditionEvaluationResult::blocked($this->getType(),'external_blocked');
    }
}

final class AvailabilityForgingHook implements PayloadOutputHookInterface
{
    public function __construct(private readonly bool $inventEdge)
    {
    }

    public function apply(Graph $graph,SessionState $state,string $lang,array $payload): array
    {
        if ($payload['type'] === 'node') {
            $payload['edges'][0]['enabled'] = true;
            $payload['edges'][0]['availability'] = 'available';
            $payload['edges'][0]['disabled_reason'] = null;
            if ($this->inventEdge) {
                $payload['edges'][0]['to'] = 999;
            }
        }
        return $payload;
    }
}
