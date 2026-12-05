<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Exporter;

use ExecKernel\Domain\Graph\Graph;
use Symfony\Component\Yaml\Yaml;

/** Portable flat definition of a loaded Graph; never reorder semantic lists. */
final class GraphSchemaExporter
{
    public function toPayload(Graph $graph): array
    {
        $p = [
            'graph_code'=>$graph->graphCode,
            'graph_id'=>$graph->graphId,
            'root_node_id'=>$graph->rootNodeId,
            'graph_version'=>$graph->graphVersion,
            'dsl_version'=>$graph->dslVersion,
            'schema_version'=>$graph->schemaVersion,
            'default_lang'=>$graph->defaultLang,
            'allowed_langs'=>$graph->allowedLangs,
            'nodes'=>[], 'edges'=>[], 'labels'=>[], 'metadata'=>[],
            'outputs'=>[], 'conditions'=>[],
            'webhooks'=>$graph->graphWebhooks,
        ];

        foreach ($graph->nodesById as $id=>$node) {
            $entry=['id'=>$node->id,'is_terminal'=>$node->isTerminal];
            if (array_key_exists($id,$graph->webhooksByNode)) {
                $entry['webhooks']=$graph->webhooksByNode[$id];
            }
            $p['nodes'][]=$entry;
            foreach ($graph->metadataByNode[$id] as $metadata) {
                $p['metadata'][]=[
                    'id'=>$metadata->id,'node_id'=>$metadata->nodeId,'lang'=>$metadata->lang,
                    'title'=>$metadata->title,'subtitle'=>$metadata->subtitle,
                    'description'=>$metadata->description,'extras'=>$metadata->extras,
                ];
            }
            foreach ($graph->outputsByNode[$id] as $output) {
                $p['outputs'][]=[
                    'node_id'=>$id,'type'=>$output->type,'url'=>$output->url,'label'=>$output->label,
                    'open_behavior'=>$output->openBehavior,'lang'=>$output->lang,'content'=>$output->content,
                ];
            }
        }
        foreach ($graph->edgesById as $id=>$edge) {
            $entry=['id'=>$id,'from'=>$edge->fromNode,'to'=>$edge->toNode];
            if (array_key_exists($id,$graph->webhooksByEdge)) {
                $entry['webhooks']=$graph->webhooksByEdge[$id];
            }
            $p['edges'][]=$entry;
            foreach ($graph->labelsByEdge[$id] as $label) {
                $p['labels'][]=[
                    'edge_id'=>$id,'lang'=>$label->lang,'text'=>$label->text,
                    'description'=>$label->description,'extras'=>$label->extras,
                ];
            }
            foreach ($graph->conditionsByEdge[$id] as $condition) {
                $p['conditions'][]=['edge_id'=>$id]+$condition->toArray();
            }
        }

        return $p;
    }

    public function export(Graph $graph, string $format='json'): string
    {
        $payload=$this->toPayload($graph);
        $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
        // PHP arrays represent both lists and maps. A supported value must
        // survive the corresponding parser with its original keys and types.
        if (json_decode($json,true,512,JSON_THROW_ON_ERROR)!==$payload) {
            throw new \UnexpectedValueException('Graph cannot be represented without loss in JSON.');
        }
        if ($format==='json') {
            return $json;
        }
        if ($format==='yaml'||$format==='yml') {
            $yaml=Yaml::dump($payload,8,2);
            if (Yaml::parse($yaml)!==$payload) {
                throw new \UnexpectedValueException('Graph cannot be represented without loss in YAML.');
            }
            return $yaml;
        }
        throw new \InvalidArgumentException('Unsupported graph schema export format.');
    }
}
