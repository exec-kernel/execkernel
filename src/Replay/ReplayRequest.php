<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

use ExecKernel\Domain\Graph\Graph;

final class ReplayRequest
{
    public readonly array $initialContext;
    public readonly array $steps;
    public readonly ?array $recordedFinal;
    public readonly ?array $initialHistory;
    public readonly array $sourceMetadata;
    /**
     * @param array<string, mixed> $initialContext
     * @param ReplayStep[] $steps
     */
    public function __construct(
        public readonly ReplayMode $mode,
        public readonly int $initialNodeId,
        array $initialContext,
        public readonly int $initialTimestamp,
        array $steps,
        public readonly ?Graph $graph = null,
        public readonly ?string $graphCode = null,
        public readonly ?int $flowId = null,
        public readonly ?string $engineVersion = null,
        public readonly ?bool $allowSideEffects = null,
        public readonly ?bool $allowWebhooks = null,
        public readonly ?string $graphVersion = null,
        public readonly ?string $dslVersion = null,
        ?array $recordedFinal = null,
        public readonly ?bool $expectedTerminal = true,
        public readonly int $firstStepNumber = 0,
        ?array $initialHistory = null,
        public readonly ?int $createdAt = null,
        public readonly ?int $lastTransitionAt = null,
        public readonly ?int $fixedEvaluationTimestamp = null,
        array $sourceMetadata = [],
    ) {
        $this->sourceMetadata = ReplayEvidence::map($sourceMetadata, 'source_metadata');
        $this->initialContext = ReplayEvidence::map($initialContext, 'initial_context');
        $this->steps = ReplayEvidence::steps($steps);
        $this->initialHistory = $initialHistory === null ? null : ReplayEvidence::map($initialHistory, 'initial_history');
        $this->recordedFinal = $recordedFinal === null ? null : ReplayEvidence::map($recordedFinal, 'recorded_final');
        foreach (['graphCode', 'graphVersion', 'dslVersion', 'engineVersion'] as $field) {
            ReplayEvidence::token($this->$field, $field);
        }
    }
}
