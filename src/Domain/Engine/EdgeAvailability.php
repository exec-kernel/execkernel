<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

/** A read-only observation, never an authorization to take an edge. */
final class EdgeAvailability
{
    /** @param list<array<string, mixed>> $conditions */
    private function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly ?string $type = null,
        public readonly ?string $ekCode = null,
        public readonly array $conditions = [],
        public readonly ?string $rule = null,
        public readonly array $context = [],
    ) {
    }

    public static function available(array $conditions = []): self
    {
        return new self('available', conditions: $conditions);
    }

    public static function pending(array $conditions = [], string $reason = 'evaluation_deferred'): self
    {
        return new self('pending', $reason, conditions: $conditions);
    }

    public static function blocked(
        string $type,
        string $reason,
        ?string $ekCode,
        array $conditions = [],
        ?string $rule = null,
        array $context = [],
    ): self {
        return new self('blocked', $reason, $type, $ekCode, $conditions, $rule, $context);
    }

    /** @return array{enabled:bool,disabled_reason:?string,availability:string} */
    public function toPayload(): array
    {
        return [
            'enabled' => $this->status !== 'blocked',
            'disabled_reason' => $this->status === 'blocked' ? $this->reason : null,
            'availability' => $this->status,
        ];
    }

    public function toDebug(int $edgeId): array
    {
        return [
            'edge_id' => $edgeId,
            'allowed' => match ($this->status) {
                'available' => true,
                'blocked' => false,
                default => null,
            },
            'availability' => $this->status,
            'conditions' => $this->conditions,
            'blocked' => $this->status === 'blocked' ? [
                'type' => $this->type,
                'rule' => $this->rule,
                'reason' => $this->reason,
                'ek_code' => $this->ekCode,
                'context' => $this->context,
            ] : null,
            'pending_reason' => $this->status === 'pending' ? $this->reason : null,
        ];
    }
}
