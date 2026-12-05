<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Exception\ImporterParseException;

/** @internal Reject duplicate JSON object fields before decoded values hide them. */
final class GraphJsonRootGuard
{
    public static function assertUnique(string $json): void
    {
        // Caller has already checked JSON syntax. Keep a key set per object,
        // never interpret quoted content or compare keys across siblings.
        $stack=[];
        $roots=0;
        $length=strlen($json);
        for ($i=0;$i<$length;$i++) {
            $char=$json[$i];
            if ($char==='{' || $char==='[') {
                $stack[]=$char==='{'?[]:null;
                continue;
            }
            if ($char==='}' || $char===']') {
                array_pop($stack);
                continue;
            }
            if ($char!=='"') continue;
            $start=$i;
            for (++$i;$i<$length;$i++) {
                if ($json[$i]==="\\") {++$i;continue;}
                if ($json[$i]==='"') break;
            }
            $depth=count($stack);
            if ($depth===0 || $stack[$depth-1]===null) continue;
            $after=$i+1;
            while ($after<$length && str_contains(" \t\r\n",$json[$after])) ++$after;
            if ($after>=$length || $json[$after]!==':') continue;
            $key=json_decode(substr($json,$start,$i-$start+1),true,512,JSON_THROW_ON_ERROR);
            if ($depth===1 && in_array($key,['root_node_id','rootNodeId'],true) && ++$roots>1) {
                throw new ImporterParseException(['reason'=>'multiple_roots']);
            }
            if (isset($stack[$depth-1][$key])) {
                throw new ImporterParseException(['reason'=>'duplicate_json_key','field'=>$key]);
            }
            $stack[$depth-1][$key]=true;
        }
    }
}
