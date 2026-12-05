<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\TimeDslException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Exporter\MermaidExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslParser;
use ExecKernel\Infrastructure\Importer\MermaidImporter;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Importer\TimeDslParser;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeDslContractAuditTest extends TestCase
{
    private static function source(string $body): string
    {
        return "flow temporal {\n  nodes { node -7 root {} node 0 terminal {} }\n  edges { edge -42: -7 -> 0 { when time {\n".$body."\n} } }\n}";
    }

    public function testCompilesAbsoluteBoundsAndPreservesOrderedConjunctiveGroups(): void
    {
        $body = 'between 2025-05-01 and 2025-05-31; after 2025-05-01 10:00; hours 22:00-06:00; weekdays mon,fri; cron "*/15 * * * *"; before 2025-05-31T23:00:01+02:00; session.age 0-60';
        $expected = [
            ['type'=>'time_window','start_date'=>'2025-05-01','end_date'=>'2025-05-31'],
            ['type'=>'absolute','after'=>'2025-05-01 10:00'],
            ['type'=>'time_window','start_time'=>'22:00','end_time'=>'06:00','weekdays'=>['monday','friday']],
            ['type'=>'cron','expression'=>'*/15 * * * *'],
            ['type'=>'absolute','before'=>'2025-05-31T23:00:01+02:00'],
            ['type'=>'time_window','min_session_age'=>0,'max_session_age'=>60],
        ];
        $parser = new TimeDslParser();
        self::assertSame($expected,$parser->compileInline('time {'.$body.'}'));
        self::assertSame($expected,$parser->compile([$body]));
        self::assertSame([['edge_id'=>-42,'rules'=>$expected]],$parser->compile(['edge -42 time {'.$body.'}']));
        $graph=(new DslGraphLoader())->load(self::source($body));
        self::assertSame(array_column($expected,'type'),array_map(fn($c)=>$c->rule,$graph->conditionsByEdge[-42]));
        self::assertSame('2025-05-01 10:00',$graph->conditionsByEdge[-42][1]->params['after']);
        self::assertSame('2025-05-31T23:00:01+02:00',$graph->conditionsByEdge[-42][4]->params['before']);
    }

    public static function badBlocks(): iterable
    {
        yield 'duplicate hours'=>['time { hours 08:00-09:00; hours 10:00-11:00 }','EK-DSL-014'];
        yield 'duplicate separated by cron'=>['time { hours 08:00-09:00; cron "* * * * *"; hours 10:00-11:00 }','EK-DSL-014'];
        yield 'duplicate calendar'=>['time { only.today; between 2025-05-01 and 2025-05-03 }','EK-DSL-014'];
        yield 'duplicate after'=>['time { after 2025-05-01; after 2025-05-02 }','EK-DSL-014'];
        yield 'duplicate cron'=>['time { cron "* * * * *"; cron "0 * * * *" }','EK-DSL-014'];
        yield 'empty'=>['time { }','EK-DSL-017'];
        yield 'only comments'=>["time { /* ignored */ // ignored\n}",'EK-DSL-017'];
        yield 'trailing'=>['time { hours 08:00-09:00 } after 2025-01-01','EK-DSL-016'];
        yield 'extra closing'=>['time { hours 08:00-09:00 }}','EK-DSL-016'];
        yield 'nested'=>['time { time { hours 08:00-09:00 } }','EK-DSL-010'];
        yield 'unclosed'=>['time { hours 08:00-09:00','EK-DSL-003'];
        yield 'unterminated quote'=>['time { cron "0 * * * * }','EK-DSL-010'];
        yield 'unterminated comment'=>['time { /* comment }','EK-DSL-010'];
        yield 'invalid cron'=>['time { cron "not cron" }','EK-DSL-018'];
        yield 'bad date'=>['time { after 2025-02-30 }','EK-DSL-011'];
        yield 'relative'=>['time { after tomorrow }','EK-DSL-011'];
        yield 'bad seconds'=>['time { after 2025-05-01T12:00:60Z }','EK-DSL-012'];
        yield 'bad offset'=>['time { before 2025-05-01T12:00:00+24:00 }','EK-DSL-012'];
        yield 'bad hour'=>['time { hours 22:00-06:60 }','EK-DSL-012'];
        yield 'empty weekday'=>['time { weekdays mon,,fri }','EK-DSL-008'];
        yield 'duplicate weekday'=>['time { weekdays mon,mon }','EK-DSL-008'];
        yield 'age overflow'=>['time { session.age 0-999999999999999999999999999 }','EK-DSL-019'];
        yield 'inverted dates'=>['time { between 2025-05-03 and 2025-05-01 }','EK-DSL-006'];
        yield 'inverted age'=>['time { session.age 60-0 }','EK-DSL-009'];
    }

    #[DataProvider('badBlocks')]
    public function testRejectsMalformedOrLossyTimeDsl(string $source,string $code): void
    {
        try {
            (new TimeDslParser('2025-05-03'))->compileInline($source);
            self::fail('Invalid or lossy block accepted.');
        } catch (TimeDslException $e) {
            self::assertSame($code,$e->ekCode);
        }
    }

    public static function blockIds(): iterable
    {
        yield [0];
        yield [-42];
        yield [PHP_INT_MIN];
        yield [PHP_INT_MAX];
    }

    #[DataProvider('blockIds')]
    public function testStandaloneBlockSupportsAllSignedIntegerIds(int $id): void
    {
        self::assertSame([['edge_id'=>$id,'rules'=>[['type'=>'time_window','start_time'=>'22:00','end_time'=>'06:00']]]],
            (new TimeDslParser())->compile(["edge $id time {",'hours 22:00-06:00','}']));
    }

    public function testStandaloneBlockRejectsOverflowAndTrailingInput(): void
    {
        $parser = new TimeDslParser();
        foreach ([
            [['edge 9999999999999999999999999 time {','hours 08:00-09:00','}'],'EK-DSL-019'],
            [['edge 0 time {','hours 08:00-09:00','}','nonsense'],'EK-DSL-016'],
            [['edge invalid time {','hours 08:00-09:00','}'],'EK-DSL-002'],
        ] as [$source,$code]) {
            try {
                $parser->compile($source);
                self::fail('Invalid standalone block accepted.');
            } catch (TimeDslException $e) {
                self::assertSame($code,$e->ekCode);
            }
        }
    }

    public function testCommentsDoNotChangeCompiledConditionsOrCronText(): void
    {
        $body = "/* ignored { } */ hours 22:00-06:00; // comment }\ncron \"*/15 * * * *\"";
        $graph=(new DslGraphLoader())->load(self::source($body));
        self::assertSame(['time_window','cron'],array_map(fn($c)=>$c->rule,$graph->conditionsByEdge[-42]));
        self::assertSame('*/15 * * * *',$graph->conditionsByEdge[-42][1]->params['expression']);
    }

    public static function referenceRequired(): iterable
    {
        yield 'parser'=>[fn()=>(new TimeDslParser())->compileInline('time { only.today }')];
        yield 'flowdsl'=>[fn()=>(new DslGraphLoader())->load(self::source('only.today'))];
        yield 'mermaid'=>[fn()=>(new MermaidImporter(engineVersion:'1.0.0'))->import(self::mermaid('only.today'))];
    }

    #[DataProvider('referenceRequired')]
    public function testOnlyTodayNeverUsesImplicitClock(Closure $compile): void
    {
        try {
            $compile();
            self::fail('Implicit date was accepted.');
        } catch (TimeDslException $e) {
            self::assertSame('EK-DSL-015',$e->ekCode);
            self::assertSame('missing_reference_date',$e->context['reason']);
        }
    }

    private static function mermaid(string $body): string
    {
        return "flowchart TD\n  %% flow: temporal\n  %% lang: es\n  %% root: A\n  A[Start]\n  B((End))\n  A --> B\n  %% edge 1 time {\n  %% ".$body."\n  %% }\n";
    }

    public function testPinnedReferenceSurvivesExportAndReimportOnAnotherDate(): void
    {
        $source=self::source('only.today; hours 22:00-06:00; cron "*/15 * * * *"');
        $clock=new DateTimeImmutable('2025-05-03T02:00:00Z');
        $g=(new SchemaImporter(clock:$clock,timezoneId:'America/Los_Angeles'))->importDsl($source);
        self::assertSame('2025-05-02',$g->conditionsByEdge[-42][0]->params['start_date']);
        self::assertSame('2025-05-02',$g->conditionsByEdge[-42][0]->params['end_date']);
        $exporter=new FlowDslExporter();
        $dsl=$exporter->export($g);
        self::assertStringNotContainsString('only.today',$dsl);
        self::assertStringNotContainsString('TODAY',$dsl);
        $g2=(new SchemaImporter(clock:new DateTimeImmutable('2026-11-25T00:00:00Z')))->importDsl($dsl);
        self::assertEquals($g,$g2);
        $rich=(new MermaidExporter())->export($g,mode:'rich');
        $payload=(new MermaidImporter(engineVersion:'1.0.0'))->import($rich);
        $g3=(new ArrayGraphLoader($payload))->load($g->graphCode);
        self::assertEquals($g,$g3);
        self::assertSame(GraphChecksumCalculator::calculate($g),GraphChecksumCalculator::calculate($g3));
        self::assertSame($dsl,$exporter->export($g3));
    }

    public function testPlainMermaidAndFlowDslCompileIdenticalRules(): void
    {
        $body='only.today; after 2025-05-01T10:00:00+02:00; hours 22:00-06:00; cron "*/15 * * * *"';
        $parser=new TimeDslParser('2025-05-03');
        $g=(new SchemaImporter(timeDslParser:$parser))->importDsl(self::source($body));
        $payload=(new MermaidImporter(engineVersion:'1.0.0',timeDslParser:$parser,generateDsl:true))->import(self::mermaid($body));
        $m=(new ArrayGraphLoader($payload))->load($payload['graph_code']);
        self::assertEquals($g->conditionsByEdge[-42],$m->conditionsByEdge[1]);
        $restored=(new DslGraphLoader())->load($payload['dsl']);
        self::assertEquals($m,$restored);
    }

    public static function temporalCases(): iterable
    {
        // Fixed instants in UTC; engine timezone Madrid (+02:00 in May).
        yield 'after absolute not recurring next morning'=>['after 2025-05-01 10:00','2025-05-02T05:00:00Z',true];
        yield 'before exact time'=>['before 2025-05-03T10:00:01+02:00','2025-05-03T08:00:01Z',true];
        yield 'before expired exact time'=>['before 2025-05-03T10:00:01+02:00','2025-05-03T08:00:02Z',false];
        yield 'before includes whole civil day'=>['before 2025-05-03','2025-05-03T21:59:59Z',true];
        yield 'night and cron match'=>['hours 22:00-06:00; cron "*/15 * * * *"','2025-05-03T00:15:30Z',true];
        yield 'night and cron disagree'=>['hours 22:00-06:00; cron "*/15 * * * *"','2025-05-03T00:16:00Z',false];
        yield 'pinned day last second'=>['only.today','2025-05-03T21:59:59Z',true];
        yield 'pinned day expires'=>['only.today','2025-05-03T22:00:00Z',false];
    }

    #[DataProvider('temporalCases')]
    public function testCompiledRulesMatchRuntimePreviewAndChoice(string $body,string $time,bool $allowed): void
    {
        $g=(new SchemaImporter(timeDslParser:new TimeDslParser('2025-05-03')))->importDsl(self::source($body));
        $e=(new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp((new DateTimeImmutable($time))->getTimestamp()),
            dateTimeEvaluator:new DateTimeEvaluator('Europe/Madrid'),
        );
        $start=$e->start($g,'es');
        self::assertSame($allowed,$start->payload['edges'][0]['enabled']);
        $before=$start->state->toArray();
        try {
            $end=$e->choose($g,$start->state,-42,'es');
            self::assertTrue($allowed);
            self::assertSame(0,$end->state->currentNodeId);
        } catch (\ExecKernel\Exception\ExecKernelException $exception) {
            self::assertFalse($allowed);
            self::assertSame('EK-SEC-NAV-002',$exception->ekCode);
        }
        self::assertSame($before,$start->state->toArray());
    }

    public function testDslFailureEmitsInvalidNotComplete(): void
    {
        $dispatcher=new FlowEventsDispatcher();
        $dispatcher->startCapture();
        try {
            (new DslGraphLoader(dispatcher:$dispatcher))->load(self::source('hours 08:00-09:00; hours 10:00-11:00'));
            self::fail('Malformed block was accepted.');
        } catch (TimeDslException $e) {
            self::assertSame('EK-DSL-014',$e->ekCode);
        } finally {
            $events=$dispatcher->stopCapture();
        }
        self::assertContains('graph_invalid',array_column($events,'event'));
        self::assertNotContains('graph.load.complete',array_column($events,'event'));
    }

    public function testCommentedMermaidBlockDoesNotCloseOnCommentBrace(): void
    {
        $body="hours 22:00-06:00; // ignored }\n  %% /* also }\n  %% ignored */ cron \"*/15 * * * *\"";
        $payload=(new MermaidImporter(engineVersion:'1.0.0'))->import(self::mermaid($body));
        self::assertSame(['time_window','cron'],array_column($payload['conditions'],'rule'));
        self::assertSame('*/15 * * * *',$payload['conditions'][1]['params']['expression']);
    }

    public function testSchemaNeverSilentlyResolvesRawTodayMarker(): void
    {
        $schema=[
            'graph'=>['code'=>'temporal','startNode'=>1],
            'nodes'=>[['id'=>1,'type'=>'decision'],['id'=>2,'type'=>'terminal']],
            'edges'=>[['id'=>1,'from'=>1,'to'=>2,'rules'=>[
                ['type'=>'time_window','start_date'=>'TODAY','end_date'=>'TODAY'],
            ]]],
        ];
        foreach ([new SchemaImporter(),new SchemaImporter(clock:new DateTimeImmutable('2025-05-03T00:00:00Z'))] as $importer) {
            try {
                $importer->importJson($schema);
                self::fail('Raw TODAY marker was silently resolved.');
            } catch (TimeDslException $e) {
                self::assertSame('EK-DSL-015',$e->ekCode);
                self::assertSame('unresolved_today_marker',$e->context['reason']);
            }
        }
    }
}
