<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\EdgeConditionBlockedException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class RuntimeEventsTest extends TestCase
{
    public function testStartEmitsSessionCreated(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();
        $sessionId = 'sess-001';
        $timestamp = 1700000000;

        $events = [];
        $payloads = [];

        $engine->on('session.created', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'session.created';
            $payloads['session.created'] = $payload;
        });
        $engine->on('runtime.session_started', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'runtime.session_started';
            $payloads['runtime.session_started'] = $payload;
        });
        $engine->on('session.serialized', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'session.serialized';
            $payloads['session.serialized'] = $payload;
        });

        $engine->start($graph, 'es', new Context(['channel' => 'web']), false, $sessionId, $timestamp);

        self::assertSame(['session.serialized', 'runtime.session_started', 'session.created'], $events);
        self::assertSame(1, $payloads['session.created']['session']['flow_id']);
        self::assertSame(1, $payloads['session.created']['session']['current_node']);
        self::assertSame($sessionId, $payloads['runtime.session_started']['session_id']);
        self::assertSame($timestamp, $payloads['runtime.session_started']['timestamp']);
    }

    public function testNavigationEventsOrderAndPayloadsOnSuccess(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);
        $engine = $this->buildEngine();

        $events = [];
        $payloads = [];
        $expectedOrder = [
            'engine.choose',
            'navigation.start',
            'navigation.edge.validated',
            'navigation.conditions.start',
            'navigation.condition.pass',
            'navigation.cycle.check',
            'navigation.next_node.resolved',
            'session.serialized',
            'navigation.session.updated',
            'navigation.end',
            'engine.transitioned',
            'payload.build',
            'runtime.node_visited',
            'terminal.reached',
            'engine.terminal.reached',
            'runtime.session_finished',
        ];

        foreach ($expectedOrder as $event) {
            $engine->on($event, function (array $payload) use (&$events, &$payloads, $event): void {
                $events[] = $event;
                $payloads[$event][] = $payload;
            });
        }

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 20]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $engine->choose($graph, $state, 10, 'es', null, false, 'sess-002', 1700001234);

        self::assertSame($expectedOrder, $events);
        self::assertSame(1, $payloads['engine.choose'][0]['flow_id']);
        self::assertSame('sess-002', $payloads['engine.choose'][0]['session_id']);
        self::assertSame(1, $payloads['navigation.start'][0]['current_node']);
        self::assertSame(10, $payloads['navigation.start'][0]['selected_edge']);
        self::assertSame(10, $payloads['navigation.edge.validated'][0]['edge']);
        self::assertSame('context_value', $payloads['navigation.condition.pass'][0]['rule']);
        self::assertSame(2, $payloads['navigation.next_node.resolved'][0]['next_node']);
        self::assertSame(2, $payloads['navigation.session.updated'][0]['session']['current_node']);
        self::assertSame('terminal', $payloads['navigation.end'][0]['payload_type']);
        self::assertIsFloat($payloads['navigation.end'][0]['latency_ms']);
        self::assertSame(10, $payloads['engine.transitioned'][0]['edge']);
        self::assertSame(1, $payloads['engine.transitioned'][0]['from_node']);
        self::assertSame(2, $payloads['engine.transitioned'][0]['to_node']);
        self::assertSame('terminal', $payloads['payload.build'][0]['payload_type']);
        self::assertIsFloat($payloads['payload.build'][0]['duration_ms']);
        self::assertSame(2, $payloads['runtime.node_visited'][0]['node']);
        self::assertSame(2, $payloads['terminal.reached'][0]['node']);
        self::assertSame('redirect', $payloads['terminal.reached'][0]['outputs'][0]['type']);
        self::assertSame(2, $payloads['engine.terminal.reached'][0]['node']);
        self::assertSame('redirect', $payloads['engine.terminal.reached'][0]['outputs'][0]['type']);
        self::assertIsFloat($payloads['navigation.condition.pass'][0]['duration_ms']);
    }

    public function testNavigationEventsStopOnConditionFail(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);
        $engine = $this->buildEngine();

        $events = [];
        $payloads = [];
        $expectedOrder = [
            'navigation.start',
            'navigation.edge.validated',
            'navigation.conditions.start',
            'navigation.condition.fail',
        ];

        foreach ($expectedOrder as $event) {
            $engine->on($event, function (array $payload) use (&$events, &$payloads, $event): void {
                $events[] = $event;
                $payloads[$event][] = $payload;
            });
        }

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 12]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        try {
            $engine->choose($graph, $state, 10, 'es', null, false, 'sess-003', 1700009999);
            self::fail('Expected ForbiddenEdgeException was not thrown.');
        } catch (ForbiddenEdgeException $exception) {
            self::assertSame('context_value', $exception->rule);
            self::assertSame('context_value_failed', $exception->reason);
            self::assertSame('context_value', $exception->context['rule']);
            self::assertSame('context_value_failed', $exception->context['reason']);
        }

        self::assertSame($expectedOrder, $events);
        self::assertIsFloat($payloads['navigation.condition.fail'][0]['duration_ms']);
    }

    public function testFlowAndSessionListenersReceiveScopedEvents(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();

        $events = [];
        $engine->onFlow('runtime.session_started', 1, function () use (&$events): void {
            $events[] = 'flow';
        });
        $engine->onSession('runtime.session_started', 'sess-010', function () use (&$events): void {
            $events[] = 'session';
        });

        $engine->start($graph, 'es', null, false, 'sess-010', 1700011111);

        self::assertSame(['flow', 'session'], $events);
    }

    public function testAliasEventsAreEmittedDuringNavigation(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);

        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
        );
        $engine = new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
        );

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 20]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $dispatcher->startCapture();
        $engine->choose($graph, $state, 10, 'es', null, false, 'sess-alias', 1700001234);
        $events = $dispatcher->stopCapture();

        $this->assertAliasEventMatches($events, 'navigation.next_node.resolved', 'navigator.transition');
        $this->assertAliasEventMatches($events, 'navigation.condition.pass', 'condition.evaluate');
    }

    public function testErrorResponseEmitsRuntimeErrorEvents(): void
    {
        $engine = $this->buildEngine();
        $events = [];
        $payloads = [];

        $engine->on('runtime.error_detected', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'error_detected';
            $payloads['runtime.error_detected'][] = $payload;
        });
        $engine->on('runtime.fatal_error', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'fatal_error';
            $payloads['runtime.fatal_error'][] = $payload;
        });
        $engine->on('engine.error', function (array $payload) use (&$events, &$payloads): void {
            $events[] = 'engine_error';
            $payloads['engine.error'][] = $payload;
        });

        $exception = new EdgeConditionBlockedException(10, 'context_value', 'blocked', 'EK-RULE-003', []);
        $payload = $engine->toErrorResponse($exception, 1, 'sess-999', 1700012222);
        self::assertSame('EK-RULE-003', $payload['error']['ek_code']);

        $payload = $engine->toErrorResponse(new \RuntimeException('Boom'), 1, 'sess-999', 1700013333);
        self::assertSame('EK-INT-999', $payload['error']['ek_code']);

        self::assertSame(['error_detected', 'engine_error', 'fatal_error', 'engine_error'], $events);
        self::assertSame('EK-RULE-003', $payloads['engine.error'][0]['error']['ek_code']);
        self::assertSame('Condiciones del edge no satisfechas.', $payloads['engine.error'][0]['error']['message']);
        self::assertSame(EdgeConditionBlockedException::class, $payloads['engine.error'][0]['exception']);
        self::assertSame('EK-INT-999', $payloads['engine.error'][1]['error']['ek_code']);
        self::assertSame('Error inesperado.', $payloads['engine.error'][1]['error']['message']);
        self::assertSame(\RuntimeException::class, $payloads['engine.error'][1]['exception']);
    }

    public function testStartEmitsEngineStartAndPayloadBuild(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngine();
        $sessionId = 'sess-015';
        $timestamp = 1700020000;

        $events = [];
        $payloads = [];
        $expectedOrder = [
            'engine.start',
            'engine.started',
            'payload.build',
            'session.serialized',
            'runtime.session_started',
            'session.created',
        ];

        foreach ($expectedOrder as $event) {
            $engine->on($event, function (array $payload) use (&$events, &$payloads, $event): void {
                $events[] = $event;
                $payloads[$event][] = $payload;
            });
        }

        $engine->start($graph, 'es', null, false, $sessionId, $timestamp);

        self::assertSame($expectedOrder, $events);
        self::assertSame(1, $payloads['engine.start'][0]['flow_id']);
        self::assertSame($sessionId, $payloads['engine.start'][0]['session_id']);
        self::assertSame($timestamp, $payloads['engine.start'][0]['timestamp']);
        self::assertSame(1, $payloads['engine.started'][0]['node']);
        self::assertSame($sessionId, $payloads['engine.started'][0]['session_id']);
        self::assertSame($timestamp, $payloads['engine.started'][0]['timestamp']);
        self::assertSame(1, $payloads['payload.build'][0]['flow_id']);
        self::assertSame('node', $payloads['payload.build'][0]['payload_type']);
        self::assertIsFloat($payloads['payload.build'][0]['duration_ms']);
    }

    public function testGraphLoadEventsOrderAndPayloads(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $events = [];
        $payloads = [];
        $expectedOrder = [
            'graph.load.start',
            'graph.load.nodes.indexed',
            'graph.load.edges.indexed',
            'graph.load.metadata.ready',
            'graph.load.complete',
        ];

        foreach ($expectedOrder as $event) {
            $dispatcher->on($event, function (array $payload) use (&$events, &$payloads, $event): void {
                $events[] = $event;
                $payloads[$event][] = $payload;
            });
        }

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
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
        ];

        $loader = new ArrayGraphLoader($payload, $dispatcher);
        $loader->load(1);

        self::assertSame($expectedOrder, $events);
        foreach ($expectedOrder as $event) {
            self::assertSame(1, $payloads[$event][0]['flow_id']);
        }
    }

    public function testGraphInvalidEventEmittedForArrayLoaderValidationFailure(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $events = [];

        $dispatcher->on('graph_invalid', function (array $payload) use (&$events): void {
            $events[] = $payload;
        });

        $payload = [
            'graph_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 1],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
        ];

        $pluginRegistry = new PluginRegistry();
        $pluginRegistry->addValidator(InvalidGraphDummyValidator::class);

        $loader = new ArrayGraphLoader($payload, $dispatcher, null, $pluginRegistry);

        try {
            $loader->load(1);
        } catch (InvalidGraphStructureException) {
            // Expected invalid graph.
        }

        self::assertCount(1, $events);
        self::assertSame(1, $events[0]['flow_id']);
        self::assertSame('EK-SEC-LOD-001', $events[0]['ek_code']);
        self::assertSame('El grafo no contiene un nodo raíz.', $events[0]['reason']);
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

    private function buildEngine(): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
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

    /**
     * @param array<int, array{event: string, payload: array<string, mixed>}> $events
     */
    private function assertAliasEventMatches(array $events, string $sourceEvent, string $aliasEvent): void
    {
        $source = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === $sourceEvent,
        ));
        $alias = array_values(array_filter(
            $events,
            static fn (array $event): bool => $event['event'] === $aliasEvent,
        ));

        self::assertCount(1, $source);
        self::assertCount(1, $alias);
        self::assertSame($source[0]['payload'], $alias[0]['payload']);
    }
}

final class InvalidGraphDummyValidator implements GraphValidatorInterface
{
    public function validate(array $graphDefinition): void
    {
    }
}
