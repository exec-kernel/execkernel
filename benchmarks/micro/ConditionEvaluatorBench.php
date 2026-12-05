<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks\Micro;

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Time\SystemTimeProvider;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

/**
 * @BeforeMethods({"setUp"})
 */
final class ConditionEvaluatorBench
{
    private Graph $graph;
    private Edge $edge;
    private ConditionEvaluator $evaluator;
    private SessionState $state;
    private int $timestamp;

    public function setUp(): void
    {
        $this->graph = GraphFixtures::graphWithConditions();
        $edge = $this->graph->edgesById[1] ?? null;
        if (!$edge instanceof Edge) {
            throw new \RuntimeException('Edge fixture missing');
        }

        $this->edge = $edge;
        $this->timestamp = 1700000000;
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = new SystemTimeProvider();
        $this->evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);

        $history = new History([], [1]);
        $context = new Context(['age' => 30]);
        $this->state = new SessionState(
            $this->graph->graphCode,
            1,
            $context,
            $history,
            $this->timestamp,
            $this->timestamp,
            $this->timestamp,
            flowId: $this->graph->graphId,
        );
    }

    /**
     * @Revs(2000)
     * @Iterations(5)
     */
    public function benchEvaluateEdge(): void
    {
        if (!$this->evaluator->evaluateEdge($this->graph,$this->edge,$this->state,'bench',$this->timestamp)->allowed) {
            throw new \LogicException('Condition benchmark did not exercise an allowed edge.');
        }
    }
}
