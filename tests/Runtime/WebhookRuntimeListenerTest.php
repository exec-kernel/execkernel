<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Webhooks\AsyncWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\WebhookQueueInterface;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class WebhookRuntimeListenerTest extends TestCase
{
    public function testWebhookConfigResolutionPrefersEdgeAndNode(): void
    {
        $graph = $this->buildGraph([
            'webhooks' => [
                ['url' => 'https://graph.example/hooks', 'events' => ['execkernel.node.enter', 'execkernel.session.update']],
            ],
            'node_webhooks' => [
                1 => [
                    ['url' => 'https://node.example/hooks', 'events' => ['execkernel.node.enter', 'execkernel.session.update']],
                ],
            ],
            'edge_webhooks' => [
                10 => [
                    ['url' => 'https://edge.example/hooks', 'events' => ['execkernel.edge.traverse']],
                ],
            ],
        ]);

        $dispatcher = new FlowEventsDispatcher();
        $capturing = new CapturingWebhookDispatcher();
        $listener = new WebhookRuntimeListener($graph, $capturing);
        $listener->subscribe($dispatcher);

        $engine = $this->buildEngine($dispatcher);
        $start = $engine->start($graph,'es',new Context(['channel'=>'web']),sessionId:'sess-001',timestamp:1700000000);
        self::assertCount(2,$capturing->calls);
        self::assertSame('https://node.example/hooks',$capturing->calls[0]['config']['url']);
        self::assertSame('execkernel.node.enter',$capturing->calls[0]['payload']['event']);
        $engine->choose($graph,$start->state,10,'es',sessionId:'sess-001',timestamp:1700000100);

        $edgeCall = null;
        foreach ($capturing->calls as $call) {
            if (($call['payload']['event'] ?? null) === 'execkernel.edge.traverse') {
                $edgeCall = $call;
                break;
            }
        }

        self::assertNotNull($edgeCall);
        self::assertSame('https://edge.example/hooks', $edgeCall['config']['url']);
    }

    public function testSigningConfigurationIsPassedToDeliveryAdapter(): void
    {
        $graph = $this->buildGraph(['webhooks'=>[
            ['url'=>'https://signed.example/hooks','events'=>['execkernel.node.enter'],'secret'=>'test-secret'],
        ]]);
        $dispatcher = new FlowEventsDispatcher();
        $capturing = new CapturingWebhookDispatcher();
        (new WebhookRuntimeListener($graph,$capturing))->subscribe($dispatcher);
        $this->buildEngine($dispatcher)->start($graph,'es',sessionId:'sess-002',timestamp:1700000200);
        self::assertSame('test-secret',$capturing->calls[0]['config']['secret']);
        self::assertArrayNotHasKey('secret',$capturing->calls[0]['payload']);
        self::assertArrayHasKey('delivery_id',$capturing->calls[0]['payload']);
    }

    public function testWebhookDispatchErrorsDoNotBlockEngine(): void
    {
        $graph = $this->buildGraph([
            'webhooks' => [
                ['url' => 'https://fails.example/hooks', 'events' => ['execkernel.node.enter']],
            ],
        ]);

        $dispatcher = new FlowEventsDispatcher();
        $listener = new WebhookRuntimeListener($graph, new ThrowingWebhookDispatcher());
        $listener->subscribe($dispatcher);

        $engine = $this->buildEngine($dispatcher);

        $result = $engine->start($graph, 'es', new Context(['channel' => 'web']), false, 'sess-003', 1700000300);

        self::assertSame(1, $result->state->currentNodeId);
        self::assertSame('node', $result->payload['type']);
    }

    public function testAsyncDispatcherQueuesWebhookDelivery(): void
    {
        $graph = $this->buildGraph([
            'webhooks' => [
                ['url' => 'https://queue.example/hooks', 'events' => ['execkernel.node.enter', 'execkernel.session.update']],
            ],
        ]);

        $dispatcher = new FlowEventsDispatcher();
        $queue = new CapturingWebhookQueue();
        $listener = new WebhookRuntimeListener($graph, new AsyncWebhookDispatcher($queue));
        $listener->subscribe($dispatcher);

        $this->buildEngine($dispatcher)->start($graph,'es',new Context(['channel'=>'web']),sessionId:'sess-004',timestamp:1700000400);

        self::assertCount(2, $queue->items);
        self::assertSame('https://queue.example/hooks', $queue->items[0]['config']['url']);
        self::assertSame('execkernel.node.enter', $queue->items[0]['payload']['event']);
    }

    /**
     * @param array<string, mixed> $webhookOverrides
     */
    private function buildGraph(array $webhookOverrides = []): Graph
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
            'labels' => [],
            'metadata' => [],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com/next', 'label' => 'Continuar'],
            ],
            'conditions' => [],
        ];

        if (isset($webhookOverrides['webhooks'])) {
            $payload['webhooks'] = $webhookOverrides['webhooks'];
        }

        if (isset($webhookOverrides['node_webhooks'])) {
            foreach ($payload['nodes'] as $index => $node) {
                $nodeId = $node['id'];
                if (isset($webhookOverrides['node_webhooks'][$nodeId])) {
                    $payload['nodes'][$index]['webhooks'] = $webhookOverrides['node_webhooks'][$nodeId];
                }
            }
        }

        if (isset($webhookOverrides['edge_webhooks'])) {
            foreach ($payload['edges'] as $index => $edge) {
                $edgeId = $edge['id'];
                if (isset($webhookOverrides['edge_webhooks'][$edgeId])) {
                    $payload['edges'][$index]['webhooks'] = $webhookOverrides['edge_webhooks'][$edgeId];
                }
            }
        }

        return (new ArrayGraphLoader($payload))->load(1);
    }

    private function buildEngine(FlowEventsDispatcher $dispatcher): ExecKernel
    {
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $navigator = new Navigator($evaluator, $cycleBreaker, $dispatcher);
        $payloadBuilder = new PayloadBuilder();

        return new ExecKernel(
            $navigator,
            $payloadBuilder,
            $dispatcher,
        );
    }
}

final class CapturingWebhookDispatcher implements WebhookDispatcherInterface
{
    /**
     * @var list<array{config: array<string, mixed>, payload: array<string, mixed>}>
     */
    public array $calls = [];

    public function dispatch(array $webhookConfig, array $payload): void
    {
        $this->calls[] = [
            'config' => $webhookConfig,
            'payload' => $payload,
        ];
    }
}

final class ThrowingWebhookDispatcher implements WebhookDispatcherInterface
{
    public function dispatch(array $webhookConfig, array $payload): void
    {
        throw new RuntimeException('Webhook dispatch failed.');
    }
}

final class CapturingWebhookQueue implements WebhookQueueInterface
{
    /**
     * @var list<array{config: array<string, mixed>, payload: array<string, mixed>}>
     */
    public array $items = [];

    public function enqueue(array $webhookConfig, array $payload): void
    {
        $this->items[] = [
            'config' => $webhookConfig,
            'payload' => $payload,
        ];
    }
}
