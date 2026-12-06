<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class NodeValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        $nodesById = $data->nodesById();
        $edgesFrom = $data->edgesFromNode();
        $rootId = $data->rootNodeId();
        if (!is_int($rootId) || !isset($nodesById[$rootId])) {
            throw new \ExecKernel\Exception\MissingRootException();
        }
        if (($nodesById[$rootId]['is_terminal'] ?? false) === true) {
            throw new GraphValidationException(
                'Root node cannot be terminal.',
                ['node_id' => $rootId],
                'EK-GRAPH-020'
            );
        }

        foreach ($nodesById as $nodeId => $node) {
            $isTerminal = $node['is_terminal'] ?? false;
            $outgoing = $edgesFrom[$nodeId] ?? [];
            if ($isTerminal === true && $outgoing !== []) {
                throw new GraphValidationException(
                    'Terminal node has outgoing edges.',
                    ['node_id' => $nodeId],
                    'EK-GRAPH-021'
                );
            }
            if ($isTerminal !== true && $outgoing === []) {
                throw new GraphValidationException(
                    'Non-terminal node has no outgoing edges.',
                    ['node_id' => $nodeId],
                    'EK-GRAPH-020'
                );
            }
            if ($isTerminal !== true) {
                foreach ($outgoing as $edge) {
                    $to = $edge['to'] ?? null;
                    if (!is_int($to)) {
                        throw new GraphValidationException(
                            'Non-terminal node has no outgoing edge.',
                            ['node_id' => $nodeId, 'edge' => $edge],
                            'EK-GRAPH-030'
                        );
                    }
                }
            }
        }
    }
}
