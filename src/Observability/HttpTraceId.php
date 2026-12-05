<?php
declare(strict_types=1);

namespace ExecKernel\Observability;

final class HttpTraceId
{
    public static function valid(mixed $id):bool
    {
        return is_string($id)&&preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$id)===1&&$id!==str_repeat('0',32);
    }

    public static function normalize(mixed $id):string
    {
        return self::valid($id)?$id:bin2hex(random_bytes(16));
    }

    public static function fromHeaders(array $headers):string
    {
        $headers=array_change_key_case($headers,CASE_LOWER);
        $parent=$headers['traceparent']??null;
        if(is_string($parent)&&preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/D',$parent,$m)===1
            && $m[1]!==str_repeat('0',32)&&$m[2]!==str_repeat('0',16))return $m[1];
        return self::normalize($headers['x-trace-id']??null);
    }
}
