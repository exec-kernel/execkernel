<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Sandbox;

/** @internal Transport only. OS containment and descendants are launcher-owned. */
final class BoundedSandboxProcess
{
    public const MAX_INPUT_BYTES = 1048576;
    public const MAX_OUTPUT_BYTES = 65536;

    /** @return array{exit:int,stdout:string,stderr:string,error:?string} */
    public static function run(string|array $command,string $input,int $timeoutMs,?string $cwd=null,array $env=[]):array
    {
        $failure=static fn(string $error):array=>['exit'=>-1,'stdout'=>'','stderr'=>'','error'=>$error];
        if ($timeoutMs<=0||strlen($input)>self::MAX_INPUT_BYTES) return $failure('SANDBOX_INTERNAL_FAILURE');
        $start=hrtime(true);
        $process=null;$pipes=[];$exit=-1;$stdout='';$stderr='';$sent=0;
        try {
            // Explicit environment, never implicit inheritance. The command
            // and environment are trusted integration configuration.
            $process=@proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$cwd,
                $env+['PATH'=>'/usr/local/bin:/usr/bin:/bin']);
            if(!is_resource($process)) return $failure('SANDBOX_INTERNAL_FAILURE');
            foreach($pipes as $pipe) stream_set_blocking($pipe,false);
            while(true) {
                if((hrtime(true)-$start)/1e6 >= $timeoutMs) return $failure('SANDBOX_TIMEOUT');
                if(isset($pipes[0])&&$sent===strlen($input)){fclose($pipes[0]);unset($pipes[0]);}
                $status=proc_get_status($process);
                if(!$status['running']){
                    $exit=$status['exitcode'];
                    if($sent!==strlen($input)) return $failure('SANDBOX_INTERNAL_FAILURE');
                    foreach([1,2] as $index){
                        if(!isset($pipes[$index]))continue;
                        while(!feof($pipes[$index])){
                            $chunk=fread($pipes[$index],8192);
                            if($chunk===false)return $failure('SANDBOX_INTERNAL_FAILURE');
                            if($chunk==='')break;
                            if($index===1)$stdout.=$chunk;else $stderr.=$chunk;
                            if(strlen($stdout)+strlen($stderr)>self::MAX_OUTPUT_BYTES)return $failure('SANDBOX_INVALID_RETURN');
                        }
                    }
                    break;
                }
                $read=[];foreach([1,2] as $i)if(isset($pipes[$i])&&!feof($pipes[$i]))$read[]=$pipes[$i];
                $write=isset($pipes[0])?[$pipes[0]]:[];$except=null;
                if(!$read&&!$write){usleep(1000);continue;}
                $remaining=max(1,(int)(($timeoutMs-(hrtime(true)-$start)/1e6)*1000));
                if(@stream_select($read,$write,$except,0,min(10000,$remaining))===false)
                    return $failure('SANDBOX_INTERNAL_FAILURE');
                foreach($write as $pipe){
                    $n=@fwrite($pipe,substr($input,$sent,8192));
                    if($n===false)return $failure('SANDBOX_INTERNAL_FAILURE');
                    $sent+=$n;
                }
                foreach($read as $pipe){
                    $chunk=fread($pipe,8192);
                    if($chunk===false)return $failure('SANDBOX_INTERNAL_FAILURE');
                    if($pipe===$pipes[1])$stdout.=$chunk;else $stderr.=$chunk;
                    if(strlen($stdout)+strlen($stderr)>self::MAX_OUTPUT_BYTES)return $failure('SANDBOX_INVALID_RETURN');
                }
            }
            if((hrtime(true)-$start)/1e6 >= $timeoutMs)return $failure('SANDBOX_TIMEOUT');
            return ['exit'=>$exit,'stdout'=>$stdout,'stderr'=>$stderr,'error'=>null];
        } catch(\Throwable) {
            return $failure('SANDBOX_INTERNAL_FAILURE');
        } finally {
            if(is_resource($process)){
                if($exit===-1) @proc_terminate($process,9);
                foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);
                @proc_close($process);
            }
        }
    }
}
