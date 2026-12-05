<?php
declare(strict_types=1);

namespace ExecKernel\Utils;

use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\Exceptions\ExecKernelRemoteErrorException;
use ExecKernel\Infrastructure\Loader\GraphJsonRootGuard;

/** @internal Shared native/PSR-18 transport wire contract. */
final class HttpWire
{
    public static function encode(array $payload): string
    {
        return json_encode(SdkData::snapshot($payload,'request'),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function requestHeaders(array $headers): array
    {
        foreach($headers as $name=>$value) {
            if (!is_string($name)||preg_match("/^[!#$%&'*+.^_\x60|~0-9A-Za-z-]+$/D",$name)!==1
                || !is_string($value)||preg_match('/[\x00-\x1f\x7f]/',$value)===1) {
                throw new ExecKernelInvalidStateException('EK-INPUT-400','Invalid HTTP request header');
            }
        }
        return $headers;
    }

    public static function normalizeHeaders(array $headers): array
    {
        $out=[];
        foreach ($headers as $name=>$values) {
            if (!is_string($name)) continue;
            $name=strtolower($name);
            foreach (is_array($values)?$values:[$values] as $value) {
                if (is_string($value)) $out[$name][]=$value;
            }
        }
        return $out;
    }

    public static function metadata(int $status,array $headers=[]): array
    {
        $out=['http'=>$status];
        $traces=self::normalizeHeaders($headers)['x-trace-id']??[];
        if (count($traces)===1&&trim($traces[0])!==''&&!preg_match('/[\x00-\x1f\x7f]/',$traces[0])) {
            $out['trace_id']=$traces[0];
        }
        return $out;
    }

    /** @return array{status:int,body:array,headers:array} */
    public static function response(int $status,string $raw,array $headers=[]): array
    {
        $headers=self::normalizeHeaders($headers);
        if ($status<200||$status>599) {
            throw new ExecKernelRemoteErrorException('EK-SYS-003','Invalid HTTP response status');
        }
        try {
            if (!str_starts_with(ltrim($raw),'{')) throw new \JsonException('Expected JSON object');
            $decoded=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) throw new \JsonException('Expected JSON object');
            GraphJsonRootGuard::assertUnique($raw);
            $decoded=SdkData::snapshot($decoded,'response');
        } catch (\Throwable $e) {
            $success=$status<300;
            throw new ExecKernelRemoteErrorException(
                $success?'EK-SYS-003':'EK-EXTERNAL-000',
                $success?'Invalid JSON response':'HTTP error without valid JSON envelope',
                self::metadata($status,$headers),previous:$e);
        }
        return ['status'=>$status,'body'=>$decoded,'headers'=>$headers];
    }

    /** Parse the last response header block, not interim HTTP responses. */
    public static function nativeHeaders(array $lines): array
    {
        $status=null;$headers=[];
        foreach($lines as $line) {
            if (preg_match('/^HTTP\/\S+\s+([0-9]{3})(?:\s|$)/i',$line,$m)===1) {
                $status=(int)$m[1];$headers=[];continue;
            }
            if (str_contains($line,':')) {
                [$name,$value]=explode(':',$line,2);
                $headers[strtolower(trim($name))][]=trim($value);
            }
        }
        if ($status===null) throw new ExecKernelRemoteErrorException('EK-SYS-003','Missing HTTP response status');
        return [$status,$headers];
    }
}
