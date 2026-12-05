<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;

final class WebhookConfigResolver
{
    public function __construct(private readonly Graph $graph) {}

    /** @return list<array{config:array,subscription_id:string}> */
    public function resolve(string $event, ?int $nodeId, ?int $edgeId): array
    {
        $levels=[];
        if ($edgeId !== null) {
            $edge=$this->graph->edgesById[$edgeId] ?? null;
            if (!$edge instanceof Edge) {
                return [];
            }
            $levels[]=['edge:'.$edgeId,$this->graph->webhooksByEdge[$edgeId] ?? []];
            $nodeId=$edge->fromNode;
        }
        if ($nodeId !== null) {
            if (!isset($this->graph->nodesById[$nodeId])) {
                return [];
            }
            $levels[]=['node:'.$nodeId,$this->graph->webhooksByNode[$nodeId] ?? []];
        }
        $levels[]=['graph',$this->graph->graphWebhooks];
        foreach ($levels as [$scope,$configs]) {
            $matches=[];
            foreach ($configs as $index=>$config) {
                if (!is_array($config['events'] ?? null) || !in_array($event,$config['events'],true)) {
                    continue;
                }
                $matches[]=[
                    'config'=>$config,
                    'subscription_id'=>hash('sha256',serialize([
                        $this->graph->graphCode,$this->graph->graphVersion,$scope,$index,$config['url'] ?? null,
                    ])),
                ];
            }
            if ($matches!==[]) {
                return $matches;
            }
        }
        return [];
    }
}
