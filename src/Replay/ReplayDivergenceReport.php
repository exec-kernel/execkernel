<?php

declare(strict_types=1);

namespace ExecKernel\Replay;

final class ReplayDivergenceReport
{
    public readonly array $divergences;

    /**
     * @param ReplayDivergence[] $divergences
     */
    public function __construct(array $divergences = [])
    {
        if (!array_is_list($divergences)) ReplayEvidence::reject('divergences_invalid');
        $copy = [];
        foreach ($divergences as $divergence) {
            if (!$divergence instanceof ReplayDivergence) ReplayEvidence::reject('divergences_invalid');
            $copy[] = $divergence;
        }
        $this->divergences = $copy;
    }

    public function hasDivergences(): bool
    {
        return $this->divergences !== [];
    }
}
