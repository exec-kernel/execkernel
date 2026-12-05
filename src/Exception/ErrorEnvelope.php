<?php
declare(strict_types=1);

namespace ExecKernel\Exception;

/** @internal Normalization of canonical and historical error envelopes. */
final class ErrorEnvelope
{
    public static function read(array $wire,string $fallback='EK-EXTERNAL-000'):array
    {
        $data=is_array($wire['error']??null)?$wire['error']:$wire;
        $codes=[];
        foreach(['ek_code','ekCode','code'] as $key) {
            if(array_key_exists($key,$data))$codes[]=$data[$key];
        }
        $code=$codes[0]??$fallback;
        if(!is_string($code)||!str_starts_with($code,'EK-')||$code==='EK-')$code=$fallback;
        foreach($codes as $candidate)if($candidate!==$code){$code=$fallback;break;}
        $details=is_array($data['details']??null)?$data['details']:[];
        $context=is_array($data['context']??null)?$data['context']:[];
        $meta=[];
        $http=$data['http']??$data['http_status']??$context['http']??$details['http']??null;
        if(is_int($http)&&$http>=100&&$http<=599)$meta['http']=$http;
        $trace=$data['trace_id']??$wire['trace_id']??$context['trace_id']??$details['trace_id']??null;
        if(is_string($trace)&&trim($trace)!==''&&!preg_match('/[\x00-\x1f\x7f]/',$trace))$meta['trace_id']=$trace;
        return [
            'code'=>$code,
            'message'=>is_string($data['message']??null)?$data['message']:null,
            'severity'=>is_string($data['severity']??null)?$data['severity']:null,
            'hint'=>is_string($data['hint']??null)?$data['hint']:null,
            'context'=>array_replace($context,$meta),
            'details'=>array_replace($details,$meta),
        ];
    }
}
