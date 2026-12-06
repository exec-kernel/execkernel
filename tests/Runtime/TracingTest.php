<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\EdgeNotFoundException;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\ArrayExecKernelLogger;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\TraceEmitterInterface;
use ExecKernel\Observability\TraceLevel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class TracingTest extends TestCase
{
    public function testDebugTraceEmitsAllEventsWithRequiredPayload(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::DEBUG);
        $engine = $this->buildEngine($traceEmitter);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-trace', $timestamp);
        $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-trace', $timestamp + 10);

        $events = $traceEmitter->events();

        foreach (['NodeEnter', 'EdgeEvaluation', 'ConditionCheck', 'ConditionResult', 'EdgeSelected', 'StateTransition', 'TerminalReached'] as $expected) {
            self::assertContains($expected, $events);
        }

        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('NodeEnter'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('EdgeEvaluation'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('ConditionCheck'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('ConditionResult'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('EdgeSelected'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('StateTransition'));
        $this->assertTraceHasEnvelope($traceEmitter->firstEvent('TerminalReached'));

        $nodeEnter = $traceEmitter->firstEvent('NodeEnter');
        self::assertSame(1, $nodeEnter['payload']['flow_id']);
        self::assertSame(1, $nodeEnter['payload']['node_id']);

        $edgeEvaluation = $traceEmitter->firstEvent('EdgeEvaluation');
        self::assertSame(10, $edgeEvaluation['payload']['edge_id']);
        self::assertSame(1, $edgeEvaluation['payload']['from']);
        self::assertSame(2, $edgeEvaluation['payload']['to']);

        $conditionCheck = $traceEmitter->firstEvent('ConditionCheck');
        self::assertSame(10, $conditionCheck['payload']['edge_id']);
        self::assertSame('context_value', $conditionCheck['payload']['rule']);
        self::assertArrayNotHasKey('input',$conditionCheck['payload']);
        self::assertArrayNotHasKey('actual',$conditionCheck['payload']);

        $conditionResult = $traceEmitter->firstEvent('ConditionResult');
        self::assertSame(10, $conditionResult['payload']['edge_id']);
        self::assertTrue($conditionResult['payload']['result']);

        $edgeSelected = $traceEmitter->firstEvent('EdgeSelected');
        self::assertSame(10, $edgeSelected['payload']['edge_id']);
        self::assertSame(2, $edgeSelected['payload']['next_node']);

        $stateTransition = $traceEmitter->firstEvent('StateTransition');
        self::assertSame(1, $stateTransition['payload']['old_state']['node_id']);
        self::assertSame(2, $stateTransition['payload']['new_state']['node_id']);
    }

    public function testBasicTraceFiltersEvents(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::BASIC);
        $engine = $this->buildEngine($traceEmitter);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-basic', $timestamp);
        $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-basic', $timestamp + 10);

        $events = $traceEmitter->events();

        self::assertContains('NodeEnter', $events);
        self::assertContains('EdgeSelected', $events);
        self::assertContains('TerminalReached', $events);
        self::assertNotContains('EdgeEvaluation', $events);
        self::assertNotContains('ConditionCheck', $events);
        self::assertNotContains('ConditionResult', $events);
        self::assertNotContains('StateTransition', $events);
    }

    public function testDetailedTraceIncludesConditionsAndStateTransitions(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::DETAILED);
        $engine = $this->buildEngine($traceEmitter);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-detailed', $timestamp);
        $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-detailed', $timestamp + 10);

        $events = $traceEmitter->events();

        self::assertContains('NodeEnter', $events);
        self::assertContains('EdgeEvaluation', $events);
        self::assertContains('ConditionCheck', $events);
        self::assertContains('ConditionResult', $events);
        self::assertContains('EdgeSelected', $events);
        self::assertContains('StateTransition', $events);
        self::assertContains('TerminalReached', $events);
    }

    public function testOperationalTraceEventsEmitAtBasicLevel(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::BASIC);
        $engine = $this->buildEngine($traceEmitter);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-otel', $timestamp);
        $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-otel', $timestamp + 10);

        $events = $traceEmitter->events();

        self::assertContains('engine.start', $events);
        self::assertContains('engine.choose', $events);
        self::assertContains('condition.evaluate', $events);
        self::assertContains('navigator.transition', $events);
        self::assertContains('payload.build', $events);
    }

    public function testCycleBreakerBlockEmitsOperationalTraceEvent(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::BASIC);
        $engine = $this->buildEngine($traceEmitter);
        $graph = $this->buildCycleGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', null, false, 'sess-cycle', $timestamp);
        $stepOne = $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-cycle', $timestamp + 10);
        $stepTwo = $engine->choose($graph, $stepOne->state, 11, 'es', null, false, 'sess-cycle', $timestamp + 20);

        try {
            $engine->choose($graph, $stepTwo->state, 10, 'es', null, false, 'sess-cycle', $timestamp + 30);
            self::fail('Expected CycleBreakerViolationException to be thrown.');
        } catch (CycleBreakerViolationException) {
        }

        self::assertContains('cyclebreaker.block', $traceEmitter->events());
    }

    public function testEngineErrorEmitsOperationalTraceEvent(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::BASIC);
        $engine = $this->buildEngine($traceEmitter);

        $engine->toErrorResponse(new EdgeNotFoundException(404), 1, 'sess-error', 1700000000);

        self::assertContains('engine.error', $traceEmitter->events());
    }

    public function testTraceContextUsesExistingTraceParent(): void
    {
        $traceEmitter = new ArrayTraceEmitter(TraceLevel::DEBUG, '1234567890abcdef1234567890abcdef');
        $logger = new ArrayExecKernelLogger();
        $engine = $this->buildEngine($traceEmitter, $logger);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $start = $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-trace', $timestamp);
        $engine->choose($graph, $start->state, 10, 'es', null, false, 'sess-trace', $timestamp + 10);

        $nodeEnter = $traceEmitter->firstEvent('NodeEnter');
        self::assertSame('1234567890abcdef1234567890abcdef', $nodeEnter['trace_id']);

        $logs = $logger->entries();
        self::assertNotEmpty($logs);
        self::assertSame('1234567890abcdef1234567890abcdef', $logs[0]['context']['trace_id']);
    }

    private function assertTraceHasEnvelope(array $trace): void
    {
        self::assertArrayHasKey('ts', $trace);
        self::assertArrayHasKey('session_id', $trace);
        self::assertArrayNotHasKey('trace_id', $trace);
        self::assertArrayHasKey('event', $trace);
        self::assertArrayHasKey('payload', $trace);
        self::assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z/', $trace['ts']);
        self::assertArrayNotHasKey('span_id',$trace);
    }

    private function buildEngine(ArrayTraceEmitter $traceEmitter, ?LoggerAdapterInterface $logger = null): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, null, null, null, $traceEmitter);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            traceEmitter: $traceEmitter,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            logger: $logger,
            traceEmitter: $traceEmitter,
        );
    }

    private function buildGraph(): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'conditions' => [
                [
                    'edge_id' => 10,
                    'rule' => 'context_value',
                    'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
                ],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'default_lang' => 'es',
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    private function buildCycleGraph(): Graph
    {
        $payload = [
            'graph_id' => 2,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
                ['id' => 12, 'from' => 2, 'to' => 3],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Ir a 2'],
                ['edge_id' => 11, 'lang' => 'es', 'text' => 'Volver a 1'],
                ['edge_id' => 12, 'lang' => 'es', 'text' => 'Finalizar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Loop'],
                ['id' => 3, 'node_id' => 3, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 3, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Finalizar'],
            ],
            'default_lang' => 'es',
        ];

        return (new ArrayGraphLoader($payload))->load(2);
    }
}

final class ArrayTraceEmitter implements TraceEmitterInterface
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $entries = [];

    public function __construct(private readonly string $level, private readonly ?string $activeTraceId = null)
    {
    }

    /**
     * @param array<string, mixed> $trace
     */
    public function emit(array $trace): void
    {
        $this->entries[] = $trace;
    }

    public function level(): string
    {
        return $this->level;
    }

    public function shouldEmit(string $event): bool
    {
        return TraceLevel::allows($this->level, $event);
    }

    public function getCurrentTraceId(): ?string
    {
        return $this->activeTraceId;
    }

    public function getCurrentSpanId(): ?string
    {
        return null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @return string[]
     */
    public function events(): array
    {
        return array_map(static fn (array $entry): string => $entry['event'], $this->entries);
    }

    /**
     * @return array<string, mixed>
     */
    public function firstEvent(string $event): array
    {
        foreach ($this->entries as $entry) {
            if (($entry['event'] ?? null) === $event) {
                return $entry;
            }
        }

        return [];
    }
}
