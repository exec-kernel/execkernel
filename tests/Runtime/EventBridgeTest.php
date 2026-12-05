<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\EventBridgeInterface;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\ExecKernelEvent;
use ExecKernel\Domain\Engine\ExecKernelEventType;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\EdgeConditionBlockedException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\EventBridge\InMemoryEventBridge;
use ExecKernel\Infrastructure\EventBridge\LogEventBridge;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class EventBridgeTest extends TestCase
{
    public function testBridgePublishesMappedEventsDuringStartAndChoose(): void
    {
        $bridge = new CapturingEventBridge();
        $dispatcher = new FlowEventsDispatcher($bridge);
        $engine = $this->buildEngine($dispatcher);
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $engine->start($graph, 'es', new Context(['age' => 20]), false, 'sess-bridge-1', 1700100000);

        $timestamp = 1700100000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 20]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $engine->choose($graph, $state, 10, 'es', null, false, 'sess-bridge-1', 1700100001);

        $types = $bridge->types();
        self::assertContains(ExecKernelEventType::NODE_ENTER, $types);
        self::assertContains(ExecKernelEventType::EDGE_SELECTED, $types);
        self::assertContains(ExecKernelEventType::EDGE_EVALUATED, $types);
        self::assertContains(ExecKernelEventType::CONDITION_CHECK, $types);
        self::assertContains(ExecKernelEventType::SESSION_UPDATED, $types);
        self::assertContains(ExecKernelEventType::PAYLOAD_BUILT, $types);
        self::assertContains(ExecKernelEventType::TERMINAL_REACHED, $types);

        $nodeEnter = $bridge->firstOfType(ExecKernelEventType::NODE_ENTER);
        self::assertNotNull($nodeEnter);
        self::assertSame(1, $nodeEnter->data['node_id']);
        self::assertSame([10], $nodeEnter->data['available_edges']);

        $edgeEvaluated = $bridge->firstOfType(ExecKernelEventType::EDGE_EVALUATED);
        self::assertNotNull($edgeEvaluated);
        self::assertSame(10, $edgeEvaluated->data['edge_id']);
        self::assertSame(1, $edgeEvaluated->data['source_node_id']);
        self::assertSame(2, $edgeEvaluated->data['target_node_id']);
    }

    public function testBridgePublishesConditionFailure(): void
    {
        $bridge = new CapturingEventBridge();
        $dispatcher = new FlowEventsDispatcher($bridge);
        $engine = $this->buildEngine($dispatcher);
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $timestamp = 1700200000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 10]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        try {
            $engine->choose($graph, $state, 10, 'es', null, false, 'sess-bridge-2', 1700200000);
            self::fail('Expected ForbiddenEdgeException was not thrown.');
        } catch (ForbiddenEdgeException $exception) {
            self::assertSame('context_value', $exception->rule);
        }

        $types = $bridge->types();
        self::assertContains(ExecKernelEventType::CONDITION_CHECK, $types);
        self::assertContains(ExecKernelEventType::CONDITION_FAILED, $types);
    }

    public function testBridgePublishesEngineError(): void
    {
        $bridge = new CapturingEventBridge();
        $dispatcher = new FlowEventsDispatcher($bridge);
        $engine = $this->buildEngine($dispatcher);

        $exception = new EdgeConditionBlockedException(10, 'context_value', 'blocked', 'EK-RULE-003', []);
        $payload = $engine->toErrorResponse($exception, 1, 'sess-bridge-3', 1700300000);

        $errorEvent = $bridge->firstOfType(ExecKernelEventType::ENGINE_ERROR);
        self::assertNotNull($errorEvent);
        self::assertSame(EdgeConditionBlockedException::class, $errorEvent->data['exception']);
        self::assertSame($payload['error']['message'], $errorEvent->data['message']);
    }

    public function testInMemoryEventBridgeStoresEvents(): void
    {
        $bridge = new InMemoryEventBridge();
        $event = new ExecKernelEvent(
            ExecKernelEventType::NODE_ENTER,
            ['node_id' => 10],
            1700400000,
            'sess-inmem-1'
        );

        $bridge->publish($event);

        $events = $bridge->events();
        self::assertCount(1, $events);
        self::assertSame($event, $events[0]);
    }

    public function testLogEventBridgeWritesJsonPayload(): void
    {
        $bridge = new LogEventBridge();
        $event = new ExecKernelEvent(
            ExecKernelEventType::TERMINAL_REACHED,
            ['node_id' => 99, 'outputs' => []],
            1700500000,
            'sess-log-1'
        );

        $logFile = tempnam(sys_get_temp_dir(), 'execkernel-log-');
        self::assertNotFalse($logFile);

        $previousLog = ini_get('error_log');
        ini_set('error_log', $logFile);

        try {
            $bridge->publish($event);
        } finally {
            if ($previousLog !== false) {
                ini_set('error_log', $previousLog);
            }
        }

        $contents = file_get_contents($logFile);
        self::assertNotFalse($contents);
        $jsonStart = strpos($contents, '{');
        $jsonPayload = $jsonStart === false ? $contents : substr($contents, $jsonStart);
        $payload = json_decode(trim($jsonPayload), true);
        unlink($logFile);

        self::assertIsArray($payload);
        self::assertSame('terminal.reached', $payload['type']);
        self::assertSame(['node_id' => 99], $payload['data']);
        self::assertSame(1700500000, $payload['timestamp']);
        self::assertSame('sess-log-1', $payload['session_id']);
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

    private function buildEngine(FlowEventsDispatcher $dispatcher): ExecKernel
    {
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
        );
    }
}

final class CapturingEventBridge implements EventBridgeInterface
{
    /** @var list<ExecKernelEvent> */
    public array $events = [];

    public function publish(ExecKernelEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<ExecKernelEventType>
     */
    public function types(): array
    {
        return array_map(static fn (ExecKernelEvent $event): ExecKernelEventType => $event->type, $this->events);
    }

    public function firstOfType(ExecKernelEventType $type): ?ExecKernelEvent
    {
        foreach ($this->events as $event) {
            if ($event->type === $type) {
                return $event;
            }
        }

        return null;
    }
}
