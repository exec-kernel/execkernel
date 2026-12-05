<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Observability\HttpTraceId;

/**
 * Simple response DTO to keep middleware tests framework-agnostic.
 */
final class HttpResponse
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        private int $status,
        private array $body,
    ) {
        if (array_key_exists('trace_id',$this->body)) {
            $this->body['trace_id']=HttpTraceId::normalize($this->body['trace_id']);
            if(is_array($this->body['error']??null))$this->body['error']['trace_id']=$this->body['trace_id'];
        }
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** @return array<string,string> */
    public function getHeaders():array
    {
        $headers=['Content-Type'=>'application/json'];
        if(is_string($this->body['trace_id']??null))$headers['X-Trace-Id']=$this->body['trace_id'];
        return $headers;
    }

    public function toJson():string
    {
        return json_encode($this->body,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBody(): array
    {
        return $this->body;
    }
}
