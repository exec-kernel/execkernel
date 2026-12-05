<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

final class ReplayStep
{
    public readonly ?array $availableEdges;
    public readonly array $contextDiff;
    public readonly ?array $evaluatedConditions;
    /**
     * @param int[]|null $availableEdges
     * @param array<string, mixed> $contextDiff
     * @param array<int, array<string, mixed>>|null $evaluatedConditions
     */
    public function __construct(
        public readonly int $stepNumber,
        public readonly int $nodeBefore,
        public readonly int $nodeAfter,
        public readonly ?int $selectedEdge,
        ?array $availableEdges = null,
        array $contextDiff = [],
        public readonly ?int $timestamp = null,
        ?array $evaluatedConditions = null,
        public readonly ?string $edgeBlockReason = null,
    ) {
        $this->availableEdges = $availableEdges === null ? null : ReplayEvidence::copy($availableEdges, 'available_edges');
        $this->contextDiff = ReplayEvidence::map($contextDiff, 'context_diff');
        $this->evaluatedConditions = $evaluatedConditions === null ? null : ReplayEvidence::copy($evaluatedConditions, 'evaluated_conditions');
    }
}
