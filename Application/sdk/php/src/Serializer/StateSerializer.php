<?php
declare(strict_types=1);

namespace ExecKernel\Serializer;

use ExecKernel\DTO\{SessionStateDTO,NodePayloadDTO};
use ExecKernel\Exceptions\ExecKernelInvalidStateException;

final class StateSerializer
{
    /** @internal Shared DTO projection for local adapter and JSON encoding. */
    public static function toArray(SessionStateDTO $state): array
    {
        $data=['session_id'=>$state->sessionId,'node_id'=>$state->nodeId,'context'=>$state->context,
            'history'=>$state->history,'is_terminal'=>$state->isTerminal];
        if ($state->lang!==null) $data['lang']=$state->lang;
        if ($state->payload!==null) {
            $p=$state->payload;
            $node=$p instanceof NodePayloadDTO;
            $data['payload']=['type'=>$node?'node':'terminal','node_id'=>$p->nodeId,
                'title'=>$p->title,'subtitle'=>$p->subtitle,'description'=>$p->description,'extras'=>$p->extras,
                ($node?'edges':'outputs')=>($node?$p->edges:$p->outputs)];
        }
        return $data;
    }
    public static function encode(SessionStateDTO $state): string
    {
        try {
            return json_encode(self::toArray($state),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new ExecKernelInvalidStateException('EK-SESSION-002','Invalid session state serialization',previous:$e);
        }
    }

    public static function decode(string $json): SessionStateDTO
    {
        try {
            $data=json_decode($json,true,512,JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new \JsonException('Expected object');
            // This guard rejects duplicates at any object depth, not just graph roots.
            \ExecKernel\Infrastructure\Loader\GraphJsonRootGuard::assertUnique($json);
        } catch (\JsonException|\ExecKernel\Exception\ExecKernelException $e) {
            throw new ExecKernelInvalidStateException('EK-SESSION-002','Invalid session state serialization',previous:$e);
        }
        return (new PayloadHydrator())->hydrateSessionState($data);
    }
}
