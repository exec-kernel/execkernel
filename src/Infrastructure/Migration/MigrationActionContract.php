<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationAction;
use InvalidArgumentException;

/** Shared action semantics for validation, apply and rollback. */
final class MigrationActionContract
{
    public static function alias(array $action,array $keys):mixed
    {
        $found=false;$value=null;
        foreach($keys as $key){
            if(!array_key_exists($key,$action))continue;
            if($found&&$value!==$action[$key])throw new InvalidArgumentException('Conflicting migration aliases.');
            $value=$action[$key];$found=true;
        }
        return $value;
    }

    public static function rule(array $payload,int $edgeId):array
    {
        $name=self::alias($payload,['rule','type']);
        if(!is_string($name)||$name==='')throw new InvalidArgumentException('Invalid rule in migration.');
        $params=$payload;
        unset($params['rule'],$params['type']);
        if(array_key_exists('edge_id',$params)){
            if($params['edge_id']!==$edgeId)throw new InvalidArgumentException('Conflicting edge identifier.');
            unset($params['edge_id']);
        }
        $version=$params['version']??null;
        $hasVersion=array_key_exists('version',$params);
        unset($params['version']);
        if(array_key_exists('params',$params)){
            $wrapped=$params['params'];unset($params['params']);
            if(!is_array($wrapped)||$params!==[])throw new InvalidArgumentException('Ambiguous rule parameters.');
            $params=$wrapped;
        }
        $result=['edge_id'=>$edgeId,'rule'=>strtolower($name),'params'=>$params];
        if($hasVersion)$result['version']=$version;
        return $result;
    }

    public static function patch(array $conditions,int $edgeId,array $payload):array
    {
        $next=self::rule($payload,$edgeId);
        $matches=[];
        foreach($conditions as $index=>$row){
            if(($row['edge_id']??null)===$edgeId&&($row['rule']??null)===$next['rule'])$matches[]=$index;
        }
        if(count($matches)!==1)throw new InvalidArgumentException('PATCH_RULE requires exactly one existing rule of that family.');
        $index=$matches[0];
        // Keep non-replaced metadata such as the declared rule version.
        $conditions[$index]=array_replace($conditions[$index],$next);
        return $conditions;
    }

    public static function remove(array $conditions,int $edgeId,array $payload):array
    {
        $target=self::rule($payload,$edgeId);$matches=[];
        foreach($conditions as $index=>$row){
            if(($row['edge_id']??null)===$edgeId&&($row['rule']??null)===$target['rule']
                &&($row['params']??null)===$target['params']
                &&(!array_key_exists('version',$target)||($row['version']??null)===$target['version']))$matches[]=$index;
        }
        if(count($matches)!==1)throw new InvalidArgumentException('REMOVE_RULE requires exactly one matching rule.');
        unset($conditions[$matches[0]]);
        return array_values($conditions);
    }

    public static function conditionExists(array $conditions,array $target):bool
    {
        foreach($conditions as $row){
            if(($row['edge_id']??null)!==$target['edge_id']||($row['rule']??null)!==$target['rule']
                ||($row['params']??null)!==$target['params'])continue;
            if(($row['version']??null)!==($target['version']??null))
                throw new InvalidArgumentException('ADD_RULE conflicts with the version of an existing rule.');
            return true;
        }
        return false;
    }

    public static function assertExistingNode(array $node,array $metadata,array $action,array $requestedMetadata):void
    {
        $id=$node['id'];$terminal=self::alias($action,['is_terminal','isTerminal']);
        if((array_key_exists('is_terminal',$action)||array_key_exists('isTerminal',$action))
            &&(!is_bool($terminal)||$terminal!==($node['is_terminal']??false)))
            throw new InvalidArgumentException('ADD_NODE conflicts with an existing node.');
        foreach($requestedMetadata as $row){
            $matched=false;
            foreach($metadata as $existing){
                if(($existing['node_id']??null)!==$id||($existing['lang']??null)!==$row['lang'])continue;
                $matched=true;
                foreach(['title','subtitle','description'] as $key)
                    if(($existing[$key]??null)!==($row[$key]??null))$matched=false;
                if($matched)break;
            }
            if(!$matched)throw new InvalidArgumentException('ADD_NODE conflicts with existing metadata.');
        }
    }

    public static function assertExistingEdge(array $edge,int $from,int $to,array $labels,array $conditions,?array $requestedLabels,?array $requestedRules):void
    {
        if(($edge['from']??null)!==$from||($edge['to']??null)!==$to)
            throw new InvalidArgumentException('ADD_EDGE conflicts with an existing edge.');
        foreach([[$labels,$requestedLabels],[$conditions,$requestedRules]] as [$existing,$requested]){
            if($requested===null)continue;
            foreach($requested as $row)if(!in_array($row,$existing,true))
                throw new InvalidArgumentException('ADD_EDGE contradice datos existentes.');
        }
    }
}
