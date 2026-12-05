<?php

declare(strict_types=1);

namespace ExecKernel\Tests\Application\Api;

use ExecKernel\Application\Api\Middleware\HttpRequest;
use ExecKernel\Application\Api\Middleware\ReplayHttpMiddleware;
use ExecKernel\Application\Api\Replay\GraphCodeResolverInterface;
use ExecKernel\Application\Api\Replay\ReplaySessionStoreInterface;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/Fixtures/Benchmarks/GraphFixtures.php';

final class ReplayEndpointsTest extends TestCase
{
    private ReplayHttpMiddleware $middleware;
    private InMemoryReplaySessionStore $store;

    protected function setUp(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
        );
        $replayEngine = new ReplayEngine($navigator, '1.0.0');
        $execKernel = (new ExecKernelFactory())->build();

        $this->store = new InMemoryReplaySessionStore(
            debugTraces: [
                'sess-123' => $this->buildReplayPayload(),
            ],
            stateExports: [
                'sess-123' => $this->buildStateExportPayload(),
            ],
        );

        $loader = new class implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                return GraphFixtures::smallGraph();
            }
        };

        $resolver = new class implements GraphCodeResolverInterface {
            public function resolveGraphCode(int $flowId): string
            {
                return 'graph-101';
            }
        };

        $this->middleware = new ReplayHttpMiddleware(
            $replayEngine,
            $this->store,
            $loader,
            $execKernel,
            $resolver,
        );
    }

    public function testGetReplayExportFiltersRange(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'GET',
            '/api/replay/sess-123',
            [],
            ['range' => '1-1'],
        ));

        self::assertSame(200, $response->getStatus());
        self::assertArrayHasKey('trace_id', $response->getBody());
        self::assertArrayHasKey('replay', $response->getBody());
        self::assertCount(1, $response->getBody()['replay']['session']['steps']);
        self::assertSame(1, $response->getBody()['replay']['session']['steps'][0]['step_number']);
    }

    public function testPostReplaySessionExecutesStrictReplay(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/session/sess-123',
            ['replay_mode' => 'strict'],
        ));

        self::assertSame(200, $response->getStatus());
        self::assertSame('strict', $response->getBody()['mode']);
        self::assertSame(3, $response->getBody()['final_node_id']);
        self::assertSame('baz', $response->getBody()['final_context']['foo']);
        self::assertSame(1, $response->getBody()['final_context']['step']);
    }

    public function testPostReplaySessionUsesStateExportForReevaluation(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/session/sess-123',
            [
                'replay_mode' => 'reeval',
                'source_kind' => 'state_export_scenario',
                'graph_code' => 'graph-101',
            ],
        ));

        self::assertSame(200, $response->getStatus());
        self::assertSame('reeval', $response->getBody()['mode']);
        self::assertSame(3, $response->getBody()['final_node_id']);
        self::assertSame('bar', $response->getBody()['final_context']['foo']);
        self::assertArrayNotHasKey('step', $response->getBody()['final_context']);
    }

    public function testPostReplayPartialRequiresRange(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/partial',
            [
                'session_id' => 'sess-123',
                'replay_mode' => 'strict',
                'start_step' => 0,
            ],
        ));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-API-002', $response->getBody()['error']['ek_code']);
    }

    public function testPostReplayCompareResolvesGraphCode(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/compare',
            [
                'session_id' => 'sess-123',
                'flow_id' => 101,
                'replay_mode' => 'reeval',
                'allow_side_effects' => false,
                'allow_webhooks' => false,
            ],
        ));

        self::assertSame(200, $response->getStatus());
        self::assertSame('reeval', $response->getBody()['mode']);
        self::assertFalse($response->getBody()['has_divergences']);
        $report = $this->store->loadComparisonReport('sess-123');
        self::assertNotNull($report);
        self::assertSame('graph-101', $report['graph_code']);
        self::assertFalse($report['has_divergences']);
    }

    public function testInvalidAllowSideEffectsReturnsApiError(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/session/sess-123',
            [
                'replay_mode' => 'strict',
                'allow_side_effects' => 'nope',
            ],
        ));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-API-001', $response->getBody()['error']['ek_code']);
    }

    public function testInvalidReplayModeReturnsApiError(): void
    {
        $response = $this->middleware->handle(new HttpRequest(
            'POST',
            '/api/replay/session/sess-123',
            ['replay_mode' => 'invalid'],
        ));

        self::assertSame(400, $response->getStatus());
        self::assertSame('EK-API-001', $response->getBody()['error']['ek_code']);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReplayPayload(): array
    {
        return [
            'version' => '1.0',
            'engine_version' => '1.0.0',
            'graph_code' => 'graph-101',
            'flow_id' => 101,
            'session' => [
                'session_id' => 'sess-123',
                'graph_code' => 'graph-101',
                'flow_id' => 101,
                'initial_min_state' => [
                    'node_id' => 1,
                    'context' => ['foo' => 'bar'],
                    'timestamp' => 1700000000,
                ],
                'steps' => [
                    [
                        'step_number' => 0,
                        'node_before' => 1,
                        'node_after' => 2,
                        'selected_edge' => 1,
                        'available_edges' => [1],
                        'context_diff' => ['foo' => 'baz'],
                        'evaluated_conditions' => [],
                        'timestamp' => 1700000001,
                    ],
                    [
                        'step_number' => 1,
                        'node_before' => 2,
                        'node_after' => 3,
                        'selected_edge' => 2,
                        'available_edges' => [2],
                        'context_diff' => ['step' => 1],
                        'evaluated_conditions' => [],
                        'timestamp' => 1700000002,
                    ],
                ],
                'final' => [
                    'node_id' => 3,
                    'outputs' => [],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildStateExportPayload(): array
    {
        return [
            'export_version' => '1.0.0',
            'session_id' => 'sess-123',
            'flow_id' => 101,
            'time_snapshot' => [
                'mode' => 'fixed',
                'timestamp' => 1700000000,
            ],
            'context' => [
                'values' => [
                    'foo' => 'bar',
                ],
            ],
            'history' => [
                'visited_nodes' => [1, 2, 3],
                'used_edges' => [1, 2],
            ],
        ];
    }
}

final class InMemoryReplaySessionStore implements ReplaySessionStoreInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $debugTraces;

    /** @var array<string, array<string, mixed>> */
    private array $stateExports;

    /** @var array<string, array<string, mixed>> */
    private array $comparisonReports;

    /**
     * @param array<string, array<string, mixed>> $debugTraces
     * @param array<string, array<string, mixed>> $stateExports
     * @param array<string, array<string, mixed>> $comparisonReports
     */
    public function __construct(
        array $debugTraces = [],
        array $stateExports = [],
        array $comparisonReports = [],
    )
    {
        $this->debugTraces = $debugTraces;
        $this->stateExports = $stateExports;
        $this->comparisonReports = $comparisonReports;
    }

    public function loadDebugReplayTrace(string $sessionId): ?array
    {
        return $this->debugTraces[$sessionId] ?? null;
    }

    public function loadStateExport(string $sessionId): ?array
    {
        return $this->stateExports[$sessionId] ?? null;
    }

    public function saveComparisonReport(string $sessionId, array $report): void
    {
        $this->comparisonReports[$sessionId] = $report;
    }

    public function loadComparisonReport(string $sessionId): ?array
    {
        return $this->comparisonReports[$sessionId] ?? null;
    }
}
