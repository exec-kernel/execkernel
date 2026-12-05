<?php

declare(strict_types=1);

namespace ExecKernel\Application;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;

/** Read-only graph projection shared by local and remote adapters. */
final class GraphInspection
{
    /** @return array{nodes: array, edges: array, labels: array} */
    public static function fromGraph(Graph $graph): array
    {
        $nodes = [];
        foreach ($graph->nodesById as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            $nodes[] = [
                'id' => $node->id,
                'isTerminal' => $node->isTerminal,
            ];
        }

        $edges = [];
        foreach ($graph->edgesById as $edge) {
            if (!$edge instanceof Edge) {
                continue;
            }

            $edges[] = [
                'id' => $edge->id,
                'fromNode' => $edge->fromNode,
                'toNode' => $edge->toNode,
            ];
        }

        $labels = [];
        foreach ($graph->labelsByEdge as $labelsByLang) {
            if (!is_array($labelsByLang)) {
                continue;
            }

            foreach ($labelsByLang as $label) {
                if ($label instanceof EdgeLabel) {
                    $labels[] = [
                        'edgeId' => $label->edgeId,
                        'lang' => $label->lang,
                        'text' => $label->text,
                        'description' => $label->description,
                        'extras' => $label->extras,
                    ];
                    continue;
                }

                if (is_array($label)) {
                    $labels[] = $label;
                }
            }
        }

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'labels' => $labels,
        ];
    }
}
