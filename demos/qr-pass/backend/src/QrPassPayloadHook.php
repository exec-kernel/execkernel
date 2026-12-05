<?php
declare(strict_types=1);

namespace Showcase\QrPass;

use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use RuntimeException;

/** A pure presentation hook; the engine's registry validates its output. */
final class QrPassPayloadHook implements PayloadOutputHookInterface
{
    public function __construct(private readonly QrPassType $type) {}

    public function apply(Graph $graph,SessionState $state,string $lang,array $payload):array
    {
        if($graph->graphId!==62108||$state->graphCode!=='qr-pass')throw new RuntimeException('Unexpected QR graph');
        $context=$state->context->toArray();
        if($state->currentNodeId===10&&($payload['type']??null)==='node'&&$context===[])return $payload;
        if($state->currentNodeId!==90||($payload['type']??null)!=='terminal'||($payload['outputs']??null)!==[]
            ||array_keys($context)!==['name']||!QrPassType::validName($context['name']))
            throw new RuntimeException('Unexpected QR terminal state');
        $payload['outputs'][]=$this->type->output($context['name'],$lang);
        return $payload;
    }
}
