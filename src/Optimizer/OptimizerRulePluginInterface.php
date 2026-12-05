<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

use ExecKernel\Domain\Graph\Graph;

interface OptimizerRulePluginInterface
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function analyze(Graph $graph): array;
}
