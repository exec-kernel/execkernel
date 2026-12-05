<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine\Rules;

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Session\SessionState;

final class VisitedNodeRule implements RuleInterface
{
    public function getType(): string
    {
        return 'visited_node';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function evaluate(array $params, Edge $edge, SessionState $state, ?\DateTimeImmutable $now = null): ConditionEvaluationResult
    {
        $params = RuleParameterContract::validate($this->getType(), $params);

        $nodeId = $params['node_id'];
        $mustBeVisited = $params['must_be_visited'];
        $visited = $state->history->hasNode($nodeId);
        $allowed = $mustBeVisited ? $visited : !$visited;

        if (!$allowed) {
            return ConditionEvaluationResult::blocked($this->getType(), 'visited_node_failed', [
                'node_id' => $nodeId,
                'must_be_visited' => $mustBeVisited,
            ]);
        }

        return ConditionEvaluationResult::allowed();
    }

}
