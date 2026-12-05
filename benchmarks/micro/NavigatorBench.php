<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks\Micro;

use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Time\SystemTimeProvider;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

/**
 * @BeforeMethods({"setUp"})
 */
final class NavigatorBench
{
    private Graph $graph;
    private Navigator $navigator;
    private SessionState $state;
    private int $edgeId;
    private int $timestamp;

    public function setUp(): void
    {
        $this->graph = GraphFixtures::graphWithConditions();
        $this->edgeId = 1;
        $this->timestamp = 1700000000;

        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = new SystemTimeProvider();
        $conditionEvaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $cycleBreaker = new CycleBreaker($dispatcher);
        $this->navigator = new Navigator($conditionEvaluator, $cycleBreaker, $dispatcher);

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
     * @Revs(1000)
     * @Iterations(5)
     */
    public function benchNavigate(): void
    {
        $result=$this->navigator->navigate($this->graph,$this->state,$this->edgeId,null,'bench',$this->timestamp);
        if ($result->currentNodeId!==2 || $this->state->currentNodeId!==1) {
            throw new \LogicException('Navigator benchmark did not traverse its expected edge.');
        }
    }
}
