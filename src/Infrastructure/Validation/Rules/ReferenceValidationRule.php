<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class ReferenceValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        $nodesById = $data->nodesById();
        $edgesById = $data->edgesById();

        foreach ($data->edges() as $edge) {
            $edgeId = $edge['id'] ?? null;
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_int($from) || !is_int($to) || !array_key_exists($from, $nodesById) || !array_key_exists($to, $nodesById)) {
                throw new GraphValidationException(
                    'Edge has invalid references.',
                    ['edge_id' => $edgeId, 'from' => $from, 'to' => $to],
                    'EK-GRAPH-010'
                );
            }
        }

        foreach ($data->metadata() as $metadata) {
            $nodeId = $metadata['node_id'] ?? null;
            if (!is_int($nodeId) || !array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException(
                    'Orphaned metadata.',
                    ['metadata' => $metadata],
                    'EK-GRAPH-011'
                );
            }
        }

        foreach ($data->outputs() as $output) {
            $nodeId = $output['node_id'] ?? null;
            if (!is_int($nodeId) || !array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException(
                    'Output has an invalid node.',
                    ['output' => $output],
                    'EK-GRAPH-011'
                );
            }
        }

        foreach ($data->conditions() as $condition) {
            $edgeId = $condition['edge_id'] ?? null;
            if (!is_int($edgeId) || !array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException(
                    'Condition has an invalid edge_id.',
                    ['condition' => $condition],
                    'EK-GRAPH-010'
                );
            }
        }
    }
}
