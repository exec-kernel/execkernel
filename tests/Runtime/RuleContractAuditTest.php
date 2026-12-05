<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ImporterMalformedSchemaException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\Factory\RuleFactory;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleContractAuditTest extends TestCase
{
    private const NOW=1746273600;

    private static function loader(array $rules,bool $strict=false): ArrayGraphLoader
    {
        return new ArrayGraphLoader([
            'graph_code'=>'rule-contract','root_node_id'=>0,'strict_validation'=>$strict,
            'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-2,'is_terminal'=>true]],
            'edges'=>[['id'=>-10,'from'=>0,'to'=>-2]],
            'labels'=>[['edge_id'=>-10,'lang'=>'es','text'=>'Continuar']],
            'metadata'=>[['id'=>1,'node_id'=>0,'lang'=>'es','title'=>'Inicio'],['id'=>2,'node_id'=>-2,'lang'=>'es','title'=>'Fin']],
            'conditions'=>array_map(static fn(array $r):array=>['edge_id'=>-10]+$r,$rules),
        ],allowedCustomHandlers:['check']);
    }

    private static function rule(string $rule,array $params): array
    {
        return ['rule'=>$rule,'params'=>$params];
    }

    private static function engine(?RuleAuditSandbox $sandbox=null,?RuleAuditPlugin $plugin=null,?FlowEventsDispatcher $dispatcher=null): ExecKernel
    {
        $clock=FixedTimeProvider::fromTimestamp(self::NOW);
        $dispatcher??=new FlowEventsDispatcher();
        $evaluator=new ConditionEvaluator(['check'=>'return true;'],$dispatcher,$clock,
            new DateTimeEvaluator('Europe/Madrid'),sandboxDriver:$sandbox);
        if ($plugin!==null) {
            $evaluator->registerRule($plugin);
        }
        $navigator=new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher);
        return new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,
            debugPayloadBuilder:new DebugPayloadBuilder(),timeProvider:$clock);
    }

    public static function malformed(): iterable
    {
        yield 'visited fractional'=>['visited_node',['nodeId'=>0.5],'EK-RULE-002'];
        yield 'visited numeric string'=>['visited_node',['nodeId'=>'0'],'EK-RULE-002'];
        yield 'visited conflicting aliases'=>['visited_node',['nodeId'=>0,'node_id'=>-2],'EK-RULE-002'];
        yield 'selected bad flag'=>['selected_edge',['edgeId'=>-10,'expected'=>'false'],'EK-RULE-002'];
        yield 'selected invalid bool alias'=>['selected_edge',['edgeId'=>-10,'expected'=>2],'EK-RULE-002'];
        yield 'missing comparison'=>['context_value',['key'=>'age','operator'=>'=='],'EK-RULE-002'];
        yield 'conflicting operator'=>['context_value',['key'=>'age','operator'=>'>','op'=>'<','value'=>18],'EK-RULE-002'];
        yield 'invalid numeric target'=>['context_value',['key'=>'age','operator'=>'>','value'=>'foo'],'EK-RULE-002'];
        yield 'non-finite numeric target'=>['context_value',['key'=>'age','operator'=>'>','value'=>'1e999'],'EK-RULE-002'];
        yield 'membership map'=>['context_value',['key'=>'age','operator'=>'in','value'=>['age'=>18]],'EK-RULE-002'];
        yield 'missing custom args shape'=>['custom_rule',['handler'=>'check','args'=>'bad'],'EK-RULE-002'];
        yield 'empty absolute'=>['absolute',[],'EK-RULE-002'];
        yield 'invalid date equals'=>['date_equals',['value'=>'tomorrow'],'EK-RULE-002'];
        yield 'invalid date before'=>['date_before',['date'=>'2025-02-30'],'EK-RULE-002'];
        yield 'invalid date after'=>['date_after',['value'=>'2025-05-01','datetime'=>'2025-05-02'],'EK-RULE-002'];
        yield 'wrong range bound type'=>['date_range',['start_date'=>123],'EK-RULE-002'];
        yield 'invalid clock'=>['time_range',['end_time'=>'24:01'],'EK-RULE-002'];
        yield 'invalid weekday'=>['weekday',['weekdays'=>['funday']],'EK-RULE-002'];
        yield 'negative age'=>['session_age',['min'=>-1],'EK-RULE-002'];
        yield 'age aliases conflict'=>['session_age',['min'=>1,'min_session_age'=>2],'EK-RULE-002'];
        yield 'inverted composite age'=>['time_window',['min_session_age'=>20,'max_session_age'=>10],'EK-VALIDATION-001'];
        yield 'window metadata only'=>['time_window',['window_id'=>'only-metadata'],'EK-RULE-002'];
        yield 'invalid cron'=>['cron',['expression'=>'not cron'],'EK-VALIDATION-001'];
        yield 'relative time target'=>['time',['operator'=>'after','source'=>'now','target'=>'tomorrow'],'EK-RULE-002'];
        yield 'time source whitespace'=>['time',['operator'=>'after','source'=>'context[ ]','target'=>0],'EK-RULE-002'];
        yield 'time target map'=>['time',['operator'=>'between','source'=>'now','target'=>['a'=>0,'b'=>1]],'EK-RULE-002'];
        yield 'age duration negative'=>['time',['operator'=>'older_than','source'=>'session_start','target'=>-1],'EK-RULE-002'];
        yield 'age duration overflow'=>['time',['operator'=>'younger_than','source'=>'session_start','target'=>'999999999999999999999999999'],'EK-RULE-002'];
        yield 'unknown parameter'=>['weekday',['weekdays'=>['monday'],'typo'=>true],'EK-RULE-002'];
    }

    #[DataProvider('malformed')]
    public function testStrictRejectsFlexibleDiagnosesAndRuntimeBlocksBeforeExternalRule(string $rule,array $params,string $code): void
    {
        $rules=[self::rule('custom_rule',['handler'=>'check']),self::rule($rule,$params)];
        try {
            self::loader($rules,true)->load('rule-contract');
            self::fail('Strict accepted malformed rule.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-SEC-LOD-001',$e->ekCode);
            self::assertSame($code,$e->context['ek_code']);
        }
        $loader=self::loader($rules);
        $graph=$loader->load('rule-contract');
        $warnings=$loader->validationResult()->toArray();
        self::assertContains('condition_parameters',array_column($warnings,'rule'));
        self::assertSame($params,$graph->conditionsByEdge[-10][1]->params);

        $sandbox=new RuleAuditSandbox();
        $engine=self::engine($sandbox);
        $start=$engine->start($graph,'es',new Context(['age'=>18]),debug:true);
        $before=$start->state->toArray();
        self::assertFalse($start->payload['edges'][0]['enabled']);
        self::assertSame('blocked',$start->payload['edges'][0]['availability']);
        self::assertSame($code,$start->payload['debug']['edges'][0]['blocked']['ek_code']);
        try {
            $engine->choose($graph,$start->state,-10,'es');
            self::fail('Malformed rule was executable.');
        } catch (ExecKernelException $e) {
            self::assertSame($code,$e->ekCode);
        }
        self::assertSame(0,$sandbox->calls);
        self::assertSame($before,$start->state->toArray());
    }

    public static function contradictions(): iterable
    {
        $c=fn(string $op,mixed $v)=>self::rule('context_value',['key'=>'age','operator'=>$op,'value'=>$v]);
        yield 'strict equalities'=>[[$c('==',18),$c('==','18')]];
        yield 'not exists and comparison'=>[[self::rule('context_value',['key'=>'age','operator'=>'not_exists']),$c('!=',null)]];
        yield 'finite domain exhausted'=>[[$c('in',[18,19]),$c('not_in',[18,19])]];
        yield 'empty membership'=>[[$c('in',[])]];
        yield 'finite intersection'=>[[$c('in',[18,19]),$c('in',[20,21])]];
        yield 'finite domain numeric'=>[[$c('in',[18,19]),$c('>',19)]];
        yield 'numeric interval'=>[[$c('>',20),$c('<=',20)]];
        yield 'contains inverse'=>[[$c('contains','x'),$c('not_contains','x')]];
        yield 'visited opposite'=>[[self::rule('visited_node',['node_id'=>0]),self::rule('visited_node',['nodeId'=>0,'expected'=>false])]];
        yield 'selected opposite'=>[[self::rule('selected_edge',['edge_id'=>-10]),self::rule('selected_edge',['edgeId'=>-10,'expected'=>false])]];
        yield 'disjoint weekdays'=>[[self::rule('weekday',['weekdays'=>['monday']]),self::rule('time_window',['weekdays'=>['friday']])]];
        yield 'night vs noon'=>[[self::rule('time_range',['start_time'=>'22:00','end_time'=>'06:00']),self::rule('time_window',['start_time'=>'11:00','end_time'=>'14:00'])]];
        yield 'disjoint ages'=>[[self::rule('session_age',['min'=>30]),self::rule('time_window',['max_session_age'=>20])]];
        yield 'civil date conflict'=>[[self::rule('date_after',['value'=>'2025-05-10']),self::rule('date_range',['end_date'=>'2025-05-09'])]];
        yield 'absolute exact offsets'=>[[self::rule('absolute',['after'=>'2025-05-03T12:00:00Z','before'=>'2025-05-03T13:00:00+02:00'])]];
        yield 'strict instant equal boundary'=>[[self::rule('time',['operator'=>'after','source'=>'now','target'=>self::NOW]),self::rule('date_before',['value'=>'2025-05-03T12:00:00Z'])]];
    }

    #[DataProvider('contradictions')]
    public function testProvableConjunctionsAreRejectedInStrictModeAndWarnInFlexible(array $rules): void
    {
        try {
            self::loader($rules,true)->load('rule-contract');
            self::fail('Strict accepted a proven contradiction.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-SEC-LOD-001',$e->ekCode);
            self::assertArrayHasKey('range',$e->context);
        }
        $loader=self::loader($rules);
        $graph=$loader->load('rule-contract');
        self::assertContains('dead_edge',array_column($loader->validationResult()->toArray(),'rule'));
        $engine=self::engine();
        $start=$engine->start($graph,'es',new Context(['age'=>18]));
        self::assertFalse($start->payload['edges'][0]['enabled']);
        try {
            $engine->choose($graph,$start->state,-10,'es');
            self::fail('Contradiction navigated.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-SEC-NAV-002',$e->ekCode);
        }
        self::assertSame([],$start->state->history->edges());
    }

    public static function possible(): iterable
    {
        yield 'float in numeric open interval'=>[[self::rule('context_value',['key'=>'age','op'=>'>','value'=>18]),self::rule('context_value',['key'=>'age','op'=>'<','value'=>19])],['age'=>18.5]];
        yield 'strict typed intersection'=>[[self::rule('context_value',['key'=>'age','op'=>'in','value'=>[18,'18']]),self::rule('context_value',['key'=>'age','operator'=>'==','value'=>'18'])],['age'=>'18']];
        yield 'one-sided inclusive age'=>[[self::rule('session_age',['min'=>0]),self::rule('session_age',['max_session_age'=>0])],[]];
        yield 'history zero'=>[[self::rule('visited_node',['nodeId'=>0,'node_id'=>0]),self::rule('selected_edge',['edgeId'=>-10,'expected'=>false])],[]];
        yield 'mixed civil and instant independent'=>[[self::rule('date_equals',['value'=>'2025-05-03']),self::rule('absolute',['before'=>'2025-05-03T12:00:00Z'])],[]];
        yield 'timezone-dependent local vs offset'=>[[self::rule('absolute',['after'=>'2025-05-03 13:00','before'=>'2025-05-03T12:00:00Z'])],[]];
    }

    #[DataProvider('possible')]
    public function testConservativeAnalysisDoesNotRejectSatisfiableConditions(array $rules,array $context): void
    {
        $graph=self::loader($rules,true)->load('rule-contract');
        $engine=self::engine();
        $start=$engine->start($graph,'es',new Context($context));
        self::assertTrue($start->payload['edges'][0]['enabled']);
        self::assertSame(-2,$engine->choose($graph,$start->state,-10,'es')->state->currentNodeId);
    }

    public function testExternalRuleRequiresRegistrationButIsNeverExecutedByValidationOrPreview(): void
    {
        $rules=[self::rule('external_audit',['opaque'=>['x'=>1]])];
        try {
            self::loader($rules,true)->load('rule-contract');
            self::fail('Strict accepted unregistered type.');
        } catch (ExecKernelException $e) {
            self::assertSame('EK-SEC-LOD-001',$e->ekCode);
        }
        $loader=self::loader($rules);
        $graph=$loader->load('rule-contract');
        self::assertContains('condition_type',array_column($loader->validationResult()->toArray(),'rule'));
        self::assertFalse(self::engine()->start($graph,'es')->payload['edges'][0]['enabled']);
        $plugin=new RuleAuditPlugin();
        $engine=self::engine(plugin:$plugin);
        $start=$engine->start($graph,'es',debug:true);
        self::assertSame('pending',$start->payload['edges'][0]['availability']);
        self::assertSame(0,$plugin->calls);
        self::assertSame(-2,$engine->choose($graph,$start->state,-10,'es')->state->currentNodeId);
        self::assertSame(1,$plugin->calls);
    }

    public function testRuleFactoryPreservesRecognizedOperandsAndRejectsAliasConflicts(): void
    {
        $f=new RuleFactory();
        self::assertSame(['nodeId'=>0,'must_be_visited'=>false],$f->create(['type'=>'visited_node','nodeId'=>0,'expected'=>false])->params);
        self::assertSame(['edgeId'=>-10,'must_be_used'=>false],$f->create(['type'=>'selected_edge','edgeId'=>-10,'expected'=>false])->params);
        self::assertSame(['handler'=>'check','args'=>['a'=>1]],$f->create(['type'=>'custom_rule','handler'=>'check','args'=>['a'=>1]])->params);
        self::assertSame(['equals'=>'2025-05-03'],$f->create(['type'=>'absolute','equals'=>'2025-05-03'])->params);
        self::assertSame(['end_date'=>'2025-05-03'],$f->create(['type'=>'date_range','end_date'=>'2025-05-03'])->params);
        self::assertSame(['start_time'=>'22:00'],$f->create(['type'=>'time_range','start_time'=>'22:00'])->params);
        foreach ([
            ['type'=>'visited_node','nodeId'=>0,'node_id'=>-2],
            ['type'=>'context_value','key'=>'x','operator'=>'=='],
            ['type'=>'context_value','key'=>'x','operator'=>'==','op'=>'!=','value'=>1],
            ['type'=>'time_window','start_date'=>'2025-05-03','startDate'=>'2025-05-04'],
        ] as $input) {
            try {
                $f->create($input);
                self::fail('Lossy alias/missing operand accepted.');
            } catch (ImporterMalformedSchemaException) {
                self::assertTrue(true);
            }
        }
    }

    public function testCanonicalValidationNeverRewritesOriginalParamsOrChecksum(): void
    {
        $rules=[self::rule('visited_node',['nodeId'=>0,'expected'=>true]),
            self::rule('context_value',['key'=>'age','op'=>'==','value'=>18])];
        $g=self::loader($rules,true)->load('rule-contract');
        self::assertSame($rules[0]['params'],$g->conditionsByEdge[-10][0]->params);
        self::assertSame($rules[1]['params'],$g->conditionsByEdge[-10][1]->params);
        $restored=(new DslGraphLoader())->load((new FlowDslExporter())->export($g));
        self::assertEquals($g,$restored);
        self::assertSame(GraphChecksumCalculator::calculate($g),GraphChecksumCalculator::calculate($restored));
    }

    public function testTemporalPreflightUsesActualZoneAndUtcEventTimestamp(): void
    {
        $dispatcher=new FlowEventsDispatcher();
        $engine=self::engine(dispatcher:$dispatcher);
        $g=self::loader([self::rule('time_window',['start_time'=>'14:00','end_time'=>'14:00','window_id'=>'audit'])],true)->load('rule-contract');
        $start=$engine->start($g,'es');
        $dispatcher->startCapture();
        $engine->choose($g,$start->state,-10,'es');
        $events=$dispatcher->stopCapture();
        $event=array_values(array_filter($events,static fn($e)=>$e['event']==='runtime.temporal.rule_evaluated'))[0];
        self::assertSame('2025-05-03T12:00:00Z',$event['payload']['occurred_at']);
    }
}

final class RuleAuditSandbox implements SandboxDriverInterface
{
    public int $calls=0;
    public function execute(string $code,array $context): SandboxResult
    {
        ++$this->calls;
        return new SandboxResult(true,null);
    }
}

final class RuleAuditPlugin implements RuleInterface
{
    public int $calls=0;
    public function getType(): string { return 'external_audit'; }
    public function evaluate(array $params,Edge $edge,SessionState $state,?DateTimeImmutable $now=null): ConditionEvaluationResult
    {
        ++$this->calls;
        return ConditionEvaluationResult::allowed();
    }
}
