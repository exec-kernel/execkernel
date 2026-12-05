<?php

declare(strict_types=1);

namespace ExecKernel\Optimizer;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Validation\Rules\StructuralValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\NodeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\EdgeValidationRule;
use ExecKernel\Infrastructure\Validation\Rules\SemanticValidationRule;
use ExecKernel\Exception\ExecKernelException;

final class GraphScanner
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function scan(Graph $graph): array
    {
        $findings = [];

        foreach ($graph->nodesById as $nodeId => $node) {
            if (!$node instanceof Node) {
                continue;
            }

            if ($graph->defaultLang!==null && !isset($graph->metadataByNode[$nodeId][$graph->defaultLang])) {
                $findings[]=$this->finding(OptimizerReport::CODE_STR_OPTIONAL_METADATA,OptimizerReport::SEVERITY_INFO,
                    'Default-language metadata is absent; optional in flexible graphs.',['nodeId'=>$nodeId,'lang'=>$graph->defaultLang]);
            }
            $edges = $graph->edgesFrom[$nodeId] ?? [];
            if (!$node->isTerminal && $edges === []) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_NO_OUTGOING_EDGES,
                    OptimizerReport::SEVERITY_ERROR,
                    sprintf('Node %d has no outgoing edges but is not terminal.', $nodeId),
                    ['nodeId' => $nodeId]
                );
            }
        }

        foreach ($graph->edgesById as $edgeId => $edge) {
            if (!$edge instanceof Edge) {
                continue;
            }

            if (!array_key_exists($edge->fromNode, $graph->nodesById) || !array_key_exists($edge->toNode, $graph->nodesById)) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_DANGLING_EDGE,
                    OptimizerReport::SEVERITY_ERROR,
                    sprintf('Edge %d references a missing node.', $edgeId),
                    ['edgeId' => $edgeId]
                );
            }

            if ($edge->fromNode === $edge->toNode) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_ILLEGAL_CYCLE,
                    OptimizerReport::SEVERITY_ERROR,
                    sprintf('Edge %d creates an illegal self-loop.', $edgeId),
                    ['edgeId' => $edgeId, 'nodeId' => $edge->fromNode]
                );
            }
        }

        return $findings;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function scanRaw(RawGraphData $data): array
    {
        $findings = [];
        try {
            (new StructuralValidationRule())->validate($data);
        } catch (ExecKernelException $e) {
            return [$this->finding(OptimizerReport::CODE_STR_INVALID_GRAPH,OptimizerReport::SEVERITY_ERROR,
                $e->getMessage(),['ek_code'=>$e->ekCode,'details'=>$e->context])];
        }
        $nodesById = $data->nodesById();
        $edgesFrom = $data->edgesFromNode();

        foreach ($nodesById as $nodeId => $node) {
            $isTerminal = ($node['is_terminal'] ?? false) === true;
            $edges = $edgesFrom[$nodeId] ?? [];
            if (!$isTerminal && $edges === []) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_NO_OUTGOING_EDGES,
                    OptimizerReport::SEVERITY_ERROR,
                    sprintf('Node %d has no outgoing edges but is not terminal.', $nodeId),
                    ['nodeId' => $nodeId]
                );
            }
        }

        foreach ($data->edges() as $edge) {
            $edgeId = $edge['id'] ?? null;
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_int($from) || !is_int($to) || !array_key_exists($from, $nodesById) || !array_key_exists($to, $nodesById)) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_DANGLING_EDGE,
                    OptimizerReport::SEVERITY_ERROR,
                    'Edge references a missing node.',
                    ['edgeId' => $edgeId]
                );
                continue;
            }

            if ($from === $to) {
                $findings[] = $this->finding(
                    OptimizerReport::CODE_STR_ILLEGAL_CYCLE,
                    OptimizerReport::SEVERITY_ERROR,
                    sprintf('Edge %s creates an illegal self-loop.', (string) $edgeId),
                    ['edgeId' => $edgeId, 'nodeId' => $from]
                );
            }
        }

        // Do not attempt topology checks over dangling edges. Report the
        // canonical first structural violation when the simple scan is clean.
        if ($findings===[]) {
            foreach ([new NodeValidationRule(),new EdgeValidationRule(),new SemanticValidationRule()] as $validator) {
                try {
                    $validator->validate($data);
                } catch (ExecKernelException $e) {
                    $findings[]=$this->finding(OptimizerReport::CODE_STR_INVALID_GRAPH,OptimizerReport::SEVERITY_ERROR,
                        $e->getMessage(),['ek_code'=>$e->ekCode,'details'=>$e->context]);
                    break;
                }
            }
        }
        return $findings;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function finding(string $code, string $severity, string $message, array $context = []): array
    {
        return array_merge([
            'code' => $code,
            'severity' => $severity,
            'message' => $message,
        ], $context);
    }
}
