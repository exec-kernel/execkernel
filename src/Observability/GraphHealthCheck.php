<?php

declare(strict_types=1);

namespace ExecKernel\Observability;

use ExecKernel\Domain\Graph\Graph;

final class GraphHealthCheck implements HealthCheckInterface
{
    /**
     * Create a health check for a loaded graph instance.
     *
     * @param Graph $graph Graph to validate.
     * @param string $checkName Name used in health reports.
     */
    public function __construct(
        private readonly Graph $graph,
        private readonly string $checkName = 'graph',
    ) {
    }

    /**
     * Return the health check name.
     */
    public function name(): string
    {
        return $this->checkName;
    }

    /**
     * Evaluate graph structure and return a health report.
     */
    public function check(): HealthReport
    {
        $reasons = [];
        $nodeCount = count($this->graph->nodesById);

        if ($nodeCount === 0) {
            $reasons[] = 'graph_has_no_nodes';
        }

        $root=$this->graph->rootNodeId;
        if (!isset($this->graph->nodesById[$root])||$this->graph->nodesById[$root]->isTerminal) {
            $reasons[]='graph_invalid_root';
        } else {
            $visited=[$root=>true];$queue=[$root];
            for ($i=0;$i<count($queue);++$i) {
                foreach ($this->graph->edgesFrom[$queue[$i]]??[] as $edge) {
                    if (!isset($visited[$edge->toNode])) { $visited[$edge->toNode]=true;$queue[]=$edge->toNode; }
                }
            }
            if (count($visited)!==$nodeCount) { $reasons[]='graph_has_unreachable_nodes'; }
        }
        $reverse=[];$terminalPaths=[];$queue=[];
        foreach ($this->graph->nodesById as $node) {
            if ($node->isTerminal) { $terminalPaths[$node->id]=true;$queue[]=$node->id; }
        }
        foreach ($this->graph->edgesById as $edge) { $reverse[$edge->toNode][]=$edge->fromNode; }
        for ($i=0;$i<count($queue);++$i) {
            foreach ($reverse[$queue[$i]]??[] as $from) {
                if (!isset($terminalPaths[$from])) { $terminalPaths[$from]=true;$queue[]=$from; }
            }
        }
        if (count($terminalPaths)!==$nodeCount) { $reasons[]='graph_has_no_terminal_path'; }

        $details = [
            'graph_id' => $this->graph->graphId,
            'graph_code'=>$this->graph->graphCode,'graph_version'=>$this->graph->graphVersion,
            'node_count' => $nodeCount,
            'root_count' => 1,
            'root_node_id' => $root,
        ];

        if ($reasons !== []) {
            return HealthReport::unhealthy($this->name(), $reasons, $details);
        }

        return HealthReport::healthy($this->name(), $details);
    }
}
