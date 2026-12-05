<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Exception\ReplayMissingSessionDataException;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayMode;
use ExecKernel\Replay\ReplayRequest;
use ExecKernel\Replay\ReplayStep;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Runtime/bootstrap.php';
require_once __DIR__ . '/../../src/Replay/ReplayMode.php';
require_once __DIR__ . '/../../src/Replay/ReplayStep.php';
require_once __DIR__ . '/../../src/Replay/ReplayRequest.php';
require_once __DIR__ . '/../../src/Replay/ReplayDivergence.php';
require_once __DIR__ . '/../../src/Replay/ReplayDivergenceReport.php';
require_once __DIR__ . '/../../src/Replay/ReplayResult.php';
require_once __DIR__ . '/../../src/Replay/ReplayEngine.php';
require_once __DIR__ . '/../../src/Exception/ReplayException.php';
require_once __DIR__ . '/../../src/Exception/ReplayMissingSessionDataException.php';
require_once __DIR__ . '/../../src/Exception/ReplayIncompatibleEngineVersionException.php';
require_once __DIR__ . '/../../src/Exception/ReplayNonDeterministicRuleException.php';

final class ReplayEngineTest extends TestCase
{
    public function testStrictReplayWithoutGraphUsesInternalConsistency(): void
    {
        $engine = $this->buildReplayEngine();
        $request = new ReplayRequest(
            mode: ReplayMode::STRICT,
            initialNodeId: 1,
            initialContext: ['step' => 0],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(0, 1, 2, 10, [10], ['step' => 1], 1700000001, []),
                new ReplayStep(1, 2, 3, 20, [20], ['step' => 2], 1700000002, []),
            ],
        );

        $result = $engine->replay($request);

        self::assertSame(3, $result->finalNodeId);
        self::assertSame(['step' => 2], $result->finalContext);
        self::assertFalse($result->divergenceReport->hasDivergences());
    }

    public function testReevaluationReplayDetectsDivergences(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();
        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 16],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        ['edge_id' => 10, 'rule' => 'context_value', 'result' => false],
                    ],
                ),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 1,
            engineVersion: '1.0.0',
        );

        $result = $engine->replay($request);

        self::assertTrue($result->divergenceReport->hasDivergences());
        self::assertSame('edge_blocked', $result->divergenceReport->divergences[0]->type);
    }

    public function testStrictReplayFailsWhenEdgeDoesNotMatchNodeAfter(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();
        $request = new ReplayRequest(
            mode: ReplayMode::STRICT,
            initialNodeId: 1,
            initialContext: ['step' => 0],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(0, 1, 3, 10, [10], ['step' => 1], 1700000001, [['edge_id'=>10,'rule'=>'context_value','result'=>true]]),
            ],
            graph: $graph,
        );

        $this->expectException(ReplayMissingSessionDataException::class);
        $this->expectExceptionMessage('Datos de sesión incompletos o inconsistentes para replay.');

        $engine->replay($request);
    }

    public function testStrictReplayFailsWhenFinalNodeIsNotTerminal(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithNonTerminalEnd();
        $request = new ReplayRequest(
            mode: ReplayMode::STRICT,
            initialNodeId: 1,
            initialContext: ['step' => 0],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(0, 1, 2, 10, [10], ['step' => 1], 1700000001, []),
            ],
            graph: $graph,
        );

        $this->expectException(ReplayMissingSessionDataException::class);
        $this->expectExceptionMessage('Datos de sesión incompletos o inconsistentes para replay.');

        $engine->replay($request);
    }

    public function testStrictReplayFailsWhenEvaluatedConditionsAreIncomplete(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::STRICT,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(0, 1, 2, 10, [10], [], 1700000001, []),
            ],
            graph: $graph,
        );

        try {
            $engine->replay($request);
            self::fail('Expected ReplayMissingSessionDataException was not thrown.');
        } catch (ReplayMissingSessionDataException $exception) {
            self::assertSame('evaluated_conditions_incomplete', $exception->context['reason'] ?? null);
        }
    }

    public function testStrictReplayFailsWhenEvaluatedConditionsContainUnexpectedRule(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::STRICT,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        ['edge_id' => 10, 'rule' => 'context_value', 'result' => true],
                        ['edge_id' => 10, 'rule' => 'visited_node', 'result' => true],
                    ],
                ),
            ],
            graph: $graph,
        );

        try {
            $engine->replay($request);
            self::fail('Expected ReplayMissingSessionDataException was not thrown.');
        } catch (ReplayMissingSessionDataException $exception) {
            self::assertSame('evaluated_conditions_invalid', $exception->context['reason'] ?? null);
        }
    }

    public function testReevaluationReplaySuppressesSideEffectsByDefault(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $calls = 0;
        $dispatcher->on('navigation.start', function () use (&$calls): void {
            $calls++;
        });

        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $engine = new ReplayEngine(
            new Navigator(
                new ConditionEvaluator([], $dispatcher, $timeProvider),
                new CycleBreaker($dispatcher),
                $dispatcher,
            ),
            '1.0.0',
        );
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        ['edge_id' => 10, 'rule' => 'context_value', 'result' => true],
                    ],
                ),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 1,
            engineVersion: '1.0.0',
        );

        $engine->replay($request);

        self::assertSame(0, $calls);
    }

    public function testReevaluationReplayRejectsSideEffectsEvenWhenEnabled(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $calls = 0;
        $dispatcher->on('navigation.start', function () use (&$calls): void {
            $calls++;
        });

        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $engine = new ReplayEngine(
            new Navigator(
                new ConditionEvaluator([], $dispatcher, $timeProvider),
                new CycleBreaker($dispatcher),
                $dispatcher,
            ),
            '1.0.0',
        );
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        ['edge_id' => 10, 'rule' => 'context_value', 'result' => true],
                    ],
                ),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 1,
            engineVersion: '1.0.0',
            allowSideEffects: true,
            allowWebhooks: true,
        );

        try {
            $engine->replay($request);
            self::fail('Replay must not invoke the live navigator.');
        } catch (ReplayMissingSessionDataException $exception) {
            self::assertSame('replay_effects_forbidden', $exception->context['reason']);
        }

        self::assertSame(0, $calls);
    }

    public function testGraphCodeTakesPrecedenceOverFlowId(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(0, 1, 2, 10, [10], [], 1700000001),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 999,
            engineVersion: '1.0.0',
        );

        $result = $engine->replay($request);

        self::assertSame(2, $result->finalNodeId);
        self::assertFalse($result->divergenceReport->hasDivergences());
    }

    public function testReevaluationReplayReportsRuleOutcomeMismatch(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        [
                            'edge_id' => 10,
                            'rule' => 'context_value',
                            'result' => false,
                            'details' => ['note' => 'expected_block'],
                        ],
                    ],
                ),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 1,
            engineVersion: '1.0.0',
        );

        $result = $engine->replay($request);

        self::assertTrue($result->divergenceReport->hasDivergences());
        self::assertSame('rule_outcome_mismatch', $result->divergenceReport->divergences[0]->type);
        self::assertSame(false, $result->divergenceReport->divergences[0]->expected['result']);
        self::assertSame(true, $result->divergenceReport->divergences[0]->actual['result']);
    }

    public function testReevaluationReplayReportsMissingAndUnexpectedRules(): void
    {
        $engine = $this->buildReplayEngine();
        $graph = $this->buildGraphWithAgeRule();

        $request = new ReplayRequest(
            mode: ReplayMode::REEVALUATION,
            initialNodeId: 1,
            initialContext: ['age' => 20],
            initialTimestamp: 1700000000,
            steps: [
                new ReplayStep(
                    0,
                    1,
                    2,
                    10,
                    [10],
                    [],
                    1700000001,
                    [
                        [
                            'edge_id' => 10,
                            'rule' => 'visited_node',
                            'result' => true,
                        ],
                    ],
                ),
            ],
            graph: $graph,
            graphCode: 'graph-replay',
            flowId: 1,
            engineVersion: '1.0.0',
        );

        $result = $engine->replay($request);

        $types = array_map(
            static fn ($divergence): string => $divergence->type,
            $result->divergenceReport->divergences,
        );

        self::assertContains('rule_missing', $types);
        self::assertContains('rule_unexpected', $types);
    }

    private function buildReplayEngine(): ReplayEngine
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);

        return new ReplayEngine(
            new Navigator(
                new ConditionEvaluator([], $dispatcher, $timeProvider),
                new CycleBreaker($dispatcher),
                $dispatcher,
            ),
            '1.0.0',
        );
    }

    private function buildGraphWithAgeRule(): Graph
    {
        $payload = [
            'graph_id' => 1,
            'graph_code' => 'graph-replay',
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
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com/done', 'label' => 'Finalizar'],
            ],
        ];

        return (new ArrayGraphLoader($payload))->load('graph-replay');
    }

    private function buildGraphWithNonTerminalEnd(): Graph
    {
        $payload = [
            'graph_id' => 2,
            'graph_code' => 'graph-non-terminal-end',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => false],
                ['id' => 3, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
                ['id' => 11, 'from' => 2, 'to' => 3],
            ],
        ];

        return (new ArrayGraphLoader($payload))->load('graph-non-terminal-end');
    }
}
