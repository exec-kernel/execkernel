<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks\Micro;

use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

/**
 * @BeforeMethods({"setUp"})
 */
final class PayloadBuilderBench
{
    private Graph $graph;
    private PayloadBuilder $builder;
    private SessionState $nodeState;
    private SessionState $terminalState;

    public function setUp(): void
    {
        $this->graph = GraphFixtures::smallGraph();
        $this->builder = new PayloadBuilder();
        $timestamp = 1700000000;

        $this->nodeState = new SessionState(
            $this->graph->graphCode,
            1,
            new Context([]),
            new History([], [1]),
            $timestamp,
            $timestamp,
            $timestamp,
            flowId: $this->graph->graphId,
        );

        $terminalNodeId = array_key_last($this->graph->nodesById);
        if (!is_int($terminalNodeId)) {
            throw new \RuntimeException('Terminal node fixture missing');
        }

        $this->terminalState = new SessionState(
            $this->graph->graphCode,
            $terminalNodeId,
            new Context([]),
            new History([], [$terminalNodeId]),
            $timestamp,
            $timestamp,
            $timestamp,
            flowId: $this->graph->graphId,
        );
    }

    /**
     * @Revs(2000)
     * @Iterations(5)
     */
    public function benchBuildNodePayload(): void
    {
        if (($this->builder->build($this->graph,$this->nodeState,'es')['type'] ?? null)!=='node') {
            throw new \LogicException('Expected decision payload.');
        }
    }

    /**
     * @Revs(2000)
     * @Iterations(5)
     */
    public function benchBuildTerminalPayload(): void
    {
        if (($this->builder->build($this->graph,$this->terminalState,'es')['type'] ?? null)!=='terminal') {
            throw new \LogicException('Expected terminal payload.');
        }
    }
}
