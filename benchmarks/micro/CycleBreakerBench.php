<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks\Micro;

use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Session\History;

/**
 * @BeforeMethods({"setUp"})
 */
final class CycleBreakerBench
{
    private CycleBreaker $cycleBreaker;
    private History $history;

    public function setUp(): void
    {
        $dispatcher = new FlowEventsDispatcher();
        $this->cycleBreaker = new CycleBreaker($dispatcher);
        $this->history = new History([1, 2, 3], [1, 2, 3, 4]);
    }

    /**
     * @Revs(5000)
     * @Iterations(5)
     */
    public function benchAssertEdgeAllowed(): void
    {
        $this->cycleBreaker->assertEdgeAllowed(4, $this->history, 404, 'bench', 1700000000);
    }
}
