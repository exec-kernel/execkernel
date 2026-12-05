<?php
declare(strict_types=1);
namespace Showcase\Infrastructure;

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;

/** Temporary private preparation preview; no user-controlled graph, context, or session ID. */
final class InspectionPreview
{
    public static function read(string $lang,bool $terminal): array
    {
        $raw=json_decode(file_get_contents('/app/preparation/smoke.json'),true,512,JSON_THROW_ON_ERROR);
        $client=new ExecKernelLocalClient(new ExecKernelLocalAdapter(
            (new ExecKernelFactory())->build(),new ArrayGraphLoader($raw,compatibilityMode:CompatibilityMode::STRICT),new InMemorySessionStore()
        ));
        $graph=$client->inspect('showcase-prep-smoke');
        $session=$client->start('showcase-prep-smoke',['score'=>15],$lang);
        $id=$session->sessionId;
        try {
            if($terminal) $session=$client->navigate($session,10);
            $payload=$session->payload;
            if($payload instanceof NodePayloadDTO){
                $view=['nodeId'=>$payload->nodeId,'title'=>$payload->title,'type'=>'node',
                    'edges'=>array_map(static fn(array $e)=>array_intersect_key($e,array_flip(['id','availability','enabled','disabledReason','disabled_reason'])),$payload->edges)];
            } elseif($payload instanceof TerminalPayloadDTO){
                $view=['nodeId'=>$payload->nodeId,'title'=>$payload->title,'type'=>'terminal',
                    'outputs'=>array_map(static fn(array $o)=>array_intersect_key($o,array_flip(['type','label','content','lang','url'])),$payload->outputs)];
            } else { throw new \RuntimeException('Unexpected preview payload'); }
            return ['mode'=>'local','graphCode'=>'showcase-prep-smoke','provenance'=>'isolated-sample',
                'graph'=>['nodes'=>$graph->nodes,'edges'=>$graph->edges,'labels'=>array_map(static fn(array $l)=>array_intersect_key($l,array_flip(['edgeId','edge_id','lang','text'])),$graph->labels)],
                'state'=>['nodeId'=>$session->nodeId,'isTerminal'=>$session->isTerminal,'context'=>['score'=>$session->context['score']],'history'=>array_intersect_key($session->history,array_flip(['nodes','edges']))],
                'payload'=>$view];
        } finally { $client->destroy($id); }
    }
}
