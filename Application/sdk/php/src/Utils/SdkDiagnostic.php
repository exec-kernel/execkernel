<?php
declare(strict_types=1);

namespace ExecKernel\Utils;

/** Structural diagnostic projection, not a business payload or a secret detector. */
final class SdkDiagnostic
{
    public static function trace(mixed $value):?string
    {
        return is_string($value)&&preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$value)===1
            && $value!==str_repeat('0',32)?$value:null;
    }

    public static function code(mixed $value):string
    {
        return is_string($value)&&strlen($value)<=96&&preg_match('/^EK-[A-Z0-9]+(?:-[A-Z0-9]+)*$/D',$value)===1
            ?$value:'EK-EXTERNAL-000';
    }

    public static function endpoint(mixed $url):string
    {
        if(!is_string($url))return 'unknown';
        $path=parse_url($url,PHP_URL_PATH);
        if(!is_string($path))return 'unknown';
        foreach(['session/start','session/next','session/resume','session/destroy','graph/inspect'] as $route) {
            if(str_ends_with($path,'/execkernel/'.$route))return '/execkernel/'.$route;
        }
        if(preg_match('~/execkernel/sessions/[^/]+/status$~D',$path)===1)return '/execkernel/sessions/{session_id}/status';
        if(preg_match('~/execkernel/session/[^/]+$~D',$path)===1)return '/execkernel/session/{session_id}';
        return 'unknown';
    }

    public static function project(string $event,array $payload):array
    {
        if(in_array($event,['http:request','http:response'],true)){
            $method=$payload['method']??null;
            $out=['method'=>in_array($method,['GET','POST','DELETE','PUT','PATCH','HEAD','OPTIONS'],true)?$method:'unknown',
                'endpoint'=>self::endpoint($payload['url']??null)];
            if($event==='http:response'){
                $status=$payload['status']??null;
                $out['status']=is_int($status)&&$status>=100&&$status<=599?$status:null;
                $body=$payload['body']??[];
                if(is_array($body)&&is_array($body['error']??null)){
                    $e=$body['error'];$out['ek_code']=self::code($e['ek_code']??$e['code']??null);
                }elseif(is_array($body)&&is_string($body['error']??null)){
                    $out['ek_code']=self::code($body['error']);
                }
            }
            return $out;
        }
        if($event==='session:error'){
            $error=is_array($payload['error']??null)?$payload['error']:[];
            $code=self::code($error['code']??$error['ek_code']??null);
            $context=is_array($error['context']??null)?$error['context']:[];
            $meta=[];
            if(is_int($context['http']??null)&&$context['http']>=100&&$context['http']<=599)$meta['http']=$context['http'];
            if(($trace=self::trace($context['trace_id']??null))!==null)$meta['trace_id']=$trace;
            $severity=$error['severity']??null;
            if(!is_string($severity)||!in_array(strtoupper($severity),['FATAL','BLOCKER','RULE_FAILURE','WARNING','INFO','ERROR'],true))$severity='error';
            return ['error'=>['code'=>$code,'message'=>'ExecKernel error','severity'=>$severity,'details'=>$meta,'context'=>$meta,'hint'=>null]];
        }
        return $payload;
    }
}
