<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Exception\InvalidRuleFormatException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemporalInputAuditTest extends TestCase
{
    public static function malformedDates(): iterable
    {
        yield 'non-leap day'=>['2025-02-29'];
        yield 'day rollover'=>['2025-02-30'];
        yield 'day overflow'=>['2025-04-31 10:00:00'];
        yield 'impossible month'=>['2025-99-01'];
    }

    #[DataProvider('malformedDates')]
    public function testCalendarOverflowNeverNormalizesOrDiscardsBound(string $value): void
    {
        $evaluator = new DateTimeEvaluator('UTC');
        $now = new DateTimeImmutable('2025-05-01 12:00:00Z');

        self::assertNull($evaluator->toDateTime($value));
        self::assertFalse($evaluator->isDateInRange($value,null,$now));
        self::assertFalse($evaluator->isDateInRange(null,$value,$now));
    }

    public static function malformedClocks(): iterable
    {
        yield 'hour overflow'=>['24:00'];
        yield 'minute overflow'=>['12:60'];
        yield 'arbitrary overflow'=>['99:99'];
        yield 'wrong format'=>['9:00'];
    }

    #[DataProvider('malformedClocks')]
    public function testInvalidClockCannotOpenEitherRangeBound(string $value): void
    {
        $evaluator = new DateTimeEvaluator('UTC');
        $now = new DateTimeImmutable('2025-02-28 12:00:00Z');

        self::assertFalse($evaluator->isTimeInRange($value,null,$now));
        self::assertFalse($evaluator->isTimeInRange(null,$value,$now));
        self::assertNull($evaluator->areTimesOrdered('08:00',$value));
    }

    public static function invalidRules(): iterable
    {
        foreach (['time_range','time_window'] as $rule) {
            yield $rule.' hour'=>[$rule,['end_time'=>'99:99']];
            yield $rule.' minute'=>[$rule,['end_time'=>'12:60']];
        }
        foreach (['date_range','time_window'] as $rule) {
            yield $rule.' date'=>[$rule,['start_date'=>'2025-02-30']];
        }
    }

    #[DataProvider('invalidRules')]
    public function testMalformedTemporalRuleBlocksPreviewAndCannotNavigate(string $rule,array $params): void
    {
        $graph = (new ArrayGraphLoader([
            'graph_code'=>'invalid-temporal-input','root_node_id'=>1,
            'nodes'=>[['id'=>1,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>10,'from'=>1,'to'=>2]],
            'conditions'=>[['edge_id'=>10,'rule'=>$rule,'params'=>$params]],
        ]))->load('invalid-temporal-input');
        $clock = FixedTimeProvider::fromTimestamp((new DateTimeImmutable('2025-05-01 12:00:00Z'))->getTimestamp());
        $engine = (new ExecKernelFactory())->build(timeProvider:$clock);
        $start = $engine->start($graph,'es');
        $before = $start->state->toArray();
        self::assertFalse($start->payload['edges'][0]['enabled']);
        self::assertSame('blocked',$start->payload['edges'][0]['availability']);
        try {
            $engine->choose($graph,$start->state,10,'es');
            self::fail('Malformed temporal rule permitted a transition.');
        } catch (InvalidRuleFormatException $exception) {
            self::assertSame('EK-RULE-002',$exception->ekCode);
        }
        self::assertSame($before,$start->state->toArray());
    }

    public function testValidLeapDayAndClockRangeAreStillAccepted(): void
    {
        $evaluator = new DateTimeEvaluator('UTC');
        $now = new DateTimeImmutable('2024-02-29 12:00:00Z');

        self::assertSame('2024-02-29',$evaluator->toDateTime('2024-02-29')?->format('Y-m-d'));
        self::assertTrue($evaluator->isDateInRange('2024-02-29','2024-03-01',$now));
        self::assertTrue($evaluator->isTimeInRange('00:00','23:59',$now));
    }
}
