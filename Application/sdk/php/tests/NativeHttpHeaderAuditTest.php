<?php
declare(strict_types=1);

namespace ExecKernel\SDK\Tests;

use ExecKernel\Client\HttpTransport;
use ExecKernel\Config\Config;
use PHPUnit\Framework\TestCase;

final class NativeHttpHeaderAuditTest extends TestCase
{
    public function testNativeSocketReceivesSeparateAuthorizationAndContentHeaders(): void
    {
        // Loopback-only child, no external network or credentials.
        $script=<<<'SERVER'
$server=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
if(!$server)exit(2);
echo stream_socket_get_name($server,false)."\n";flush();
$client=stream_socket_accept($server,5);
if(!$client)exit(3);
stream_set_timeout($client,5);
fgets($client);
$headers=[];
while(($line=fgets($client))!==false&&trim($line)!==''){
    if(str_contains($line,':')){
        [$name,$value]=explode(':',$line,2);
        $headers[strtolower(trim($name))][]=trim($value);
    }
}
$length=(int)($headers['content-length'][0]??0);
$body='';while(strlen($body)<$length){$chunk=fread($client,$length-strlen($body));if($chunk===false||$chunk==='')break;$body.=$chunk;}
$result=json_encode([
    'content_type'=>$headers['content-type']===['application/json'],
    'authorization'=>($headers['authorization']??[])===['Bearer synthetic-token'],
    'correlation'=>($headers['x-correlation-id']??[])===['fixture-correlation'],
    'float'=>json_decode($body,true,512,JSON_THROW_ON_ERROR)['value']===1.0,
],JSON_THROW_ON_ERROR);
fwrite($client,"HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($result)."\r\nConnection: close\r\n\r\n".$result);
fclose($client);fclose($server);
SERVER;
        $process=proc_open([PHP_BINARY,'-r',$script],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        self::assertIsResource($process);
        try{
            fclose($pipes[0]);
            stream_set_timeout($pipes[1],5);
            $address=trim((string)fgets($pipes[1]));
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D',$address);
            $transport=new HttpTransport(new Config('http://'.$address,timeoutSeconds:5));
            $response=$transport->request('POST','/probe',['value'=>1.0],[
                'Content-Type'=>'application/json','Authorization'=>'Bearer synthetic-token',
                'X-Correlation-Id'=>'fixture-correlation',
            ]);
            self::assertSame(200,$response['status']);
            self::assertSame(['content_type'=>true,'authorization'=>true,'correlation'=>true,'float'=>true],$response['body']);
        } finally {
            fclose($pipes[1]);fclose($pipes[2]);
            $status=proc_get_status($process);
            if($status['running'])proc_terminate($process);
            proc_close($process);
        }
    }
}
