<?php

declare(strict_types=1);

namespace ExecKernel\Serializer;

use ExecKernel\DTO\ErrorDTO;
use ExecKernel\DTO\GraphInspectionDTO;
use ExecKernel\DTO\SessionStatusDTO;
use ExecKernel\Utils\SdkData;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;

final class PayloadHydrator
{
    /**
     * @param array<string, mixed> $data
     */
    public function hydrateSessionState(array $data): SessionStateDTO
    {
        $sessionId=SdkData::sessionId(SdkData::alias($data,['session_id','sessionId']));
        $nodeId=SdkData::id(SdkData::alias($data,['node_id','nodeId','current_node','currentNode']),'node_id');
        $payload=SdkData::hydratePayload($data['payload']??null);
        $terminal=SdkData::alias($data,['is_terminal','isTerminal'],$payload instanceof TerminalPayloadDTO);
        if (!is_bool($terminal)) SdkData::invalid('is_terminal');
        return new SessionStateDTO(
            $sessionId,$nodeId,
            SdkData::snapshot(array_key_exists('context',$data)?$data['context']:[],'context'),
            SdkData::snapshot(array_key_exists('history',$data)?$data['history']:[],'history'),
            $terminal,$payload,SdkData::text($data['lang']??null,'lang'),
        );
    }

    public function hydrateInspection(array $data): GraphInspectionDTO
    {
        $p=SdkData::alias($data,['graph','data'],$data);
        if (!is_array($p)) SdkData::invalid('graph');
        $nodes=SdkData::rows($p['nodes']??null,'nodes');
        $edges=SdkData::rows($p['edges']??null,'edges');
        $labels=SdkData::rows($p['labels']??null,'labels');
        foreach($nodes as $row) {
            SdkData::id($row['id']??null,'node.id');
            if (!is_bool(SdkData::alias($row,['isTerminal','is_terminal']))) SdkData::invalid('node.is_terminal');
        }
        foreach($edges as $row) {
            SdkData::id($row['id']??null,'edge.id');
            SdkData::id(SdkData::alias($row,['fromNode','from']),'edge.from');
            SdkData::id(SdkData::alias($row,['toNode','to']),'edge.to');
        }
        foreach($labels as $row) {
            SdkData::id(SdkData::alias($row,['edgeId','edge_id']),'label.edge_id');
            if (!is_string($row['lang']??null)||!is_string($row['text']??null)) SdkData::invalid('label');
        }
        return new GraphInspectionDTO($nodes,$edges,$labels);
    }

    public function hydrateStatus(array $data): SessionStatusDTO
    {
        $p=array_key_exists('status',$data)?$data['status']:$data;
        if (!is_array($p)) SdkData::invalid('status');
        $node=SdkData::id(SdkData::alias($p,['current_node','currentNode','node_id','nodeId']),'current_node');
        $status=SdkData::text(SdkData::alias($p,['node_status','nodeStatus']),'node_status');
        $logs=SdkData::alias($p,['logs_tail','logsTail']);
        return new SessionStatusDTO($node,$status,$logs===null?null:SdkData::snapshot($logs,'logs_tail'));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function hydrateError(array $data): ErrorDTO
    {
        $wire=\ExecKernel\Exception\ErrorEnvelope::read($data);
        return new ErrorDTO($wire['code'],$wire['message']??'Unknown remote error',
            $wire['severity']??'error',$wire['context'],$wire['hint'],$wire['details']);
    }
}
