<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

/**
 * Edge is a value object representing a directed transition between nodes.
 */
final class Edge
{
    /**
     * @param int $id Unique edge identifier within the graph.
     * @param int $fromNode Origin node identifier.
     * @param int $toNode Destination node identifier.
     */
    public function __construct(
        public readonly int $id,
        public readonly int $fromNode,
        public readonly int $toNode,
    ) {
    }
}
