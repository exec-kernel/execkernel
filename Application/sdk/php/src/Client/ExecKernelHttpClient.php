<?php

declare(strict_types=1);

namespace ExecKernel\Client;

use ExecKernel\Client\Contracts\ExecKernelClientInterface;
use ExecKernel\Client\Contracts\TransportInterface;
use ExecKernel\Config\Config;
use ExecKernel\DTO\GraphInspectionDTO;
use ExecKernel\DTO\ErrorDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\SessionStatusDTO;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Exceptions\ExecKernelInvalidStateException;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Exceptions\ExecKernelRemoteErrorException;
use ExecKernel\Utils\SdkData;
use ExecKernel\Utils\HttpWire;
use ExecKernel\Serializer\PayloadHydrator;
use ExecKernel\Utils\ExecKernelErrorMapper;
use ExecKernel\Utils\RetryPolicy;
use ExecKernel\Utils\SdkEventDispatcher;

final class ExecKernelHttpClient implements ExecKernelClientInterface
{
    private readonly PayloadHydrator $hydrator;
    private readonly ExecKernelErrorMapper $errorMapper;
    private readonly RetryPolicy $retryPolicy;
    private readonly TransportInterface $transport;
    private readonly Config $config;
    private readonly ?SdkEventDispatcher $dispatcher;

    public function __construct(
        Config $config,
        ?TransportInterface $transport = null,
        ?SdkEventDispatcher $dispatcher = null
    )
    {
        $this->config = $config;
        $this->hydrator = new PayloadHydrator();
        $this->errorMapper = new ExecKernelErrorMapper();
        $this->retryPolicy = $config->retryPolicy();
        $this->dispatcher = $dispatcher;
        $this->transport = $transport ?? new HttpTransport($config, $dispatcher);
    }

    public function start(string $flowId, array $context = [], ?string $lang = null): SessionStateDTO
    {
        $payload=['flow'=>$flowId];
        if ($context!==[]) $payload['context']=$context;
        if ($lang!==null) $payload['lang']=$lang;
        $state=$this->operation(function()use($payload,$flowId,$lang) {
            if (trim($flowId)==='') SdkData::invalid('flow');
            return $this->hydrateState($this->send('POST','/execkernel/session/start',$payload),requestedLang:$lang);
        },$payload);
        $this->emitSessionStart($flowId,$state);
        $this->emitSessionOutcome($state);
        return $state;
    }

    public function navigate(SessionStateDTO $state, int $edgeId, array $context = []): SessionStateDTO
    {
        $payload=['session_id'=>$state->sessionId,'edge_id'=>$edgeId];
        if ($context!==[]) $payload['context']=$context;
        $next=$this->operation(fn()=> $this->hydrateState(
            $this->send('POST','/execkernel/session/next',$payload,$state->sessionId),$state->sessionId
        ),$payload);
        $this->emitSessionOutcome($next);
        return $next;
    }

    public function resume(string $sessionId, ?string $lang = null): SessionStateDTO
    {
        $payload=['session_id'=>$sessionId];
        if ($lang!==null) $payload['lang']=$lang;
        $state=$this->operation(fn()=> $this->hydrateState(
            $this->send('POST','/execkernel/session/resume',$payload,$sessionId),$sessionId,$lang
        ),$payload);
        $this->emitSessionOutcome($state);
        return $state;
    }

    public function destroy(string $sessionId): bool
    {
        return $this->operation(function()use($sessionId) {
            $response=$this->send('DELETE','/execkernel/session/'.rawurlencode($sessionId),sessionId:$sessionId);
            $this->assertEchoedSession($response['body'],$sessionId);
            return ($response['body']['deleted']??null)===true;
        },['session_id'=>$sessionId]);
    }

    public function inspect(string $flowId): GraphInspectionDTO
    {
        return $this->operation(function()use($flowId) {
            if (trim($flowId)==='') SdkData::invalid('flow');
            $response=$this->send('POST','/execkernel/graph/inspect',['flow'=>$flowId],readOnly:true);
            return $this->hydrator->hydrateInspection($response['body']);
        },['flow'=>$flowId]);
    }

    public function status(string $sessionId): SessionStatusDTO
    {
        return $this->operation(function()use($sessionId) {
            $response=$this->send('GET','/execkernel/sessions/'.rawurlencode($sessionId).'/status',sessionId:$sessionId,readOnly:true);
            $this->assertEchoedSession($response['body'],$sessionId);
            return $this->hydrator->hydrateStatus($response['body']);
        },['session_id'=>$sessionId]);
    }

    private function assertEchoedSession(array $body,string $expected):void
    {
        if (array_key_exists('session_id',$body)||array_key_exists('sessionId',$body)) {
            if (SdkData::sessionId(SdkData::alias($body,['session_id','sessionId']))!==$expected) SdkData::invalid('session_id');
        }
    }

    private function hydrateState(array $response,?string $expectedId=null,?string $requestedLang=null):SessionStateDTO
    {
        $body=$response['body'];
        if (array_key_exists('persisted',$body)) {
            if (!is_bool($body['persisted'])) SdkData::invalid('persisted');
            if (!$body['persisted']) throw new ExecKernelRemoteErrorException('EK-SYS-002','Session persistence not confirmed',HttpWire::metadata($response['status'],$response['headers']??[]));
        }
        if (array_key_exists('state',$body)) {
            if (!is_array($body['state'])) SdkData::invalid('state');
            $state=$body['state'];
            foreach (['session_id','sessionId','node_id','nodeId','current_node','currentNode',
                'context','history','is_terminal','isTerminal','payload','lang'] as $field) {
                if (!array_key_exists($field,$body)) continue;
                if (array_key_exists($field,$state)&&$state[$field]!==$body[$field]) SdkData::invalid($field);
                $state[$field]=$body[$field];
            }
            $body=$state;
        }
        if (!array_key_exists('lang',$body)&&$requestedLang!==null) $body['lang']=$requestedLang;
        $state=$this->hydrator->hydrateSessionState($body);
        if ($expectedId!==null&&$state->sessionId!==$expectedId) SdkData::invalid('session_id');
        return $state;
    }

    /** One observer failure cannot change a confirmed result. */
    private function operation(callable $callback,array $payload):mixed
    {
        try {
            return $callback();
        } catch (ExecKernelException $e) {
            $this->emitSessionError($e,$payload);
            throw $e;
        } catch (\Throwable $e) {
            $error=new ExecKernelRemoteErrorException('EK-SYS-002','SDK operation failed',previous:$e);
            $this->emitSessionError($error,$payload);
            throw $error;
        }
    }

    private function send(string $method,string $uri,array $payload=[],?string $sessionId=null,bool $readOnly=false):array
    {
        if ($sessionId!==null) SdkData::sessionId($sessionId);
        $payload=SdkData::snapshot($payload,'request');
        if (array_key_exists('context',$payload)) $payload['context']=SdkData::context($payload['context']);
        $headers=['Content-Type'=>'application/json'];
        if ($this->config->authToken()!==null) $headers['Authorization']='Bearer '.$this->config->authToken();
        if ($this->config->correlationId()!==null) $headers['X-Correlation-Id']=$this->config->correlationId();
        if ($sessionId!==null) $headers['X-Session-Id']=$sessionId;
        $headers=HttpWire::requestHeaders($headers);

        $attempt=0;
        do {
            try {
                $response=$this->transport->request($method,$uri,$payload,$headers);
                break;
            } catch (ExecKernelException $e) {
                if (!$this->retryPolicy->shouldRetry($attempt,$e,$readOnly)) throw $e;
                ++$attempt;$this->retryPolicy->wait();
            } catch (\Throwable $e) {
                // A generic throwable carries no safe delivery/retry guarantee.
                throw new ExecKernelConnectionException('EK-SYS-002','HTTP transport failed',
                    ['retryable_transport'=>false],previous:$e);
            }
        } while(true);

        $status=$response['status']??null;
        if (!is_int($status)||$status<200||$status>599) SdkData::invalid('http.status');
        $body=SdkData::snapshot($response['body']??null,'http.body');
        $responseHeaders=$response['headers']??[];
        if (!is_array($responseHeaders)) SdkData::invalid('http.headers');
        if ($status>=300|| (array_key_exists('error',$body)&&$body['error']!==false&&$body['error']!==null)) {
            $error=$this->hydrateRemoteError($body,$status,$responseHeaders);
            throw $this->errorMapper->fromErrorDto($error);
        }
        return ['status'=>$status,'body'=>$body,'headers'=>$responseHeaders];
    }

    private function hydrateRemoteError(array $data,int $status,array $headers):ErrorDTO
    {
        $error=$this->hydrator->hydrateError($data);
        $meta=HttpWire::metadata($status,$headers);
        return new ErrorDTO($error->ekCode,$error->message,$error->severity,
            array_replace($error->context,$meta),$error->hint,array_replace($error->details,$meta));
    }

    private function emitSessionStart(string $flowId, SessionStateDTO $state): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_SESSION_START, [
            'flow_id' => $flowId,
            'session_id' => $state->sessionId,
            'node_id' => $state->nodeId,
            'is_terminal' => $state->isTerminal,
            'context' => $state->context,
            'history' => $state->history,
            'payload' => $state->payload,
        ]);
    }

    private function emitSessionOutcome(SessionStateDTO $state): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $event = $state->isTerminal
            ? SdkEventDispatcher::EVENT_SESSION_TERMINAL
            : SdkEventDispatcher::EVENT_SESSION_NODE;

        $this->dispatcher->emit($event, [
            'session_id' => $state->sessionId,
            'node_id' => $state->nodeId,
            'is_terminal' => $state->isTerminal,
            'context' => $state->context,
            'history' => $state->history,
            'payload' => $state->payload,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitSessionError(\Throwable $exception, array $payload): void
    {
        if ($this->dispatcher === null) {
            return;
        }

        $error = [
            'message' => $exception->getMessage(),
            'type' => $exception::class,
        ];

        if ($exception instanceof ExecKernelException) {
            $error = array_merge($error, $exception->toArray());
        }

        $this->dispatcher->emit(SdkEventDispatcher::EVENT_SESSION_ERROR, [
            'error' => $error,
            'payload' => $payload,
        ]);
    }
}
