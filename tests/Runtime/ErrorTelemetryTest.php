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
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Observability\ErrorTelemetryEmitterInterface;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class ErrorTelemetryTest extends TestCase
{
    public function testConditionBlockedEmitsTelemetryEvent(): void
    {
        $emitter = new ArrayErrorTelemetryEmitter();
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, null, null, null, null, $emitter);
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 10]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $edge = $graph->edgesById[10];

        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-telemetry', $timestamp);

        self::assertFalse($result->allowed);

        $event = $emitter->last();
        self::assertSame('execkernel.error', $event['event_type']);
        self::assertSame('EK-RULE-003', $event['error_code']);
        self::assertSame('BLOCKER', $event['severity']);
        self::assertSame(1, $event['flow_id']);
        self::assertSame(10, $event['edge_id']);
        self::assertSame('sess-telemetry', $event['session_id']);
    }

    public function testToErrorResponseEmitsTelemetryEvent(): void
    {
        $emitter = new ArrayErrorTelemetryEmitter();
        $engine = $this->buildEngine($emitter);

        $engine->toErrorResponse(new EdgeNotFoundException(999), 1, 'sess-error', 1700000000);

        $event = $emitter->last();
        self::assertSame('execkernel.error', $event['event_type']);
        self::assertSame('EK-SELECT-001', $event['error_code']);
        self::assertSame('BLOCKER', $event['severity']);
        self::assertSame(1, $event['flow_id']);
        self::assertSame(999, $event['edge_id']);
        self::assertSame('sess-error', $event['session_id']);
    }

    private function buildEngine(ArrayErrorTelemetryEmitter $emitter): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            errorTelemetryEmitter: $emitter,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $conditions = []): Graph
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
            'conditions' => $conditions,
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
}

final class ArrayErrorTelemetryEmitter implements ErrorTelemetryEmitterInterface
{
    /**
     * @var array<int, array<string, mixed>>
     */
    private array $entries = [];

    /**
     * @param array<string, mixed> $event
     */
    public function emit(array $event): void
    {
        $this->entries[] = $event;
    }

    /**
     * @return array<string, mixed>
     */
    public function last(): array
    {
        if ($this->entries === []) {
            return [];
        }

        return $this->entries[array_key_last($this->entries)];
    }
}
