<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;

final class SelectedEdgeRule implements RuleInterface
{
    public function getType(): string
    {
        return 'selected_edge';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function evaluate(array $params, Edge $edge, SessionState $state, ?\DateTimeImmutable $now = null): ConditionEvaluationResult
    {
        $params = RuleParameterContract::validate($this->getType(), $params);

        $edgeId = $params['edge_id'];
        $mustBeUsed = $params['must_be_used'];
        $used = $state->history->hasEdge($edgeId);
        $allowed = $mustBeUsed ? $used : !$used;

        if (!$allowed) {
            return ConditionEvaluationResult::blocked($this->getType(), 'selected_edge_failed', [
                'edge_id' => $edgeId,
                'must_be_used' => $mustBeUsed,
            ]);
        }

        return ConditionEvaluationResult::allowed();
    }

}
