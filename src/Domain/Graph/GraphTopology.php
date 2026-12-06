<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Exception\GraphValidationException;

/** Structural invariants shared by raw validation and the executable aggregate. */
final class GraphTopology
{
    /**
     * Expects validated node and edge references. Does not evaluate conditions or history.
     *
     * @param array<int, bool> $terminalById
     * @param array<int, int[]> $targetsBySource
     */
    public static function assertExecutable(
        int $rootNodeId,
        array $terminalById,
        array $targetsBySource,
        string $graphCode,
    ): void {
        $context = ['graph' => $graphCode];
        $terminalIds = [];
        $sourcesByTarget = [];

        foreach ($terminalById as $nodeId => $isTerminal) {
            $targets = $targetsBySource[$nodeId] ?? [];
            if ($isTerminal) {
                if ($targets !== []) {
                    throw new GraphValidationException('Terminal node has outgoing edges.', $context + ['node_id' => $nodeId], 'EK-GRAPH-021');
                }
                $terminalIds[] = $nodeId;
            } elseif ($targets === []) {
                throw new GraphValidationException('Non-terminal node has no outgoing edges.', $context + ['node_id' => $nodeId], 'EK-GRAPH-020');
            }
            foreach ($targets as $target) {
                $sourcesByTarget[$target][] = $nodeId;
            }
        }

        $fromRoot = self::reachable([$rootNodeId], $targetsBySource);
        foreach ($terminalById as $nodeId => $_) {
            if (!isset($fromRoot[$nodeId])) {
                throw new GraphValidationException('Node is unreachable from the root.', $context + ['node_id' => $nodeId], 'EK-GRAPH-050');
            }
        }

        // With no terminals, this set is empty; otherwise all predecessors of
        // every terminal are found in one iterative, multi-source traversal.
        $toTerminal = self::reachable($terminalIds, $sourcesByTarget);
        foreach ($terminalById as $nodeId => $_) {
            if (!isset($toTerminal[$nodeId])) {
                throw new GraphValidationException(
                    'Node has no structural path to a terminal node.',
                    $context + ['node_id' => $nodeId, 'reason' => $terminalIds === [] ? 'missing_terminal' : 'no_terminal_path'],
                    'EK-GRAPH-051',
                );
            }
        }
    }

    /** @param int[] $starts @param array<int, int[]> $adjacency @return array<int, true> */
    private static function reachable(array $starts, array $adjacency): array
    {
        $visited = array_fill_keys($starts, true);
        $queue = $starts;
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($adjacency[$queue[$i]] ?? [] as $target) {
                if (!isset($visited[$target])) {
                    $visited[$target] = true;
                    $queue[] = $target;
                }
            }
        }

        return $visited;
    }
}
