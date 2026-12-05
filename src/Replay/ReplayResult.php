<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

final class ReplayResult
{
    public readonly array $finalContext;
    public readonly array $steps;
    public readonly ?array $recordedFinal;
    public readonly ?array $reconstructedHistory;
    public readonly array $sourceMetadata;
    /**
     * @param ReplayStep[] $steps
     */
    public function __construct(
        public readonly ReplayMode $mode,
        public readonly int $finalNodeId,
        array $finalContext,
        array $steps,
        public readonly ReplayDivergenceReport $divergenceReport,
        public readonly ?string $evidenceLevel = null,
        public readonly ?bool $terminalVerified = null,
        public readonly ?int $finalTimestamp = null,
        ?array $recordedFinal = null,
        ?array $reconstructedHistory = null,
        public readonly ?string $targetGraphCode = null,
        public readonly ?string $targetGraphVersion = null,
        public readonly ?string $targetDslVersion = null,
        public readonly ?string $targetEngineVersion = null,
        public readonly ?int $attemptedStepCount = null,
        public readonly ?string $timeBasis = null,
        array $sourceMetadata = [],
        public readonly ?bool $historicalComparisonComplete = null,
        public readonly ?string $stopReason = null,
        public readonly ?int $completedStepCount = null,
    ) {
        $this->sourceMetadata = ReplayEvidence::map($sourceMetadata, 'source_metadata');
        $this->finalContext = ReplayEvidence::map($finalContext, 'final_context');
        $this->steps = ReplayEvidence::steps($steps);
        $this->recordedFinal = $recordedFinal === null ? null : ReplayEvidence::copy($recordedFinal, 'recorded_final');
        $this->reconstructedHistory = $reconstructedHistory === null ? null : ReplayEvidence::copy($reconstructedHistory, 'history');
    }
}
