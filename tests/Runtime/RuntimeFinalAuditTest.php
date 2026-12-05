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
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuntimeFinalAuditTest extends TestCase
{
    private const NOW = 1700000000;

    private static function graph(array $langs = ['es','en']): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'final-runtime','root_node_id'=>-7,
            'default_lang'=>'es','allowed_langs'=>$langs,
            'nodes'=>[
                ['id'=>-7,'is_terminal'=>false],
                ['id'=>0,'is_terminal'=>false],
                ['id'=>-9,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>0,'from'=>-7,'to'=>0],
                ['id'=>-11,'from'=>0,'to'=>-7],
                ['id'=>-42,'from'=>-7,'to'=>-9],
            ],
            'conditions'=>[
                ['edge_id'=>-42,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
                ['edge_id'=>-42,'rule'=>'selected_edge','params'=>['edgeId'=>0]],
            ],
            'metadata'=>[
                ['id'=>1,'node_id'=>-7,'lang'=>'es','title'=>'Inicio'],
                ['id'=>2,'node_id'=>-9,'lang'=>'en','title'=>'End'],
            ],
            'outputs'=>[
                ['node_id'=>-9,'type'=>'content','content'=>'Common'],
                ['node_id'=>-9,'type'=>'content','content'=>'Fin','lang'=>'es'],
                ['node_id'=>-9,'type'=>'content','content'=>'End','lang'=>'en'],
            ],
        ]))->load('final-runtime');
    }

    private static function runtime(?FlowSecurityPolicy $policy = null): array
    {
        $dispatcher = new FlowEventsDispatcher();
        $clock = FixedTimeProvider::fromTimestamp(self::NOW);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher,$clock),
            new CycleBreaker($dispatcher),
            $dispatcher,
            securityPolicy:$policy,
        );
        return [
            new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,
                debugPayloadBuilder:new DebugPayloadBuilder(),timeProvider:$clock),
            $navigator,$dispatcher,
        ];
    }

    public static function languages(): iterable
    {
        yield 'graph and policy intersect'=>[['es','en'],['es'],'en','es'];
        yield 'graph unrestricted, policy restricted'=>[[],['es'],'en','es'];
        yield 'graph restricted, policy unrestricted'=>[['es'],[],'en','es'];
        yield 'policy cannot extend graph'=>[['es'],['es','en'],'en','es'];
    }

    #[DataProvider('languages')]
    public function testLanguagePolicyIsEnforcedOnAllEntrypoints(
        array $graphLangs,array $policyLangs,string $denied,string $allowed,
    ): void {
        $graph = self::graph($graphLangs);
        [$engine,,$dispatcher] = self::runtime(new FlowSecurityPolicy(allowedLangs:$policyLangs));
        $state = $engine->start($graph,$allowed,new Context(['age'=>20]))->state;
        $before = $state->toArray();
        foreach ([
            fn()=> $engine->start($graph,$denied),
            fn()=> $engine->choose($graph,$state,0,$denied),
            fn()=> $engine->resume($graph,$state,$denied),
            fn()=> $engine->getPayload($graph,$state,$denied),
        ] as $call) {
            $dispatcher->startCapture();
            try {
                $call();
                self::fail('Denied language accepted.');
            } catch (ExecKernelException $exception) {
                self::assertSame('EK-META-003',$exception->ekCode);
                self::assertSame([$allowed],$exception->context['allowed_langs']);
            } finally {
                $events = $dispatcher->stopCapture();
            }
            foreach (['engine.started','navigation.end','engine.transitioned','runtime.session_resumed','payload.build'] as $event) {
                self::assertNotContains($event,array_column($events,'event'));
            }
            self::assertSame($before,$state->toArray());
        }
        self::assertSame(0,$engine->choose($graph,$state,0,$allowed)->state->currentNodeId);
    }

    public function testNoLanguageIsAllowedWhenRestrictionsDoNotIntersect(): void
    {
        [$engine] = self::runtime(new FlowSecurityPolicy(allowedLangs:['en']));
        $graph = self::graph(['es']);
        foreach (['es','en'] as $lang) {
            try {
                $engine->start($graph,$lang);
                self::fail('Disjoint language constraints accepted.');
            } catch (ExecKernelException $e) {
                self::assertSame('EK-META-003',$e->ekCode);
                self::assertSame([],$e->context['allowed_langs']);
            }
        }
    }

    public function testResumeAndPreviewRevalidateRestoredContextUnderCurrentPolicy(): void
    {
        [$engine,$navigator,$dispatcher] = self::runtime();
        $graph = self::graph();
        $state = $engine->start($graph,'es',new Context(['age'=>20,'obsolete'=>true]))->state;
        // Simulate the policy applied by a new request after restoring a state.
        $restored = SessionState::fromArray($state->toArray());
        $navigator->setSecurityPolicy(new FlowSecurityPolicy(contextPolicy:new ContextValidationPolicy(keyWhitelist:['age'])));
        $before = $restored->toArray();
        foreach ([
            fn()=> $engine->resume($graph,$restored,'es'),
            fn()=> $engine->getPayload($graph,$restored,'es'),
            fn()=> $engine->choose($graph,$restored,0,'es'),
            fn()=> $engine->start($graph,'es',new Context(['obsolete'=>true])),
        ] as $call) {
            $dispatcher->startCapture();
            try {
                $call();
                self::fail('Invalid restored or initial context accepted.');
            } catch (ExecKernelException $exception) {
                self::assertSame('EK-SEC-CTX-001',$exception->ekCode);
            } finally {
                $events = $dispatcher->stopCapture();
            }
            foreach (['payload.build','runtime.session_resumed','engine.started','engine.transitioned'] as $event) {
                self::assertNotContains($event,array_column($events,'event'));
            }
            self::assertSame($before,$restored->toArray());
        }
        $valid = $engine->start($graph,'es',new Context(['age'=>21]))->state;
        self::assertSame($valid,$engine->resume($graph,$valid,'es')->state);
    }

    public function testIntegratedSignedSessionsCandidateAndLocalizedOutputsAreIndependent(): void
    {
        [$engine] = self::runtime();
        $graph = (new DslGraphLoader())->load((new FlowDslExporter())->export(self::graph()));
        self::assertNull($graph->graphId);
        $signer = new HmacSessionIntegritySigner('audit-only-key');
        $a = $engine->start($graph,'es',new Context(['age'=>16]),sessionId:'a')->state;
        $b = $engine->start($graph,'en',new Context(['age'=>20]),sessionId:'b')->state;
        $bBefore = $b->toArray();
        $a = $engine->choose($graph,$a,0,'es',sessionId:'a',timestamp:self::NOW+1)->state;
        $a = $engine->choose($graph,$a,-11,'es',sessionId:'a',timestamp:self::NOW+2)->state;
        $restored = SessionState::fromArray($a->toArray(),integrity:$signer,signature:$signer->sign($a));
        $before = $restored->toArray();
        $preview = $engine->getPayload($graph,$restored,'es',true,timestamp:self::NOW+3,contextUpdates:new Context(['age'=>20]));
        self::assertSame([0,-42],array_column($preview['edges'],'id'));
        self::assertSame(['blocked','available'],array_column($preview['edges'],'availability'));
        self::assertSame('cycle_blocked',$preview['edges'][0]['disabled_reason']);
        self::assertSame($before,$restored->toArray());
        self::assertSame($bBefore,$b->toArray());
        $end = $engine->choose($graph,$restored,-42,'en',new Context(['age'=>20]),sessionId:'a',timestamp:self::NOW+3);
        self::assertSame(-9,$end->state->currentNodeId);
        self::assertSame([0,-11,-42],$end->state->history->edges());
        self::assertSame([-7,0,-7,-9],$end->state->history->nodes());
        self::assertSame(['Common','End'],array_column($end->payload['outputs'],'content'));
        self::assertSame(['Common','Fin'],array_column($engine->resume($graph,$end->state,'es',timestamp:self::NOW+3)->payload['outputs'],'content'));
        self::assertSame($before,$restored->toArray());
        self::assertSame($bBefore,$b->toArray());
        self::assertSame([true,false],array_column($engine->getPayload($graph,$b,'en',timestamp:self::NOW+3)['edges'],'enabled'));
    }

    public function testBackdatedChoiceCannotCommitAfterLaterTransition(): void
    {
        [$engine,,$dispatcher] = self::runtime();
        $graph = self::graph();
        $start = $engine->start($graph,'es',new Context(['age'=>21]))->state;
        $state = $engine->choose($graph,$start,0,'es',timestamp:self::NOW+5)->state;
        $before = $state->toArray();
        $view = $engine->getPayload($graph,$state,'es',timestamp:self::NOW+4);
        self::assertSame('blocked',$view['edges'][0]['availability']);
        $dispatcher->startCapture();
        try {
            $engine->choose($graph,$state,-11,'es',new Context(['age'=>22]),timestamp:self::NOW+4);
            self::fail('Backdated transition accepted.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-VALIDATION-001',$e->ekCode);
        } finally {
            $events = $dispatcher->stopCapture();
        }
        foreach (['engine.transitioned','navigation.end','session.serialized','runtime.node_visited'] as $event) {
            self::assertNotContains($event,array_column($events,'event'));
        }
        self::assertSame($before,$state->toArray());
        self::assertSame(-7,$engine->choose($graph,$state,-11,'es',timestamp:self::NOW+5)->state->currentNodeId);
    }

    public function testVersionUpgradePolicyCannotSwitchSessionToAnotherGraph(): void
    {
        $clock = FixedTimeProvider::fromTimestamp(self::NOW);
        $graph = (new DslGraphLoader())->load('flow versioned { version "1.0.0" nodes { node 1 root {} node 2 terminal {} } edges { edge 10: 1 -> 2 {} } }');
        $other = (new DslGraphLoader())->load('flow other { version "1.0.0" nodes { node 1 root {} node 2 terminal {} } edges { edge 10: 1 -> 2 {} } }');
        [$initial] = self::runtime();
        $state = $initial->start($graph,'es')->state;
        $data = $state->toArray();
        $data['graph_version'] = '0.9.0';
        $state = SessionState::fromArray($data);
        $policy = $this->createMock(\ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface::class);
        $policy->expects(self::exactly(3))->method('resolve')->willReturn(
            \ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision::allow($other)
        );
        $dispatcher = new FlowEventsDispatcher();
        $navigator = new Navigator(new ConditionEvaluator([], $dispatcher,$clock),new CycleBreaker($dispatcher),$dispatcher);
        $engine = new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,versionUpgradePolicy:$policy,timeProvider:$clock);
        foreach ([
            fn()=> $engine->choose($graph,$state,10,'es'),
            fn()=> $engine->getPayload($graph,$state,'es'),
            fn()=> $engine->resume($graph,$state,'es'),
        ] as $call) {
            try {
                $call();
                self::fail('Upgrade switched graph identity.');
            } catch (ExecKernelException $e) {
                self::assertSame('EK-SESSION-002',$e->ekCode);
                self::assertSame('session_graph_code_mismatch',$e->context['reason']);
            }
            self::assertSame($data,$state->toArray());
        }
    }
}
