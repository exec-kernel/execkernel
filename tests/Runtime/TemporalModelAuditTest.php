<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\TimeProvider;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemporalModelAuditTest extends TestCase
{
    private static function at(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value,new DateTimeZone('UTC'));
    }

    private static function graph(array $rules, bool $strict = false): Graph
    {
        return (new ArrayGraphLoader([
            'graph_code'=>'temporal-model','root_node_id'=>1,
            'strict_validation'=>$strict,
            'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>1,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'labels'=>[['edge_id'=>10,'lang'=>'es','text'=>'Continue']],
            'metadata'=>[
                ['id'=>1,'node_id'=>1,'lang'=>'es','title'=>'Start'],
                ['id'=>2,'node_id'=>2,'lang'=>'es','title'=>'End'],
            ],
            'conditions'=>array_map(static fn(array $r):array=>['edge_id'=>10]+$r,$rules),
        ]))->load('temporal-model');
    }

    public function testEpochAndOffsetInputsRepresentSameInstantInConfiguredTimezone(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $at = self::at('2025-07-01T12:00:00Z');
        foreach ([$at,$at->getTimestamp(),(string)$at->getTimestamp(),'2025-07-01T07:00:00-05:00','2025-07-01 14:00'] as $value) {
            $converted = $e->toDateTime($value);
            self::assertSame($at->getTimestamp(),$converted?->getTimestamp());
            self::assertSame('2025-07-01 14:00:00 +02:00',$converted?->format('Y-m-d H:i:s P'));
            self::assertSame('Europe/Madrid',$converted?->getTimezone()->getName());
        }
        foreach ([0,-1,'-1'] as $value) {
            self::assertSame((int)$value,$e->toDateTime($value)?->getTimestamp());
        }
    }

    public static function invalidInstants(): iterable
    {
        foreach (['now','tomorrow','next monday','10:00','2025-05','2025-04-31','2025-03-30 02:30','2025-10-26 02:30','2025-01-01 24:00','999999999999999999999999999','2025-05-01T10:00:00.5Z',true,1.5,[]] as $i=>$value) {
            yield 'invalid '.$i=>[$value];
        }
    }

    #[DataProvider('invalidInstants')]
    public function testNoRelativePartialAmbiguousOrNonexistentInstantIsAccepted(mixed $value): void
    {
        self::assertNull((new DateTimeEvaluator('Europe/Madrid'))->toDateTime($value));
    }

    public function testExplicitOffsetsDistinguishBothRepeatedHours(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $first = $e->toDateTime('2025-10-26T02:30:00+02:00');
        $second = $e->toDateTime('2025-10-26T02:30:00+01:00');
        self::assertSame('2025-10-26 02:30:00 +02:00',$first?->format('Y-m-d H:i:s P'));
        self::assertSame('2025-10-26 02:30:00 +01:00',$second?->format('Y-m-d H:i:s P'));
        self::assertSame(3600,$second->getTimestamp()-$first->getTimestamp());
        self::assertTrue($e->isTimeInRange('02:30','02:30',$first));
        self::assertTrue($e->isTimeInRange('02:30','02:30',$second));
        self::assertSame('2025-03-30 03:30:00 +02:00',$e->toDateTime('2025-03-30T02:30:00+01:00')?->format('Y-m-d H:i:s P'));
    }

    public static function calendarCases(): iterable
    {
        yield 'before local start'=>['2025-02-27T22:59:59Z',false];
        yield 'local start'=>['2025-02-27T23:00:00Z',true];
        yield 'local noon'=>['2025-02-28T11:00:00Z',true];
        yield 'last local second'=>['2025-02-28T22:59:59Z',true];
        yield 'following local day'=>['2025-02-28T23:00:00Z',false];
    }

    #[DataProvider('calendarCases')]
    public function testSingleCalendarDayIsInclusiveInEvaluatorTimezone(string $instant,bool $allowed): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $now = self::at($instant);
        self::assertSame($allowed,$e->isDateInRange('2025-02-28','2025-02-28',$now));
        self::assertSame($allowed,$e->isWeekdayAllowed(['friday'],$now));
    }

    public static function clockCases(): iterable
    {
        yield 'before start'=>['08:00','14:00','2025-02-28T06:59:59Z',false];
        yield 'start minute'=>['08:00','14:00','2025-02-28T07:00:00Z',true];
        yield 'last minute'=>['08:00','14:00','2025-02-28T13:00:59Z',true];
        yield 'after last minute'=>['08:00','14:00','2025-02-28T13:01:00Z',false];
        yield 'overnight first day'=>['22:00','06:00','2025-02-28T21:00:00Z',true];
        yield 'overnight following day'=>['22:00','06:00','2025-03-01T04:59:59Z',true];
        yield 'overnight last minute'=>['22:00','06:00','2025-03-01T05:00:59Z',true];
        yield 'overnight outside'=>['22:00','06:00','2025-03-01T05:01:00Z',false];
        yield 'equal one minute'=>['14:00','14:00','2025-02-28T13:00:59Z',true];
        yield 'equal not all day'=>['14:00','14:00','2025-02-28T13:01:00Z',false];
        yield 'open start'=>[null,'14:00','2025-02-28T13:00:59Z',true];
        yield 'open end'=>['14:00',null,'2025-02-28T22:59:59Z',true];
        yield 'DST spring before gap'=>['02:00','02:59','2025-03-30T00:59:59Z',false];
        yield 'DST spring after gap'=>['02:00','02:59','2025-03-30T01:00:00Z',false];
        yield 'DST wall time not elapsed hours'=>['03:00','03:10','2025-03-30T01:05:00Z',true];
    }

    #[DataProvider('clockCases')]
    public function testClockWindowsUseLocalMinutesNotElapsedHours(
        ?string $start,?string $end,string $instant,bool $allowed,
    ): void {
        self::assertSame($allowed,(new DateTimeEvaluator('Europe/Madrid'))->isTimeInRange($start,$end,self::at($instant)));
    }

    public function testCivilCalendarDaysAreNotFixedTwentyFourHourDurations(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        foreach (['2025-03-30','2025-10-26'] as $day) {
            $start = $e->toDateTime($day);
            $nextDay = $start->modify('+1 day')->format('Y-m-d');
            $next = $e->toDateTime($nextDay);
            self::assertSame($day === '2025-03-30' ? 23*3600 : 25*3600,$next->getTimestamp()-$start->getTimestamp());
            self::assertTrue($e->isDateInRange($day,$day,$next->modify('-1 second')));
            self::assertFalse($e->isDateInRange($day,$day,$next));
        }
    }

    public function testCompositeOvernightWeekdayUsesActualLocalDay(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $rule = ['start_time'=>'22:00','end_time'=>'06:00','weekdays'=>['friday']];
        self::assertTrue($e->validateTimeWindow($rule,null,self::at('2025-02-28T22:30:00Z')));
        self::assertFalse($e->validateTimeWindow($rule,null,self::at('2025-02-28T23:30:00Z')));
    }

    public function testAbsoluteDateTargetsAndInstantComparisonsHaveExplicitBoundaries(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $now = self::at('2025-02-28T12:00:00Z');
        self::assertSame(0,$e->compareDateTarget($now,'2025-02-28'));
        self::assertSame(0,$e->compareDateTarget($now,'2025-02-28T13:00:00+01:00'));
        self::assertGreaterThan(0,$e->compareDateTarget($now,'2025-02-28T12:59:59+01:00'));
        self::assertLessThan(0,$e->compareDateTarget($now,'2025-02-28T13:00:01+01:00'));
        self::assertFalse($e->evaluateTimeOperator('before',$now,'2025-02-28T13:00:00+01:00',$now));
        self::assertFalse($e->evaluateTimeOperator('after',$now,'2025-02-28T13:00:00+01:00',$now));
        self::assertTrue($e->evaluateTimeOperator('between',$now,['2025-02-28T13:00:00+01:00','2025-02-28T13:00:00+01:00'],$now));
        self::assertTrue($e->evaluateTimeOperator('after',$now,'2025-02-28',$now));
    }

    public function testSessionAgeUsesElapsedSecondsAcrossDstNotCivilHourDifference(): void
    {
        $e = new DateTimeEvaluator('Europe/Madrid');
        $start = self::at('2025-03-30T00:55:00Z');
        $now = self::at('2025-03-30T01:05:00Z');
        self::assertTrue($e->isSessionAgeAllowed($start->getTimestamp(),600,600,$now));
        self::assertFalse($e->isSessionAgeAllowed($start->getTimestamp(),601,null,$now));
    }

    public static function integratedRules(): iterable
    {
        yield 'date range final day'=>['date_range',['start_date'=>'2025-02-28','end_date'=>'2025-02-28'],'2025-02-28T22:59:59Z',true];
        yield 'date equals day'=>['date_equals',['value'=>'2025-02-28'],'2025-02-28T13:15:00Z',true];
        yield 'date before inclusive day'=>['date_before',['value'=>'2025-02-28'],'2025-02-28T22:59:59Z',true];
        yield 'date after inclusive instant'=>['date_after',['value'=>'2025-02-28 13:00'],'2025-02-28T12:00:00Z',true];
        yield 'absolute instant after next morning'=>['absolute',['after'=>'2025-02-28 13:00'],'2025-03-01T06:00:00Z',true];
        yield 'weekday local date'=>['weekday',['weekdays'=>['saturday']],'2025-02-28T23:00:00Z',true];
        yield 'cron configured zone'=>['cron',['expression'=>'0 13 * * *'],'2025-02-28T12:00:59Z',true];
        yield 'cron first repeated minute'=>['cron',['expression'=>'30 2 * * *'],'2025-10-26T00:30:30Z',true];
        yield 'cron second repeated minute'=>['cron',['expression'=>'30 2 * * *'],'2025-10-26T01:30:30Z',true];
        yield 'cron nonexistent minute'=>['cron',['expression'=>'30 2 * * *'],'2025-03-30T01:30:00Z',false];
        yield 'overnight strict graph'=>['time_range',['start_time'=>'22:00','end_time'=>'06:00'],'2025-03-01T02:00:00Z',true];
        yield 'overnight composite'=>['time_window',['start_time'=>'22:00','end_time'=>'06:00','weekdays'=>['saturday']],'2025-03-01T02:00:00Z',true];
        yield 'outside overnight'=>['time_range',['start_time'=>'22:00','end_time'=>'06:00'],'2025-03-01T11:00:00Z',false];
    }

    #[DataProvider('integratedRules')]
    public function testPreviewAndChoiceAgreeAtSameInstant(string $rule,array $params,string $instant,bool $allowed): void
    {
        $graph = self::graph([['rule'=>$rule,'params'=>$params]],true);
        $engine = (new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::at($instant)->getTimestamp(),'UTC'),
            dateTimeEvaluator:new DateTimeEvaluator('Europe/Madrid'),
        );
        $start = $engine->start($graph,'es');
        self::assertSame($allowed,$start->payload['edges'][0]['enabled']);
        self::assertSame($allowed ? 'available':'blocked',$start->payload['edges'][0]['availability']);
        $before=$start->state->toArray();
        try {
            $end=$engine->choose($graph,$start->state,10,'es');
            self::assertTrue($allowed,'Unexpected successful transition');
            self::assertSame(2,$end->state->currentNodeId);
        } catch (ExecKernelException $exception) {
            self::assertFalse($allowed,$exception->getMessage());
            self::assertSame('EK-SEC-NAV-002',$exception->ekCode);
        }
        self::assertSame($before,$start->state->toArray());
    }

    public function testStaticClockIntersectionSupportsOvernightAndDetectsDisjointWindow(): void
    {
        $overnight=['rule'=>'time_range','params'=>['start_time'=>'22:00','end_time'=>'06:00']];
        $morning=['rule'=>'time_range','params'=>['start_time'=>'04:00','end_time'=>'08:00']];
        $midday=['rule'=>'time_range','params'=>['start_time'=>'11:00','end_time'=>'14:00']];
        self::assertCount(2,self::graph([$overnight,$morning],true)->conditionsByEdge[10]);
        try {
            self::graph([$overnight,$midday],true);
            self::fail('Disjoint intervals accepted.');
        } catch (ExecKernelException $exception) {
            self::assertSame('EK-SEC-LOD-001',$exception->ekCode);
            self::assertStringContainsString('Rangos temporales incompatibles',$exception->getMessage());
        }
    }

    public function testConfiguredZoneIsIndependentOfPhpDefaultZoneAndClockPresentation(): void
    {
        $old=date_default_timezone_get();
        try {
            $graph=self::graph([['rule'=>'time_range','params'=>['start_time'=>'13:00','end_time'=>'13:00']]]);
            $payloads=[];
            foreach (['Pacific/Auckland','America/Los_Angeles'] as $systemZone) {
                date_default_timezone_set($systemZone);
                $provider=FixedTimeProvider::fromTimestamp(self::at('2025-02-28T12:00:30Z')->getTimestamp(),$systemZone);
                $engine=(new ExecKernelFactory())->build(timeProvider:$provider,dateTimeEvaluator:new DateTimeEvaluator('Europe/Madrid'));
                $payloads[]=$engine->start($graph,'es')->payload;
            }
            self::assertSame($payloads[0],$payloads[1]);
            self::assertTrue($payloads[0]['edges'][0]['enabled']);
        } finally {
            date_default_timezone_set($old);
        }
    }

    public function testEngineSamplesClockOncePerOperationAndExplicitTimestampBypassesIt(): void
    {
        $graph=self::graph([['rule'=>'time_range','params'=>['start_time'=>'13:00','end_time'=>'13:00']]]);
        $clock=new TemporalAuditClock(self::at('2025-02-28T12:00:00Z'));
        $engine=(new ExecKernelFactory())->build(timeProvider:$clock,dateTimeEvaluator:new DateTimeEvaluator('Europe/Madrid'));
        $start=$engine->start($graph,'es');
        self::assertSame(1,$clock->reads);
        self::assertTrue($start->payload['edges'][0]['enabled']);
        $view=$engine->getPayload($graph,$start->state,'es');
        self::assertSame(2,$clock->reads);
        self::assertTrue($view['edges'][0]['enabled']);
        $end=$engine->choose($graph,$start->state,10,'es',timestamp:$start->state->createdAt);
        self::assertSame(2,$clock->reads);
        self::assertSame(2,$end->state->currentNodeId);
    }

    public function testRelativeContextSourceCannotConsultWallClock(): void
    {
        $graph=self::graph([['rule'=>'time','params'=>['operator'=>'before','source'=>'context[date]','target'=>'2099-01-01T00:00:00Z']]]);
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $start=$engine->start($graph,'es',new Context(['date'=>'tomorrow']));
        self::assertFalse($start->payload['edges'][0]['enabled']);
        self::assertSame('time_source_unresolved',$start->payload['edges'][0]['disabled_reason']);
    }
}

final class TemporalAuditClock implements TimeProvider
{
    public int $reads=0;
    public function __construct(private readonly DateTimeImmutable $instant) {}
    public function now(): DateTimeImmutable
    {
        ++$this->reads;
        return $this->instant;
    }
}
