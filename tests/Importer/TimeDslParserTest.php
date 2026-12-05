<?php

declare(strict_types=1);

use ExecKernel\Exception\TimeDslException;
use ExecKernel\Infrastructure\Importer\TimeDslParser;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Domain/bootstrap.php';

final class TimeDslParserTest extends TestCase
{
    public function testCompilesAllExpressionsIntoTimeWindow(): void
    {
        $parser = new TimeDslParser();
        $rules = $parser->compile([
            'between 2025-01-01 and 2025-03-10',
            'hours 08:00-14:00',
            'weekdays mon,tue,fri',
            'session.age 10-60',
        ]);

        self::assertCount(1, $rules);
        $rule = $rules[0];
        self::assertSame('time_window', $rule['type']);
        self::assertSame('2025-01-01', $rule['start_date']);
        self::assertSame('2025-03-10', $rule['end_date']);
        self::assertSame('08:00', $rule['start_time']);
        self::assertSame('14:00', $rule['end_time']);
        self::assertSame(['monday', 'tuesday', 'friday'], $rule['weekdays']);
        self::assertSame(10, $rule['min_session_age']);
        self::assertSame(60, $rule['max_session_age']);
    }

    public function testCompilesAfterBeforeAndOnlyTodayWithoutLosingClauses(): void
    {
        $parser = new TimeDslParser('2025-05-03');
        self::assertSame([
            ['type'=>'absolute','after'=>'2025-05-01 10:00'],
            ['type'=>'absolute','before'=>'2025-05-10'],
            ['type'=>'time_window','start_date'=>'2025-05-03','end_date'=>'2025-05-03'],
        ], $parser->compile([
            'after 2025-05-01 10:00', 'before 2025-05-10', 'only.today',
        ]));
    }

    public function testCompilesEdgePrefixedBlockAndMapsEdgeId(): void
    {
        $parser = new TimeDslParser();
        $compiledBlocks = $parser->compile([
            'edge 42 time {',
            '    between 2025-01-01 and 2025-03-10',
            '    hours 08:00-14:00',
            '    weekdays mon,tue,fri',
            '    session.age 10-60',
            '}',
        ]);

        self::assertCount(1, $compiledBlocks);
        $block = $compiledBlocks[0];
        self::assertSame(42, $block['edge_id']);

        $rules = $block['rules'];
        self::assertCount(1, $rules);
        $rule = $rules[0];
        self::assertSame('time_window', $rule['type']);
        self::assertSame('2025-01-01', $rule['start_date']);
        self::assertSame('2025-03-10', $rule['end_date']);
        self::assertSame('08:00', $rule['start_time']);
        self::assertSame('14:00', $rule['end_time']);
        self::assertSame(['monday', 'tuesday', 'friday'], $rule['weekdays']);
        self::assertSame(10, $rule['min_session_age']);
        self::assertSame(60, $rule['max_session_age']);
    }

    public function testCompilesCronExpression(): void
    {
        $parser = new TimeDslParser();
        $rules = $parser->compileInline('time { cron "0 8-14 * * mon-fri" }');

        self::assertIsArray($rules);
        self::assertCount(1, $rules);
        self::assertSame('cron', $rules[0]['type']);
        self::assertSame('0 8-14 * * mon-fri', $rules[0]['expression']);
    }

    /**
     * @dataProvider invalidDslProvider
     *
     * @param string[] $lines
     */
    public function testThrowsExceptionWithSpecificEkCode(array $lines, string $expectedEkCode): void
    {
        $parser = new TimeDslParser();

        try {
            $parser->compile($lines);
            self::fail('Expected exception not thrown');
        } catch (TimeDslException $exception) {
            self::assertSame($expectedEkCode, $exception->ekCode);
        }
    }

    public function testInlineOnlyTodayCompilesToExplicitDate(): void
    {
        $parser = new TimeDslParser('2025-05-03');
        $rules = $parser->compileInline('time { only.today }');

        self::assertIsArray($rules);
        self::assertCount(1, $rules);

        $rule = $rules[0];
        self::assertSame('time_window', $rule['type']);
        self::assertSame('2025-05-03', $rule['start_date']);
        self::assertSame('2025-05-03', $rule['end_date']);
    }

    public function testInlineAndEdgeBlockFormatsProduceEquivalentRules(): void
    {
        $parser = new TimeDslParser('2025-05-03');

        $edgeBlock = $parser->compile([
            'edge 7 time {',
            '    only.today',
            '}',
        ]);

        $inline = $parser->compileInline('time { only.today }');

        self::assertIsArray($inline);
        self::assertCount(1, $edgeBlock);

        $edgeRules = $edgeBlock[0]['rules'];
        self::assertSame($inline, $edgeRules);
    }

    /**
     * @return array<string, array{0: array<int, string>, 1: string}>
     */
    public static function invalidDslProvider(): array
    {
        return [
            'invalid_date_range' => [[
                'between 2025-03-10 and 2025-01-01',
            ], 'EK-DSL-006'],
            'invalid_time_range' => [[
                'hours 14:00-24:00',
            ], 'EK-DSL-012'],
            'invalid_weekday' => [[
                'weekdays foo',
            ], 'EK-DSL-008'],
            'invalid_session_age_range' => [[
                'session.age 60-10',
            ], 'EK-DSL-009'],
            'invalid_date' => [[
                'after 2025-02-30',
            ], 'EK-DSL-011'],
            'invalid_time' => [[
                'hours 25:00-26:00',
            ], 'EK-DSL-012'],
            'invalid_expression' => [[
                'nonsense',
            ], 'EK-DSL-010'],
        ];
    }
}
