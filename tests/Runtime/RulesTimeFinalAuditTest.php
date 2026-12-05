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
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Security\SandboxDriverInterface;
use ExecKernel\Domain\Security\SandboxResult;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Exporter\MermaidExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\TimeDslParser;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RulesTimeFinalAuditTest extends TestCase
{
    private static function at(string $date): int
    {
        return (new DateTimeImmutable($date))->getTimestamp();
    }

    private static function graph(array $conditions, array $allowedHandlers=['check','missing']): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'time-final','root_node_id'=>0,
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-2,'is_terminal'=>true]],
            'edges'=>[['id'=>-10,'from'=>0,'to'=>-2]],
            'conditions'=>array_map(fn($c)=>['edge_id'=>-10]+$c,$conditions),
        ],allowedCustomHandlers:$allowedHandlers))->load('time-final');
    }

    private static function reject(Closure $f,string $code): ExecKernelException
    {
        try {
            $f();
            self::fail('Expected '.$code);
        } catch (ExecKernelException $e) {
            self::assertSame($code,$e->ekCode);
            return $e;
        }
    }

    public static function invalidDurations(): iterable
    {
        foreach ([-1,'-1','01','1e3',true,1.5,'99999999999999999999999999'] as $value) {
            yield [$value];
        }
    }

    #[DataProvider('invalidDurations')]
    public function testDirectDurationHelpersRejectSameInvalidOperandsAsRules(mixed $value): void
    {
        $e=new DateTimeEvaluator('UTC');
        $source=new DateTimeImmutable('@0');
        $now=new DateTimeImmutable('@10');
        self::assertNull($e->evaluateTimeOperator('older_than',$source,$value,$now));
        self::assertNull($e->evaluateTimeOperator('younger_than',$source,$value,$now));
    }

    public function testDurationAndSessionAgeKeepExactBoundariesEvenOnIntegerOverflow(): void
    {
        $e=new DateTimeEvaluator('UTC');
        $start=new DateTimeImmutable('@-1');
        $now=new DateTimeImmutable('@'.PHP_INT_MAX);
        self::assertTrue($e->evaluateTimeOperator('older_than',$start,PHP_INT_MAX,$now));
        self::assertFalse($e->evaluateTimeOperator('younger_than',$start,PHP_INT_MAX,$now));
        self::assertFalse($e->isSessionAgeAllowed(-1,null,PHP_INT_MAX,$now));
        self::assertTrue($e->isSessionAgeAllowed(0,PHP_INT_MAX,PHP_INT_MAX,$now));
        self::assertFalse($e->isSessionAgeAllowed(10,null,5,new DateTimeImmutable('@9')));
        self::assertFalse($e->isSessionAgeAllowed(0,-1,null,new DateTimeImmutable('@10')));
        self::assertNull($e->evaluateTimeOperator('between',$start,['a'=>-2,'b'=>0],$now));
    }

    public function testCalendarComparisonsDoNotConfuseExpandedYearsWithFourDigitYears(): void
    {
        $e=new DateTimeEvaluator('UTC');
        $far=new DateTimeImmutable('@'.PHP_INT_MAX);
        self::assertFalse($e->isDateInRange(null,'9999-12-31',$far));
        self::assertTrue($e->isDateInRange('9999-12-31',null,$far));
        self::assertGreaterThan(0,$e->compareDateTarget($far,'9999-12-31'));
    }

    public function testInvertedInstantRangeHasTemporalValidationCodeNotMalformedFormatCode(): void
    {
        $g=self::graph([['rule'=>'time','params'=>[
            'source'=>'now','operator'=>'between',
            'target'=>['2025-05-03T12:00:00Z','2025-05-03T11:00:00Z'],
        ]]]);
        $engine=(new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::at('2025-05-03T12:00:00Z')),
            debugPayloadBuilder:new DebugPayloadBuilder(),
        );
        $start=$engine->start($g,'es',debug:true);
        self::assertSame('EK-VALIDATION-001',$start->payload['debug']['edges'][0]['blocked']['ek_code']);
        self::reject(fn()=> $engine->choose($g,$start->state,-10,'es'),'EK-VALIDATION-001');
    }

    public function testUnregisteredHandlerIsKnownBlockedBeforeAnySandboxCall(): void
    {
        $g=self::graph([
            ['rule'=>'custom_rule','params'=>['handler'=>'check']],
            ['rule'=>'custom_rule','params'=>['handler'=>'missing']],
        ]);
        $sandbox=new FinalTimeSandboxSpy();
        $dispatcher=new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator=new ConditionEvaluator(['check'=>'return true;'],$dispatcher,$clock,sandboxDriver:$sandbox);
        $navigator=new Navigator($evaluator,new CycleBreaker($dispatcher),$dispatcher);
        $engine=new ExecKernel($navigator,new PayloadBuilder(),$dispatcher,debugPayloadBuilder:new DebugPayloadBuilder());
        $start=$engine->start($g,'es',debug:true);
        self::assertSame('blocked',$start->payload['edges'][0]['availability']);
        self::assertSame('EK-RULE-003',$start->payload['debug']['edges'][0]['blocked']['ek_code']);
        self::assertSame(0,$sandbox->calls);
        self::reject(fn()=> $engine->choose($g,$start->state,-10,'es'),'EK-RULE-003');
        self::assertSame(0,$sandbox->calls);
    }

    public function testFullTemporalDslLifecycleAcrossRepeatedDstHourAndRoundTrip(): void
    {
        $source=<<<'DSL'
flow time-final-dst {
    lang es, en
    nodes {
        node -7 root {}
        node 0 {}
        node 9 terminal {}
    }
    edges {
        edge 0: -7 -> 0 {
            when time {
                only.today
                weekdays sun
                hours 02:30-02:30
                cron "30 2 * * *"
            }
        }
        edge -42: 0 -> 9 {
            when context_value age >= 18
            when time {
                only.today
                after 2025-10-26T02:30:00+02:00
                before 2025-10-26T02:30:59+01:00
                hours 02:30-02:30
                cron "30 2 * * *"
                session.age 3600-3659
            }
        }
    }
    terminals {
        terminal 9 {
            output content { value "Common" }
            output content { lang es value "Fin" }
            output content { lang en value "End" }
        }
    }
}
DSL;
        $original=(new SchemaImporter(timeDslParser:new TimeDslParser('2025-10-26')))->importDsl($source);
        $canonical=(new FlowDslExporter())->export($original);
        $restored=(new SchemaImporter(clock:new DateTimeImmutable('2026-11-25T00:00:00Z')))->importDsl($canonical);
        self::assertEquals($original,$restored);
        self::assertStringNotContainsString('only.today',$canonical);
        $rich=(new MermaidExporter())->export($original,mode:'rich');
        $p=(new MermaidImporter(engineVersion:'1.0.0'))->import($rich);
        $graph=(new ArrayGraphLoader($p))->load($original->graphCode);
        self::assertSame(GraphChecksumCalculator::calculate($original),GraphChecksumCalculator::calculate($graph));
        self::assertSame($canonical,(new FlowDslExporter())->export($graph));

        $first=self::at('2025-10-26T00:30:00Z');
        $second=self::at('2025-10-26T01:30:00Z');
        $engine=(new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp($first),
            dateTimeEvaluator:new DateTimeEvaluator('Europe/Madrid'),
            sessionExpirationPolicy:new SessionExpirationPolicy(ttl:3601,idleTtl:3700),
            debugPayloadBuilder:new DebugPayloadBuilder(),
        );
        $a=$engine->start($graph,'es',new Context(['age'=>16]),timestamp:$first)->state;
        $b=$engine->start($graph,'en',new Context(['age'=>20]),timestamp:$first)->state;
        $bBefore=$b->toArray();
        self::assertTrue($engine->getPayload($graph,$a,'es',timestamp:$first)['edges'][0]['enabled']);
        $a=$engine->choose($graph,$a,0,'es',timestamp:$first)->state;
        $a=SessionState::fromArray($a->toArray());
        $before=$a->toArray();
        self::assertFalse($engine->getPayload($graph,$a,'en',timestamp:$second)['edges'][0]['enabled']);
        $updates=new Context(['age'=>20]);
        $view=$engine->getPayload($graph,$a,'en',true,timestamp:$second,contextUpdates:$updates);
        self::assertSame('available',$view['edges'][0]['availability']);
        self::assertSame($before,$a->toArray());
        $end=$engine->choose($graph,$a,-42,'en',$updates,timestamp:$second);
        self::assertSame(9,$end->state->currentNodeId);
        self::assertSame([0,-42],$end->state->history->edges());
        self::assertSame([-7,0,9],$end->state->history->nodes());
        self::assertSame(20,$end->state->context->get('age'));
        self::assertSame(['Common','End'],array_column($end->payload['outputs'],'content'));
        self::assertSame(['Common','Fin'],array_column($engine->resume($graph,$end->state,'es',timestamp:$second)->payload['outputs'],'content'));
        self::assertSame($first,$end->state->createdAt);
        self::assertSame($second,$end->state->updatedAt);
        self::assertSame($before,$a->toArray());
        self::assertSame($bBefore,$b->toArray());
        self::assertSame('session_expired',$engine->getPayload($graph,$b,'en',timestamp:$second+1)['edges'][0]['disabled_reason']);
        self::reject(fn()=> $engine->resume($graph,$end->state,'en',timestamp:$second+1),'EK-TIME-002');
        self::reject(fn()=> $engine->getPayload($graph,$end->state,'en',timestamp:$second+1),'EK-TIME-002');
    }
}

final class FinalTimeSandboxSpy implements SandboxDriverInterface
{
    public int $calls=0;
    public function execute(string $code,array $context): SandboxResult
    {
        ++$this->calls;
        return new SandboxResult(true,null);
    }
}
