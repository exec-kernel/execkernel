<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\ErrorCatalog;
use ExecKernel\Domain\Engine\ExecKernel;

final class FlowHttpResponseFactory
{
    public function __construct(
        private readonly ExecKernel $engine,
        private readonly ErrorHttpMapper $mapper = new ErrorHttpMapper(),
    ) {
    }

    public function success(EngineResult $result, string $sessionId, string $traceId,bool $persisted=true): HttpResponse
    {
        return new HttpResponse(200, [
            'session_id' => $sessionId,
            'payload' => $result->payload,
            'trace_id' => $traceId,
            'state' => $result->state->toArray(),
            'persisted'=>$persisted,
        ]);
    }

    public function resumeSuccess(SessionState $state, array $payload, string $sessionId, string $traceId): HttpResponse
    {
        return new HttpResponse(200, [
            'session_id' => $sessionId,
            'payload' => $payload,
            'trace_id' => $traceId,
            'state' => $state->toArray(),
        ]);
    }

    public function destroySuccess(string $sessionId, string $traceId): HttpResponse
    {
        return new HttpResponse(200, [
            'session_id' => $sessionId,
            'deleted' => true,
            'trace_id' => $traceId,
        ]);
    }

    public function error(\Throwable $exception, string $traceId, ?int $flowId = null, ?string $sessionId = null, ?int $timestamp = null): HttpResponse
    {
        $status = $this->mapper->resolveStatus($exception);
        $payload = $this->engine->toErrorResponse($exception, $flowId, $sessionId, $timestamp);
        $payload['error'] = $this->publicError($payload['error'], $status);
        $payload['error']['http'] = $status;
        $payload['error']['trace_id'] = $traceId;
        $payload['trace_id'] = $traceId;

        if ($exception instanceof ExecKernelException) {
            $payload['session_id'] = $sessionId;
        }

        return new HttpResponse($status, $payload);
    }

    /**
     * The HTTP boundary is not the engine's trusted diagnostic interface.
     * Keep operational data and catalog text; never echo a rule's operands,
     * request bodies, dependency details or arbitrary exception messages.
     */
    private function publicError(array $error,int $status):array
    {
        $code=$error['ek_code']??null;
        if (!is_string($code)||strlen($code)>96||preg_match('/^EK-[A-Z0-9]+(?:-[A-Z0-9]+)*$/D',$code)!==1) {
            $code='EK-INT-999';
        }
        $definition=ErrorCatalog::get()[$code]??[];
        $severity=$error['severity']??null;
        if (!is_string($severity)||!in_array(strtoupper($severity),['FATAL','BLOCKER','RULE_FAILURE','WARNING','INFO'],true)) {
            $severity=$definition['severity']??($status>=500?'FATAL':'BLOCKER');
        }
        $result=['ek_code'=>$code,'message'=>$status>=500?'Error interno de ExecKernel.':($definition['message']??'Operación no disponible.'),
            'severity'=>$severity,'context'=>[],'hint'=>null];
        if (is_int($error['timestamp']??null)) $result['timestamp']=$error['timestamp'];
        if ($status>=500) return $result;

        $context=is_array($error['context']??null)?$error['context']:[];
        $safe=[];
        foreach (['edge_id','node_id','current_node','current_node_id','from_node','to_node','flow_id','graph_id',
            'max_depth','current_depth','size_bytes','max_bytes','max_transitions','window_seconds','last_transition_at',
            'timestamp','created_at','updated_at','last_activity_at','session_age','idle_age','ttl','idle_ttl',
            'hard_expiration','expired_at','limit','count','max_entries'] as $key) {
            if (is_int($context[$key]??null)) $safe[$key]=$context[$key];
        }
        // Public version negotiation is a functional protocol, not an
        // arbitrary string-valued business context.
        foreach (['api_version','sdk_version'] as $key) {
            if ($this->validVersion($context[$key]??null)) $safe[$key]=$context[$key];
        }
        $versions=$context['supported_api_versions']??null;
        if (is_array($versions)&&array_is_list($versions)&&count($versions)<=16
            && count(array_filter($versions,fn($v)=>$this->validVersion($v)))===count($versions)) {
            $safe['supported_api_versions']=$versions;
        }
        if (is_string($context['blocked_ek_code']??null)
            && array_key_exists($context['blocked_ek_code'],ErrorCatalog::get())) $safe['blocked_ek_code']=$context['blocked_ek_code'];
        foreach (['state_write_confirmed','state_delete_confirmed'] as $key) {
            if (is_bool($context[$key]??null)) $safe[$key]=$context[$key];
        }
        $result['context']=$safe;
        return $result;
    }

    private function validVersion(mixed $value):bool
    {
        return is_string($value)&&strlen($value)<=64&&preg_match('/^v?[0-9]+(?:\.[0-9]+){0,2}$/D',$value)===1;
    }

}
