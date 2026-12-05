<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Exceptions\ExecKernelTimeoutException;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Utils\HttpWire;
use ExecKernel\Utils\SdkEventDispatcher;

final class HttpTransport implements TransportInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly ?SdkEventDispatcher $dispatcher = null
    )
    {
    }

    public function request(string $method, string $uri, array $payload = [], array $headers = []): array
    {
        $url = $this->config->baseUrl() . $uri;
        $headers=HttpWire::requestHeaders($headers);
        $contextHeaders=[];
        foreach($headers as $name=>$value) $contextHeaders[]=$name.': '.$value;
        $options=['method'=>$method,'timeout'=>$this->config->timeoutSeconds(),
            'ignore_errors'=>true,'follow_location'=>0,'max_redirects'=>0,
            'header'=>implode("\r\n",$contextHeaders)];
        if ($payload!==[]) $options['content']=HttpWire::encode($payload);

        $this->emitHttpRequest($method,$url,$payload,$headers);
        $stream=@fopen($url,'rb',false,stream_context_create(['http'=>$options]));
        if ($stream===false) {
            $this->emitHttpResponse($method,$url,null,['error'=>'connection_failed']);
            throw new ExecKernelConnectionException('EK-SYS-002','Unable to contact ExecKernel service');
        }
        $status=null;$responseHeaders=[];
        try {
            $metadata=stream_get_meta_data($stream);
            [$status,$responseHeaders]=HttpWire::nativeHeaders($metadata['wrapper_data']??[]);
            $raw=@stream_get_contents($stream);
            $metadata=stream_get_meta_data($stream);
            if (($metadata['timed_out']??false)===true) {
                throw new ExecKernelTimeoutException('EK-SYS-002','HTTP response timed out',HttpWire::metadata($status,$responseHeaders));
            }
            $lengths=$responseHeaders['content-length']??[];
            $lengthMismatch=!isset($responseHeaders['transfer-encoding'])&&count($lengths)===1
                && ctype_digit($lengths[0])&&$raw!==false&&(string)strlen($raw)!==ltrim($lengths[0],'0')
                && !(strlen($raw)===0&&(int)$lengths[0]===0);
            if ($raw===false||$lengthMismatch) {
                throw new ExecKernelConnectionException('EK-SYS-002','Incomplete HTTP response',HttpWire::metadata($status,$responseHeaders));
            }
            $result=HttpWire::response($status,$raw,$responseHeaders);
        } catch (ExecKernelException $e) {
            $this->emitHttpResponse($method,$url,$status,['error'=>$e->code()]);
            throw $e;
        } finally {
            fclose($stream);
        }
        $this->emitHttpResponse($method,$url,$status,$result['body']);
        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    private function emitHttpRequest(string $method, string $url, array $payload, array $headers): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_HTTP_REQUEST, [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'payload' => $payload,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function emitHttpResponse(string $method, string $url, ?int $status, array $body): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_HTTP_RESPONSE, [
            'method' => $method,
            'url' => $url,
            'status' => $status,
            'body' => $body,
        ]);
    }
}
