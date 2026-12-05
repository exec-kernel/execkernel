<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DebugPayloadBuilder;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\PayloadTooLargeException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class DebugPayloadTest extends TestCase
{
    public function testDebugPayloadIncludesConditionTraces(): void
    {
        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'context_value',
                'params' => ['key' => 'age', 'operator' => '>=', 'value' => 18],
            ],
        ]);
        $engine = $this->buildEngine();

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(['age' => 12]), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        $productionPayload = $engine->getPayload($graph, $state, 'es');
        self::assertArrayNotHasKey('debug', $productionPayload);

        $debugPayload = $engine->getPayload($graph, $state, 'es', true);
        self::assertArrayHasKey('debug', $debugPayload);

        $edgeTrace = $debugPayload['debug']['edges'][0];
        self::assertSame(10, $edgeTrace['edge_id']);
        self::assertFalse($edgeTrace['allowed']);
        self::assertSame('condition', $edgeTrace['blocked']['type']);
        self::assertSame('context_value_failed', $edgeTrace['blocked']['reason']);
        self::assertSame('context_value', $edgeTrace['conditions'][0]['rule']);
        self::assertSame('fail', $edgeTrace['conditions'][0]['result']);
    }

    public function testFinalPayloadBudgetCheckRunsAfterHooksAndDebug(): void
    {
        $graph = $this->buildGraph();
        $engine = $this->buildEngineWithOutputHook(new OversizedPayloadHook());

        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);

        try {
            $engine->getPayload($graph, $state, 'es', true);
            self::fail('Expected PayloadTooLargeException to be thrown.');
        } catch (PayloadTooLargeException $exception) {
            self::assertSame('node', $exception->context['payload_type'] ?? null);
            self::assertSame(PerformanceBudget::NODE_PAYLOAD_MAX_BYTES, $exception->context['max_bytes'] ?? null);
            self::assertSame(1, $exception->context['node_id'] ?? null);
            self::assertGreaterThan(
                PerformanceBudget::NODE_PAYLOAD_MAX_BYTES,
                $exception->context['size_bytes'] ?? 0,
            );
        }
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

    private function buildEngine(): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $conditionEvaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($conditionEvaluator, $cycleBreaker, $dispatcher);

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            debugPayloadBuilder: new DebugPayloadBuilder(),
        );
    }

    private function buildEngineWithOutputHook(PayloadOutputHookInterface $hook): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $conditionEvaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($conditionEvaluator, $cycleBreaker, $dispatcher);
        $pluginRegistry = new PluginRegistry();

        $pluginRegistry->addOutputHook($hook::class, static fn () => $hook);

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            debugPayloadBuilder: new DebugPayloadBuilder(),
            pluginRegistry: $pluginRegistry,
        );
    }
}

final class OversizedPayloadHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        $payload['hook_payload'] = str_repeat('A', PerformanceBudget::NODE_PAYLOAD_MAX_BYTES + 1024);

        return $payload;
    }
}
