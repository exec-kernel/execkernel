<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

final class ReplayDivergence
{
    public readonly mixed $expected;
    public readonly mixed $actual;
    public readonly array $details;
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        public readonly int $stepNumber,
        public readonly string $type,
        mixed $expected,
        mixed $actual,
        array $details = [],
    ) {
        $this->expected = ReplayEvidence::value($expected, 'expected');
        $this->actual = ReplayEvidence::value($actual, 'actual');
        $this->details = ReplayEvidence::copy($details, 'details');
    }
}
