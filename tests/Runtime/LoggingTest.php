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
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class LoggingTest extends TestCase
{
    public function testSessionStartLogsSessionStarted(): void
    {
        $logger = new ArrayExecKernelLogger();
        $engine = $this->buildEngine($logger);
        $graph = $this->buildGraph();

        $engine->start($graph, 'es', new Context(), false, 'sess-1', 1700000000);

        $log = $this->getLog($logger, 'info', 'Session started');
        self::assertNotNull($log);
        self::assertSame('EK-ENGINE-SESSION-START', $log['context']['ek_code']);
        self::assertSame(1, $log['context']['flow_id']);
        self::assertSame('sess-1', $log['context']['session_id']);
    }

    public function testChooseLogsNavigationAndTerminal(): void
    {
        $logger = new ArrayExecKernelLogger();
        $engine = $this->buildEngine($logger);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $initial = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $engine->choose($graph, $initial, 10, 'es', null, false, 'sess-2', $timestamp);

        $navigationLog = $this->getLog($logger, 'info', 'Navigation step');
        self::assertNotNull($navigationLog);
        self::assertSame('EK-ENGINE-NAVIGATION-STEP', $navigationLog['context']['ek_code']);
        self::assertSame(10, $navigationLog['context']['edge_id']);

        $terminalLog = $this->getLog($logger, 'info', 'Terminal node reached');
        self::assertNotNull($terminalLog);
        self::assertSame('EK-ENGINE-TERMINAL-REACHED', $terminalLog['context']['ek_code']);
        self::assertSame(2, $terminalLog['context']['node_id']);
    }

    public function testConditionBlockedLogsWarning(): void
    {
        $logger = new ArrayExecKernelLogger();
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, null, null, $logger);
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

        $result = $evaluator->evaluateEdge($graph, $edge, $state, 'sess-3');

        self::assertFalse($result->allowed);
        $log = $this->getLog($logger, 'warning', 'Condition blocked edge');
        self::assertNotNull($log);
        self::assertSame('EK-RULE-003', $log['context']['ek_code']);
        self::assertSame(10, $log['context']['edge_id']);
    }

    public function testCycleDetectedLogsError(): void
    {
        $logger = new ArrayExecKernelLogger();
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, null, null, $logger);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($evaluator, $cycleBreaker, $dispatcher, logger: $logger);
        $graph = $this->buildGraph();

        $timestamp = 1700000000;
        $history = new History([10], [1]);
        $state = new SessionState($graph->graphCode, 1, new Context(), $history, $timestamp, $timestamp, $timestamp, flowId: 1);

        try {
            $navigator->navigate($graph, $state, 10, null, 'sess-4', $timestamp);
            self::fail('Expected CycleBreakerViolationException was not thrown.');
        } catch (CycleBreakerViolationException) {
            $log = $this->getLog($logger, 'error', 'Cycle detected');
            self::assertNotNull($log);
            self::assertSame('EK-SEC-CYC-001', $log['context']['ek_code']);
            self::assertSame(10, $log['context']['edge_id']);
        }
    }

    public function testErrorLogsEngineError(): void
    {
        $logger = new ArrayExecKernelLogger();
        $engine = $this->buildEngine($logger);

        $engine->toErrorResponse(new EdgeNotFoundException(999), 1, 'sess-5', 1700000000);

        $log = $this->getLog($logger, 'error', 'Engine error');
        self::assertNotNull($log);
        self::assertSame('EK-SELECT-001', $log['context']['ek_code']);
        self::assertSame(1, $log['context']['flow_id']);
    }

    private function buildEngine(ArrayExecKernelLogger $logger): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider, null, null, null, null, $logger);
        $navigator = new Navigator(
            $evaluator,
            new CycleBreaker($dispatcher),
            $dispatcher,
            logger: $logger,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            logger: $logger,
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

    /**
     * @return array{level: string, message: string, context: array<string, mixed>}|null
     */
    private function getLog(ArrayExecKernelLogger $logger, string $level, string $message): ?array
    {
        foreach ($logger->entries() as $entry) {
            if ($entry['level'] === $level && $entry['message'] === $message) {
                return $entry;
            }
        }

        return null;
    }
}
