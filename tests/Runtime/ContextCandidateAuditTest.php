<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\FlowSecurityPolicy;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayMode;
use ExecKernel\Replay\ReplayRequest;
use ExecKernel\Replay\ReplayStep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContextCandidateAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function graph(?array $conditions = null, bool $cycle = false): Graph
    {
        $nodes = [['id'=>20,'is_terminal'=>false],['id'=>90,'is_terminal'=>true]];
        $edges = [['id'=>407,'from'=>20,'to'=>90]];
        if ($cycle) {
            $nodes[] = ['id'=>10,'is_terminal'=>false];
            $edges[] = ['id'=>101,'from'=>20,'to'=>10];
            $edges[] = ['id'=>102,'from'=>10,'to'=>20];
        }
        return (new ArrayGraphLoader([
            'graph_code'=>'candidate-audit','root_node_id'=>20,
            'nodes'=>$nodes,'edges'=>$edges,
            'conditions'=>$conditions ?? [
                ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
            ],
        ], allowedCustomHandlers:['check']))->load('candidate-audit');
    }

    /** @return array{ExecKernel,Navigator,ConditionEvaluator,FlowEventsDispatcher} */
    private static function runtime(?FlowSecurityPolicy $policy = null, ?SandboxDriverInterface $sandbox = null): array
    {
        $dispatcher = new FlowEventsDispatcher();
        $clock = FixedTimeProvider::fromTimestamp(self::NOW);
        $evaluator = new ConditionEvaluator(['check'=>'return true;'], $dispatcher, $clock,sandboxDriver:$sandbox);
        $navigator = new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher,securityPolicy:$policy);
        return [
            new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,debugPayloadBuilder:new DebugPayloadBuilder(),timeProvider:$clock),
            $navigator,$evaluator,$dispatcher,
        ];
    }

    public static function ageCases(): iterable
    {
        yield '16 to 20' => [16,20,true];
        yield '20 to 16' => [20,16,false];
        yield '16 unchanged' => [16,null,false];
        yield '20 unchanged' => [20,null,true];
        yield 'missing answer provided' => [null,18,true];
        yield 'missing answer stays absent' => [null,null,false];
    }

    #[DataProvider('ageCases')]
    public function testPreviewAndChoiceUseSameCandidateAndCommitOnlyOnSuccess(?int $old, ?int $new, bool $allowed): void
    {
        [$engine,,$evaluator,$dispatcher] = self::runtime();
        $graph = self::graph();
        $original = $old === null ? ['channel'=>'web'] : ['channel'=>'web','age'=>$old];
        $start = $engine->start($graph,'es',new Context($original));
        $before = $start->state->toArray();
        $updates = $new === null ? null : new Context(['age'=>$new]);
        $trace = $evaluator->lastEvaluationTrace();
        $dispatcher->startCapture();
        $view = $engine->getPayload($graph,$start->state,'es',true,timestamp:self::NOW+1,contextUpdates:$updates);
        $events = $dispatcher->stopCapture();

        self::assertSame('node',$view['type']);
        self::assertSame(20,$view['node_id']);
        self::assertSame($allowed,$view['edges'][0]['enabled']);
        self::assertSame($allowed ? 'available' : 'blocked',$view['edges'][0]['availability']);
        self::assertSame($allowed,$view['debug']['edges'][0]['allowed']);
        self::assertSame(['payload.build'],array_column($events,'event'));
        self::assertSame($trace,$evaluator->lastEvaluationTrace());
        self::assertSame($before,$start->state->toArray());
        self::assertSame($start->payload,$engine->getPayload($graph,$start->state,'es',timestamp:self::NOW+1));

        if ($allowed) {
            $end = $engine->choose($graph,$start->state,407,'es',$updates,timestamp:self::NOW+1);
            self::assertSame('terminal',$end->payload['type']);
            self::assertSame($new ?? $old,$end->state->context->get('age'));
            self::assertSame('web',$end->state->context->get('channel'));
            self::assertSame([407],$end->state->history->edges());
            self::assertSame([20,90],$end->state->history->nodes());
            self::assertSame(self::NOW,$end->state->createdAt);
            self::assertSame(self::NOW+1,$end->state->updatedAt);
            self::assertSame(self::NOW+1,$end->state->lastTransitionAt);
        } else {
            $dispatcher->startCapture();
            try {
                $engine->choose($graph,$start->state,407,'es',$updates,timestamp:self::NOW+1);
                self::fail('Expected blocked candidate.');
            } catch (ExecKernelException $exception) {
                self::assertSame('EK-SEC-NAV-002',$exception->ekCode);
            } finally {
                $events = $dispatcher->stopCapture();
            }
            foreach (['navigation.end','engine.transitioned','session.serialized','runtime.node_visited','terminal.reached'] as $event) {
                self::assertNotContains($event,array_column($events,'event'));
            }
        }
        self::assertSame($before,$start->state->toArray());
    }

    public function testCandidateDoesNotPretendTheEdgeOrDestinationWasAlreadyVisited(): void
    {
        [$engine,$navigator] = self::runtime();
        $graph = self::graph([
            ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
            ['edge_id'=>407,'rule'=>'selected_edge','params'=>['edgeId'=>407,'expected'=>false]],
            ['edge_id'=>407,'rule'=>'visited_node','params'=>['nodeId'=>90,'expected'=>false]],
        ]);
        $state = $engine->start($graph,'es',new Context(['age'=>16]))->state;
        $updates = new Context(['age'=>21]);
        $candidate = $navigator->prepareContextCandidate($state,$updates);
        $before = $state->toArray();
        $expected = $before;
        $expected['context']['age'] = 21;
        self::assertSame($expected,$candidate->toArray());
        self::assertSame($state->history,$candidate->history);
        self::assertNotSame($state,$candidate);
        self::assertSame('available',$engine->getPayload($graph,$state,'es',contextUpdates:$updates)['edges'][0]['availability']);
        $end = $engine->choose($graph,$state,407,'es',$updates,timestamp:self::NOW+5);
        self::assertSame(90,$end->state->currentNodeId);
        self::assertSame([407],$end->state->history->edges());
        self::assertSame($before,$state->toArray());
    }

    public function testSandboxSeesCandidateOnlyWhenActuallyChoosing(): void
    {
        $sandbox = new CandidateSandboxSpy();
        [$engine] = self::runtime(sandbox:$sandbox);
        $graph = self::graph([['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']]]);
        $state = $engine->start($graph,'es',new Context(['age'=>16,'channel'=>'web']))->state;
        $before = $state->toArray();
        $updates = new Context(['age'=>21]);
        $view = $engine->getPayload($graph,$state,'es',contextUpdates:$updates);
        self::assertSame('pending',$view['edges'][0]['availability']);
        self::assertSame([],$sandbox->inputs);
        $end = $engine->choose($graph,$state,407,'es',$updates,timestamp:self::NOW+1);
        self::assertCount(1,$sandbox->inputs);
        self::assertSame(['age'=>21,'channel'=>'web'],$sandbox->inputs[0]['context']);
        self::assertSame(20,$sandbox->inputs[0]['node']['id']);
        self::assertSame(21,$end->state->context->get('age'));
        self::assertSame($before,$state->toArray());
    }

    public function testMergedEntryBudgetIsValidatedBeforeAnyRuleOrSandbox(): void
    {
        $sandbox = new CandidateSandboxSpy();
        [$engine,,$evaluator,$dispatcher] = self::runtime(sandbox:$sandbox);
        $graph = self::graph([['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']]]);
        $values = ['age'=>21];
        for ($i=0;$i<127;++$i) {
            $values['k'.$i] = $i;
        }
        $state = $engine->start($graph,'es',new Context($values))->state;
        $this->assertInvalidCandidate($engine,$graph,$state,new Context(['extra'=>true]),'EK-PERF-003',$dispatcher);
        self::assertSame([],$sandbox->inputs);
        self::assertSame([],$evaluator->lastEvaluationTrace());
    }

    public function testSerializedStateBudgetRejectsCandidateBeforeAnyRule(): void
    {
        $sandbox = new CandidateSandboxSpy();
        [$engine,,,$dispatcher] = self::runtime(new FlowSecurityPolicy(maxSessionStateSize:1024),$sandbox);
        $graph = self::graph([['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']]]);
        $state = $engine->start($graph,'es',new Context(['age'=>21]))->state;
        $this->assertInvalidCandidate($engine,$graph,$state,new Context(['extra'=>str_repeat('x',2048)]),'EK-SEC-POL-004',$dispatcher);
        self::assertSame([],$sandbox->inputs);
    }

    public function testFinalStateBudgetRejectsBeforeSuccessEventsEvenWhenCandidateFits(): void
    {
        $graph = self::graph();
        [$unlimited] = self::runtime();
        $state = $unlimited->start($graph,'es',new Context(['age'=>21]))->state;
        $limit = strlen(json_encode($state->toArray(),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
        [$engine,,,$dispatcher] = self::runtime(new FlowSecurityPolicy(maxSessionStateSize:$limit));
        $before = $state->toArray();
        $dispatcher->startCapture();
        try {
            $engine->choose($graph,$state,407,'es',timestamp:self::NOW+1);
            self::fail('Expected final state size rejection.');
        } catch (ExecKernelException $exception) {
            self::assertSame('EK-SEC-POL-004',$exception->ekCode);
        } finally {
            $events = $dispatcher->stopCapture();
        }
        foreach (['session.serialized','navigation.session.updated','navigation.end','engine.transitioned','runtime.node_visited'] as $event) {
            self::assertNotContains($event,array_column($events,'event'));
        }
        self::assertSame($before,$state->toArray());
    }

    public function testEnginePolicyRevalidatesUpdatesForBothViewAndChoice(): void
    {
        $sandbox = new CandidateSandboxSpy();
        $policy = new FlowSecurityPolicy(contextPolicy:new ContextValidationPolicy(keyWhitelist:['age']));
        [$engine,,,$dispatcher] = self::runtime($policy,$sandbox);
        $graph = self::graph([['edge_id'=>407,'rule'=>'custom_rule','params'=>['handler'=>'check']]]);
        $state = $engine->start($graph,'es',new Context(['age'=>21]))->state;
        $this->assertInvalidCandidate($engine,$graph,$state,new Context(['not_allowed'=>true]),'EK-SEC-CTX-001',$dispatcher);
        self::assertSame([],$sandbox->inputs);
    }

    private function assertInvalidCandidate(
        ExecKernel $engine,Graph $graph,SessionState $state,Context $updates,string $code,FlowEventsDispatcher $dispatcher,
    ): void {
        $before = $state->toArray();
        foreach ([
            fn()=> $engine->getPayload($graph,$state,'es',contextUpdates:$updates),
            fn()=> $engine->choose($graph,$state,407,'es',$updates),
        ] as $call) {
            $dispatcher->startCapture();
            try {
                $call();
                self::fail('Invalid candidate accepted.');
            } catch (ExecKernelException $exception) {
                self::assertSame($code,$exception->ekCode);
            } finally {
                $events = $dispatcher->stopCapture();
            }
            foreach (array_column($events,'event') as $event) {
                self::assertFalse(str_starts_with($event,'navigation.condition'));
                self::assertNotContains($event,['navigation.end','engine.transitioned','session.serialized','runtime.node_visited']);
            }
            self::assertSame($before,$state->toArray());
        }
    }

    public function testExistingMergeIsReplacementByKeyNotRecursive(): void
    {
        $policy = new FlowSecurityPolicy(contextPolicy:new ContextValidationPolicy(allowArrays:true));
        [$engine] = self::runtime($policy);
        $graph = self::graph([]);
        $contextPolicy = $policy->contextPolicy();
        $state = $engine->start($graph,'es',new Context(['details'=>['a'=>1,'b'=>2],'flag'=>true],$contextPolicy))->state;
        $before = $state->toArray();
        $updates = new Context(['details'=>['a'=>3],'flag'=>false],$contextPolicy);
        $end = $engine->choose($graph,$state,407,'es',$updates);
        self::assertSame(['details'=>['a'=>3],'flag'=>false],$end->state->context->all());
        self::assertSame($before,$state->toArray());
    }

    public function testCycleRejectionDoesNotConsolidateCandidate(): void
    {
        [$engine] = self::runtime();
        $graph = self::graph(cycle:true);
        $initial = $engine->start($graph,'es',new Context(['age'=>21]));
        $step = $engine->choose($graph,$initial->state,101,'es');
        $back = $engine->choose($graph,$step->state,102,'es');
        $before = $back->state->toArray();
        $updates = new Context(['age'=>99]);
        try {
            $engine->choose($graph,$back->state,101,'es',$updates);
            self::fail('Expected cycle rejection.');
        } catch (ExecKernelException $exception) {
            self::assertSame('EK-SEC-CYC-001',$exception->ekCode);
        }
        self::assertSame($before,$back->state->toArray());
    }

    public function testReevaluationReplayUsesRecordedContextDiffBeforeRules(): void
    {
        [,$navigator] = self::runtime();
        $graph = self::graph();
        $replay = new ReplayEngine($navigator);
        $request = new ReplayRequest(
            mode:ReplayMode::REEVALUATION,
            initialNodeId:20,
            initialContext:['age'=>16],
            initialTimestamp:self::NOW,
            steps:[new ReplayStep(0,20,90,407,[407],['age'=>21],self::NOW+1,[
                ['edge_id'=>407,'rule'=>'context_value','result'=>true,'details'=>[
                    'input'=>['key'=>'age','operator'=>'>=','value'=>18],
                    'actual'=>21,'reason'=>null,'ek_code'=>null,'context'=>[],'duration_ms'=>0.0,
                ]],
            ])],
            graph:$graph,graphCode:$graph->graphCode,engineVersion:'1.0.0',
        );
        $result = $replay->replay($request);
        self::assertSame(90,$result->finalNodeId);
        self::assertSame(['age'=>21],$result->finalContext);
        self::assertFalse($result->divergenceReport->hasDivergences());
    }
}

final class CandidateSandboxSpy implements SandboxDriverInterface
{
    public array $inputs = [];

    public function execute(string $code, array $context): SandboxResult
    {
        $this->inputs[] = $context;
        return new SandboxResult(($context['context']['age'] ?? 0) >= 18,null);
    }
}
