<?php

declare(strict_types=1);

namespace ExecKernel\Utils;

use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\DTO\{NodePayloadDTO,TerminalPayloadDTO};

/** @internal Declarative SDK wire data; no navigation or business validation. */
final class SdkData
{
    public static function invalid(string $field): never
    {
        throw new ExecKernelInvalidStateException('EK-SESSION-002','Invalid SDK payload',['field'=>$field]);
    }

    public static function alias(array $data,array $keys,mixed $default=null): mixed
    {
        $seen=false;$value=$default;
        foreach($keys as $key) {
            if (!array_key_exists($key,$data)) continue;
            $candidate=$data[$key];
            if (is_array($candidate)) $candidate=self::snapshot($candidate,$keys[0]);
            if ($seen && $candidate!==$value) self::invalid($keys[0]);
            $seen=true;$value=$candidate;
        }
        return $value;
    }

    public static function id(mixed $value,string $field): int
    {
        if (!is_int($value)) self::invalid($field);
        return $value;
    }

    public static function sessionId(mixed $value): string
    {
        if (!is_string($value)||trim($value)==='') self::invalid('session_id');
        return $value;
    }

    public static function text(mixed $value,string $field): ?string
    {
        if ($value!==null&&!is_string($value)) self::invalid($field);
        return $value;
    }

    /** Optional, non-empty textual fields used by the DX builders. */
    public static function optionalToken(mixed $value,string $field):?string
    {
        if($value===null)return null;
        if(!is_string($value)||trim($value)===''||preg_match('//u',$value)!==1
            ||preg_match('/[\x00-\x1f\x7f]/',$value)===1)self::invalid($field);
        return $value;
    }

    /** Validate supplied fields without materializing missing session data.
     * A debug snapshot is not a server persistence or integrity receipt.
     */
    public static function snapshotPair(?string $sessionId,?array $state,?array $payload):void
    {
        $node=null;$terminal=null;
        if($state!==null){
            foreach($state as $key=>$_)if(!is_string($key))self::invalid('state');
            $inner=self::alias($state,['session_id','sessionId']);
            if(array_key_exists('session_id',$state)||array_key_exists('sessionId',$state)){
                self::optionalToken(self::sessionId($inner),'session_id');
                if($sessionId!==null&&$inner!==$sessionId)self::invalid('session_id');
            }
            $node=self::alias($state,['current_node','currentNode','node_id','nodeId']);
            if(array_intersect(['current_node','currentNode','node_id','nodeId'],array_keys($state))!==[])
                self::id($node,'current_node');
            $terminal=self::alias($state,['is_terminal','isTerminal']);
            if(array_intersect(['is_terminal','isTerminal'],array_keys($state))!==[]&&!is_bool($terminal))
                self::invalid('is_terminal');
            if(array_key_exists('context',$state)){
                if(!is_array($state['context']))self::invalid('context');
                self::context($state['context']);
            }
            if(array_key_exists('history',$state)){
                if(!is_array($state['history']))self::invalid('history');
                self::history($state['history']);
            }
            foreach(['nodes','edges'] as $key)if(array_key_exists($key,$state)){
                if(!is_array($state[$key])||!array_is_list($state[$key]))self::invalid($key);
                foreach($state[$key] as $id)self::id($id,$key);
            }
            foreach(['created_at','updated_at','last_transition_at'] as $key)
                if(array_key_exists($key,$state))self::id($state[$key],$key);
            $created=$state['created_at']??null;$updated=$state['updated_at']??null;$last=$state['last_transition_at']??null;
            if(($created!==null&&$updated!==null&&$created>$updated)
                ||($last!==null&&(($created!==null&&$last<$created)||($updated!==null&&$last>$updated))))self::invalid('state.timestamps');
            if(array_key_exists('graph_code',$state)&&(!is_string($state['graph_code'])||trim($state['graph_code'])===''))self::invalid('graph_code');
            if(array_key_exists('flow_id',$state)&&$state['flow_id']!==null&&!is_int($state['flow_id'])&&!is_string($state['flow_id']))self::invalid('flow_id');
            foreach(['graph_version','dsl_version'] as $key)if(array_key_exists($key,$state))self::text($state[$key],$key);
        }
        if($payload!==null){
            $dto=self::hydratePayload($payload);
            if(($node!==null&&$dto->nodeId!==$node)
                ||($terminal!==null&&($dto instanceof \ExecKernel\DTO\TerminalPayloadDTO)!==$terminal))self::invalid('payload.identity');
        }
    }

    public static function hydratePayload(mixed $payload): NodePayloadDTO|TerminalPayloadDTO|null
    {
        if ($payload===null) return null;
        if (!is_array($payload)) self::invalid('payload');
        $nodeId=self::id(self::alias($payload,['node_id','nodeId']),'payload.node_id');
        $edges=array_key_exists('edges',$payload);
        $outputs=array_key_exists('outputs',$payload);
        if ($edges===$outputs) self::invalid('payload.type');
        $type=array_key_exists('type',$payload)?$payload['type']:($edges?'node':'terminal');
        if ($type!==($edges?'node':'terminal')) self::invalid('payload.type');
        $title=self::text($payload['title']??null,'payload.title');
        $subtitle=self::text($payload['subtitle']??null,'payload.subtitle');
        $description=self::text($payload['description']??null,'payload.description');
        $extras=isset($payload['extras'])?self::snapshot($payload['extras'],'payload.extras'):null;
        if ($type==='node') {
            return new NodePayloadDTO($nodeId,$title,$subtitle,$description,self::rows($payload['edges'],'edges'),$extras);
        }
        return new TerminalPayloadDTO($nodeId,self::rows($payload['outputs'],'outputs'),$title,$subtitle,$description,$extras);
    }

    public static function snapshot(mixed $data,string $field): array
    {
        if (!is_array($data)) self::invalid($field);
        $copy=self::copy($data,$field,0,[]);
        try {
            json_encode($copy,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException) {
            self::invalid($field);
        }
        return $copy;
    }

    private static function copy(array $data,string $field,int $depth,array $ancestors): array
    {
        if ($depth>=511) self::invalid($field);
        $result=[];
        foreach($data as $key=>$value) {
            if (is_array($value)) {
                $branch=$ancestors;
                $ref=\ReflectionReference::fromArrayElement($data,$key);
                if ($ref!==null) {
                    $id=$ref->getId();
                    if (isset($branch[$id])) self::invalid($field);
                    $branch[$id]=true;
                }
                $value=self::copy($value,$field,$depth+1,$branch);
            } elseif (!is_scalar($value)&&$value!==null) self::invalid($field);
            $result[$key]=$value;
        }
        return $result;
    }

    public static function context(array $data): array
    {
        foreach ($data as $key=>$_) {
            if (!is_string($key)) self::invalid('context');
        }
        return self::snapshot($data,'context');
    }

    public static function history(array $data): array
    {
        $data=self::snapshot($data,'history');
        $lists=array_is_list($data)?[$data]:array_intersect_key($data,['edges'=>true,'nodes'=>true]);
        foreach ($lists as $list) {
            if (!is_array($list)||!array_is_list($list)) self::invalid('history');
            foreach($list as $id) self::id($id,'history');
        }
        if (array_key_exists('overflow_policy',$data)&&!is_string($data['overflow_policy'])) self::invalid('history.overflow_policy');
        return $data;
    }

    public static function rows(mixed $data,string $field): array
    {
        $data=self::snapshot($data,$field);
        if (!array_is_list($data)) self::invalid($field);
        foreach($data as $row) if (!is_array($row)) self::invalid($field);
        return $data;
    }

    public static function edges(array $data): array
    {
        $rows=self::rows($data,'edges');
        $seen=[];
        foreach($rows as $row) {
            $id=self::id(self::alias($row,['id','edge_id','edgeId']),'edge.id');
            if (isset($seen[$id])) self::invalid('edge.id');
            $seen[$id]=true;
            foreach([['from','fromNode'],['to','toNode']] as $aliases) {
                if (array_intersect($aliases,array_keys($row))!==[]) self::id(self::alias($row,$aliases),'edge.'.$aliases[0]);
            }
            if (array_key_exists('enabled',$row)&&!is_bool($row['enabled'])) self::invalid('edge.enabled');
            if (array_key_exists('availability',$row)) {
                if (!in_array($row['availability'],['available','blocked','pending'],true)) self::invalid('edge.availability');
                if (isset($row['enabled'])&&$row['enabled']!==($row['availability']!=='blocked')) self::invalid('edge.enabled');
            }
            $reason=self::text(self::alias($row,['disabled_reason','disabledReason']),'edge.disabled_reason');
            if (isset($row['availability'])&&$row['availability']!=='blocked'&&$reason!==null) self::invalid('edge.disabled_reason');
            if (array_key_exists('labels',$row)) {
                foreach(self::rows($row['labels'],'edge.labels') as $label) {
                    if (!is_string($label['text']??null)) self::invalid('edge.label.text');
                    self::text($label['description']??null,'edge.label.description');
                    if (isset($label['extras'])) self::snapshot($label['extras'],'edge.label.extras');
                }
            }
            if (array_key_exists('label',$row)) self::text($row['label'],'edge.label');
        }
        return $rows;
    }
}
