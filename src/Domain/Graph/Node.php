<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

/**
 * Node is a value object representing a decision or terminal point in the graph.
 */
final class Node
{
    /**
     * @param int $id Unique node identifier within the graph.
     * @param bool $isTerminal Whether the node is terminal (no outgoing transitions).
     */
    public function __construct(
        public readonly int $id,
        public readonly bool $isTerminal = false,
    ) {
    }
}
