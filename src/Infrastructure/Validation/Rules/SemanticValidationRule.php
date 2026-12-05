<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Domain\Graph\GraphTopology;
use ExecKernel\Exception\MissingRootException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class SemanticValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        $rootId = $data->rootNodeId();
        $nodesById = $data->nodesById();
        if (!is_int($rootId) || !isset($nodesById[$rootId])) {
            throw new MissingRootException();
        }

        $terminalById = [];
        foreach ($nodesById as $nodeId => $node) {
            $terminalById[$nodeId] = ($node['is_terminal'] ?? false) === true;
        }
        $targetsBySource = [];
        foreach ($data->edgesFromNode() as $nodeId => $edges) {
            foreach ($edges as $edge) {
                $target = $edge['to'] ?? null;
                if (is_int($target) && isset($nodesById[$target])) {
                    $targetsBySource[$nodeId][] = $target;
                }
            }
        }

        GraphTopology::assertExecutable($rootId, $terminalById, $targetsBySource, $data->graphCode());
    }
}
