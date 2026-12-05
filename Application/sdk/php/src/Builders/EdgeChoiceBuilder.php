<?php

declare(strict_types=1);

namespace ExecKernel\Builders;

use ExecKernel\Utils\SdkData;

final class EdgeChoiceBuilder
{
    private ?int $edgeId;

    /** @var array<string, mixed> */
    private array $context;

    private ?string $lang;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(?int $edgeId = null, array $context = [], ?string $lang = null)
    {
        $this->edgeId = $edgeId;
        $this->context = (new ContextBuilder($context))->toArray();
        $this->lang = SdkData::optionalToken($lang,'lang');
    }

    public function withEdgeId(int $edgeId): self
    {
        return new self($edgeId, $this->context, $this->lang);
    }

    /**
     * @param array<string, mixed>|ContextBuilder $context
     */
    public function withContext(array|ContextBuilder $context): self
    {
        $contextValues = $context instanceof ContextBuilder ? $context->toArray() : $context;

        return new self($this->edgeId, $contextValues, $this->lang);
    }

    public function withLang(?string $lang): self
    {
        return new self($this->edgeId, $this->context, $lang);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->edgeId === null) {
            SdkData::invalid('edge_id');
        }

        $payload = [
            'edge_id' => $this->edgeId,
        ];

        if ($this->context !== []) {
            $payload['context'] = $this->context;
        }

        if ($this->lang !== null) {
            $payload['lang'] = $this->lang;
        }

        return $payload;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
