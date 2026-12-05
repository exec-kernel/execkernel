<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Validation\Rules;

use ExecKernel\Exception\DuplicateEdgeIdException;
use ExecKernel\Exception\DuplicateNodeIdException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\MissingRootException;
use ExecKernel\Infrastructure\Validation\GraphValidationRuleInterface;
use ExecKernel\Infrastructure\Validation\RawGraphData;

final class StructuralValidationRule implements GraphValidationRuleInterface
{
    public function validate(RawGraphData $data): void
    {
        foreach ([
            'nodes' => $data->nodes(), 'edges' => $data->edges(),
            'labels' => $data->labels(), 'metadata' => $data->metadata(),
            'outputs' => $data->outputs(), 'conditions' => $data->conditions(),
        ] as $collection => $rows) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new GraphValidationException('Fila de grafo inválida.', ['collection' => $collection]);
                }
            }
        }

        $nodes = $data->nodes();
        if ($nodes === []) {
            throw new MissingRootException();
        }

        $nodeIds = [];
        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            if (!is_int($id)) {
                throw new GraphValidationException(
                    'Nodo sin id válido.',
                    ['node' => $node],
                    'EK-GRAPH-003'
                );
            }
            if (array_key_exists($id, $nodeIds)) {
                throw new DuplicateNodeIdException($id);
            }
            $nodeIds[$id] = true;
        }

        $edgeIds = [];
        foreach ($data->edges() as $edge) {
            $id = $edge['id'] ?? null;
            if (!is_int($id)) {
                throw new GraphValidationException(
                    'Edge sin id válido.',
                    ['edge' => $edge],
                    'EK-GRAPH-004'
                );
            }
            if (array_key_exists($id, $edgeIds)) {
                throw new DuplicateEdgeIdException($id);
            }
            $edgeIds[$id] = true;
        }

        $root = $data->rootNodeId();
        if (!is_int($root) || !isset($nodeIds[$root])) {
            throw new MissingRootException();
        }
    }
}
