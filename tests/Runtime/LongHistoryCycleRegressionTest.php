<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\CycleBreakerViolationException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use PHPUnit\Framework\TestCase;

final class LongHistoryCycleRegressionTest extends TestCase
{
    public function testCompleteSessionStillBlocksFirstLoopEdgeAfterFormerLimit(): void
    {
        $length = PerformanceBudget::HISTORY_MAX_LENGTH + 2;
        $nodes = [];
        $edges = [];
        for ($id = 1; $id <= $length; ++$id) {
            $nodes[] = new Node($id);
            $edges[$id][] = new Edge($id, $id, $id === $length ? 2 : $id + 1);
        }
        $terminal = $length + 1;
        $nodes[] = new Node($terminal, true);
        $edges[2][] = new Edge($terminal, 2, $terminal);
        $graph = new Graph('long-history-cycle', $nodes, rootNodeId: 1, graphId: 1, edgesFrom: $edges,
            outputsByNode: [$terminal => [new TerminalOutput($terminal, 'content', content: 'Done')]]);
        $timestamp = 1700000000;
        $engine = (new ExecKernelFactory())->build(timeProvider: FixedTimeProvider::fromTimestamp($timestamp));
        $state = $engine->start($graph, 'es', timestamp: $timestamp)->state;
        self::assertSame('preserve', $state->history->toArray()['overflow_policy']);
        for ($edge = 1; $edge <= $length; ++$edge) {
            $state = $engine->choose($graph, $state, $edge, 'es', timestamp: $timestamp)->state;
        }
        self::assertSame(2, $state->currentNodeId);
        self::assertSame(range(1, $length), $state->history->edges());
        self::assertCount($length + 1, $state->history->nodes());

        // The serialized session must carry the same guarantee on resume.
        $state = SessionState::fromArray($state->toArray());
        $before = $state->toArray();
        try {
            $engine->choose($graph, $state, 2, 'es', timestamp: $timestamp);
            self::fail('A used edge must remain blocked after 256 transitions.');
        } catch (CycleBreakerViolationException $exception) {
            self::assertSame('EK-SEC-CYC-001', $exception->ekCode);
            self::assertSame($before, $state->toArray());
        }
        $final = $engine->choose($graph, $state, $terminal, 'es', timestamp: $timestamp);
        self::assertSame($terminal, $final->state->currentNodeId);
        self::assertSame('terminal', $final->payload['type']);
        self::assertCount($length + 1, $final->state->history->edges());
    }
}
