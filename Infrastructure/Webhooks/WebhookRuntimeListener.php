<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Webhooks;

use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Graph;

final class WebhookRuntimeListener implements RuntimeEventListenerInterface
{
    private readonly WebhookPayloadBuilder $payloadBuilder;
    private readonly WebhookConfigResolver $resolver;
    private ?\Closure $failureObserver;

    public function __construct(
        private readonly Graph $graph,
        private readonly WebhookDispatcherInterface $dispatcher,
        ?WebhookPayloadBuilder $payloadBuilder = null,
        ?WebhookConfigResolver $resolver = null,
        ?callable $failureObserver = null,
    ) {
        $this->payloadBuilder=$payloadBuilder ?? new WebhookPayloadBuilder();
        $this->resolver=$resolver ?? new WebhookConfigResolver($graph);
        $this->failureObserver=$failureObserver===null ? null : \Closure::fromCallable($failureObserver);
    }

    public function subscribe(FlowEventsDispatcher $dispatcher): void
    {
        $key='webhook:'.hash('sha256',serialize([$this->graph->graphCode,$this->graph->graphVersion]));
        if (!$dispatcher->claimIntegration($key,$this)) {
            return;
        }
        foreach (['runtime.session_started','runtime.node_visited','navigation.session.updated',
            'navigation.condition.fail','terminal.reached'] as $name) {
            $dispatcher->onGraph($name,$this->graph->graphCode,fn(array $p)=>$this->handle($name,$p));
        }
    }

    private function handle(string $name,array $p): void
    {
        $s=$p['session'] ?? null;
        if (($p['graph_code'] ?? null)!==$this->graph->graphCode
            || !is_array($s) || ($s['graph_code'] ?? null)!==$this->graph->graphCode
            || ($s['graph_version'] ?? null)!==$this->graph->graphVersion
            || !is_array($s['context'] ?? null)
            || !is_int($s['current_node'] ?? null)
            || !is_int($p['timestamp'] ?? null)
            || !is_string($p['session_id'] ?? null) || $p['session_id']===''
            || !is_string($p['operation_id'] ?? null) || $p['operation_id']===''
            || !is_string($p['runtime_event_id'] ?? null) || $p['runtime_event_id']===''
            || ($p['canonical_event'] ?? null)!==$name) {
            return;
        }
        $node=$s['current_node'];
        if (!isset($this->graph->nodesById[$node])) {
            return;
        }
        if ($name==='navigation.condition.fail') {
            if (($p['event_phase'] ?? null)!=='diagnostic'
                || !in_array($p['operation_kind'] ?? null,['choose','navigate'],true)) {
                return;
            }
            $edge=$p['edge'] ?? null;
            if (!is_int($edge) || ($this->graph->edgesById[$edge] ?? null)?->fromNode!==$node
                || !is_string($p['rule'] ?? null)) {
                return;
            }
            $this->emit($p,'execkernel.rule.block',[
                'edge_id'=>$edge,'rule'=>$p['rule'],'reason'=>$p['reason'] ?? null,
                'ek_code'=>$p['ek_code'] ?? null,'rule_context'=>$p['context'] ?? [],
            ],$node,$edge,'candidate');
            return;
        }
        if (($p['event_phase'] ?? null)!=='result') {
            return;
        }
        switch ($name) {
            case 'runtime.session_started':
                $this->emit($p,'execkernel.node.enter',['node_id'=>$node],$node,null);
                $this->emit($p,'execkernel.session.update',['node_id'=>$node],$node,null);
                break;
            case 'runtime.node_visited':
                $this->emit($p,'execkernel.node.enter',['node_id'=>$node],$node,null);
                break;
            case 'navigation.session.updated':
                $edgeId=$p['edge'] ?? null;
                $edge=is_int($edgeId) ? ($this->graph->edgesById[$edgeId] ?? null) : null;
                if ($edge===null || $edge->fromNode!==($p['from_node'] ?? null)
                    || $edge->toNode!==($p['to_node'] ?? null) || $edge->toNode!==$node) {
                    return;
                }
                $this->emit($p,'execkernel.edge.traverse',['edge_id'=>$edgeId,'from'=>$edge->fromNode,'to'=>$node],null,$edgeId);
                $this->emit($p,'execkernel.session.update',['node_id'=>$node],$node,null);
                break;
            case 'terminal.reached':
                if ($this->graph->nodesById[$node]->isTerminal && ($p['node'] ?? null)===$node && is_array($p['outputs'] ?? null)) {
                    $this->emit($p,'execkernel.node.terminal',['node_id'=>$node,'outputs'=>$p['outputs']],$node,null);
                }
                break;
        }
    }

    private function emit(array $runtime,string $event,array $fields,?int $node,?int $edge,string $scope='result'): void
    {
        $payload=$this->payloadBuilder->build($this->graph,$runtime,$event,$fields,$scope);
        foreach ($this->resolver->resolve($event,$node,$edge) as $subscription) {
            $delivery=$payload+[
                'subscription_id'=>$subscription['subscription_id'],
                'delivery_id'=>hash('sha256',serialize([$payload['event_id'],$subscription['subscription_id']])),
            ];
            try {
                [$config,$delivery]=WebhookDelivery::prepare($subscription['config'],$delivery);
                $this->dispatcher->dispatch($config,$delivery);
            } catch (\Throwable $failure) {
                // Do not leak credentials, full URLs or payload in failure reports.
                if ($this->failureObserver!==null) {
                    try {
                        ($this->failureObserver)(['delivery_id'=>$delivery['delivery_id'],'event'=>$event,'exception'=>$failure::class]);
                    } catch (\Throwable) {}
                }
            }
        }
    }
}
