<?php

declare(strict_types=1);

namespace ExecKernel\Builders;

use ExecKernel\Utils\SdkData;

final class SessionSnapshotBuilder
{
    private ?string $sessionId;

    /** @var array<string, mixed>|null */
    private ?array $state;

    /** @var array<string, mixed>|null */
    private ?array $payload;

    private string|int|null $flowId;

    private ?string $lang;

    private ?string $correlationId;

    /**
     * @param array<string, mixed>|null $state
     * @param array<string, mixed>|null $payload
     */
    public function __construct(
        ?string $sessionId = null,
        ?array $state = null,
        ?array $payload = null,
        string|int|null $flowId = null,
        ?string $lang = null,
        ?string $correlationId = null,
    ) {
        $this->sessionId = SdkData::optionalToken($sessionId,'session_id');
        $this->state = $state===null?null:\ExecKernel\Utils\SdkData::snapshot($state,'state');
        $this->payload = $payload===null?null:\ExecKernel\Utils\SdkData::snapshot($payload,'payload');
        $this->flowId = is_string($flowId)?SdkData::optionalToken($flowId,'flow_id'):$flowId;
        $this->lang = SdkData::optionalToken($lang,'lang');
        $this->correlationId = SdkData::optionalToken($correlationId,'correlation_id');
        SdkData::snapshotPair($this->sessionId,$this->state,$this->payload);
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public static function fromArray(array $snapshot): self
    {
        $snapshot=SdkData::snapshot($snapshot,'snapshot');
        $sessionId = \ExecKernel\Utils\SdkData::alias($snapshot,['sessionId','session_id']);
        $state = $snapshot['state'] ?? null;
        $payload = $snapshot['payload'] ?? null;
        $flowId = \ExecKernel\Utils\SdkData::alias($snapshot,['flowId','flow_id']);
        if ($flowId!==null&&!is_string($flowId)&&!is_int($flowId)) \ExecKernel\Utils\SdkData::invalid('flow_id');
        $lang = $snapshot['lang'] ?? null;
        $correlationId = \ExecKernel\Utils\SdkData::alias($snapshot,['correlationId','correlation_id']);

        return new self(
            $sessionId===null?null:\ExecKernel\Utils\SdkData::sessionId($sessionId),
            $state===null?null:\ExecKernel\Utils\SdkData::snapshot($state,'state'),
            $payload===null?null:\ExecKernel\Utils\SdkData::snapshot($payload,'payload'),
            $flowId,
            \ExecKernel\Utils\SdkData::text($lang,'lang'),
            \ExecKernel\Utils\SdkData::text($correlationId,'correlation_id'),
        );
    }

    public function withSessionId(?string $sessionId): self
    {
        return new self($sessionId, $this->state, $this->payload, $this->flowId, $this->lang, $this->correlationId);
    }

    /**
     * @param array<string, mixed>|null $state
     */
    public function withState(?array $state): self
    {
        return new self($this->sessionId, $state, $this->payload, $this->flowId, $this->lang, $this->correlationId);
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    public function withPayload(?array $payload): self
    {
        return new self($this->sessionId, $this->state, $payload, $this->flowId, $this->lang, $this->correlationId);
    }

    public function withFlowId(string|int|null $flowId): self
    {
        return new self($this->sessionId, $this->state, $this->payload, $flowId, $this->lang, $this->correlationId);
    }

    public function withLang(?string $lang): self
    {
        return new self($this->sessionId, $this->state, $this->payload, $this->flowId, $lang, $this->correlationId);
    }

    public function withCorrelationId(?string $correlationId): self
    {
        return new self($this->sessionId, $this->state, $this->payload, $this->flowId, $this->lang, $correlationId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $snapshot = [];

        if ($this->sessionId !== null) {
            $snapshot['sessionId'] = $this->sessionId;
        }

        if ($this->state !== null) {
            $snapshot['state'] = $this->state;
        }

        if ($this->payload !== null) {
            $snapshot['payload'] = $this->payload;
        }

        if ($this->flowId !== null) {
            $snapshot['flowId'] = $this->flowId;
        }

        if ($this->lang !== null) {
            $snapshot['lang'] = $this->lang;
        }

        if ($this->correlationId !== null) {
            $snapshot['correlationId'] = $this->correlationId;
        }

        return $snapshot;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
