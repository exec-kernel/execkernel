<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Exceptions\ExecKernelTimeoutException;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Utils\HttpWire;
use Psr\Http\Client\NetworkExceptionInterface;
use ExecKernel\Utils\SdkEventDispatcher;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final class GuzzleTransport implements TransportInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly ?SdkEventDispatcher $dispatcher = null,
    ) {
    }

    public function request(string $method, string $uri, array $payload = [], array $headers = []): array
    {
        $url=$this->config->baseUrl().$uri;
        $headers=HttpWire::requestHeaders($headers);
        $request=$this->requestFactory->createRequest($method,$url);
        foreach($headers as $name=>$value) $request=$request->withHeader($name,$value);
        if ($payload!==[]) $request=$request->withBody($this->streamFactory->createStream(HttpWire::encode($payload)));
        $this->emitHttpRequest($method,$url,$payload,$headers);

        try {
            $response=$this->client->sendRequest($request);
        } catch (\Throwable $e) {
            $this->emitHttpResponse($method,$url,null,['error'=>'connection_failed']);
            $timeout=$e instanceof \GuzzleHttp\Exception\ConnectException
                && ($e->getHandlerContext()['errno']??null)===28;
            if ($timeout) throw new ExecKernelTimeoutException('EK-SYS-002','HTTP request timed out',previous:$e);
            throw new ExecKernelConnectionException('EK-SYS-002','Unable to contact ExecKernel service',
                ['retryable_transport'=>$e instanceof NetworkExceptionInterface],previous:$e);
        }

        $status=$response->getStatusCode();
        try {
            $result=HttpWire::response($status,(string)$response->getBody(),$response->getHeaders());
        } catch (ExecKernelException $e) {
            $this->emitHttpResponse($method,$url,$status,['error'=>$e->code()]);
            throw $e;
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
