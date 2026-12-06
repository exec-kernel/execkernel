<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Session;

use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\SessionIntegrityException;

final class SessionState
{
    public function __construct(
        public readonly string $graphCode,
        public readonly int $currentNodeId,
        public readonly Context $context,
        public readonly History $history,
        public readonly int $createdAt,
        public readonly int $updatedAt,
        public readonly int $lastTransitionAt,
        public readonly ?string $graphVersion = null,
        public readonly ?string $dslVersion = null,
        /** Optional adapter correlation only; never a session graph identity. */
        public readonly ?int $flowId = null,
    ) {
        if (trim($graphCode) === '') {
            throw new InvalidSessionStateException(['reason' => 'session_missing_graph_code']);
        }
        if ($createdAt > $updatedAt || $lastTransitionAt > $updatedAt || $lastTransitionAt < $createdAt) {
            throw new InvalidSessionStateException([
                'reason' => 'session_timestamp_order_invalid',
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
                'last_transition_at' => $lastTransitionAt,
            ]);
        }
    }

    public function withNode(int $newNodeId, ?int $updatedAt = null, ?int $lastTransitionAt = null): self
    {
        return new self(
            $this->graphCode,
            $newNodeId,
            $this->context,
            $this->history,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            $lastTransitionAt ?? $this->lastTransitionAt,
            $this->graphVersion,
            $this->dslVersion,
            $this->flowId,
        );
    }

    public function withContext(Context $newContext, ?int $updatedAt = null): self
    {
        return new self(
            $this->graphCode,
            $this->currentNodeId,
            $newContext,
            $this->history,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            $this->lastTransitionAt,
            $this->graphVersion,
            $this->dslVersion,
            $this->flowId,
        );
    }

    public function withHistory(History $newHistory, ?int $updatedAt = null, ?int $lastTransitionAt = null): self
    {
        return new self(
            $this->graphCode,
            $this->currentNodeId,
            $this->context,
            $newHistory,
            $this->createdAt,
            $updatedAt ?? $this->updatedAt,
            $lastTransitionAt ?? $this->lastTransitionAt,
            $this->graphVersion,
            $this->dslVersion,
            $this->flowId,
        );
    }

    public function assertGraphCode(string $graphCode): void
    {
        if ($this->graphCode !== $graphCode) {
            throw new InvalidSessionStateException([
                'reason' => 'session_graph_code_mismatch',
                'session_graph_code' => $this->graphCode,
                'graph_code' => $graphCode,
            ]);
        }
    }

    /** Direct runtime consumers must supply the pinned revision. */
    public function assertGraphRevision(\ExecKernel\Domain\Graph\Graph $graph): void
    {
        $this->assertGraphCode($graph->graphCode);
        if ($this->graphVersion !== $graph->graphVersion) {
            throw new \ExecKernel\Exception\VersionCompatibilityException('Graph version is incompatible with the session.', [
                'graph_version'=>$graph->graphVersion,'session_graph_version'=>$this->graphVersion,
            ]);
        }
        if ($this->dslVersion !== $graph->dslVersion) {
            throw new \ExecKernel\Exception\VersionCompatibilityException('DSL version is incompatible with the session.', [
                'dsl_version'=>$graph->dslVersion,'session_dsl_version'=>$this->dslVersion,
            ]);
        }
    }

    public function history(): History
    {
        return $this->history;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'graph_code' => $this->graphCode,
            'flow_id' => $this->flowId,
            'current_node' => $this->currentNodeId,
            'context' => $this->context->toArray(),
            'history' => $this->history->toArray(),
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'last_transition_at' => $this->lastTransitionAt,
            'graph_version' => $this->graphVersion,
            'dsl_version' => $this->dslVersion,
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * Si se proporciona un verificador de integridad, la carga debe incluir
     * `integrity` o `signature` con la firma calculada. Si la firma falta o es
     * inválida, se lanza SessionIntegrityException (EK-SEC-SES-001).
     */
    public static function fromArray(
        array $data,
        ?ContextValidationPolicy $contextPolicy = null,
        ?SessionIntegrityInterface $integrity = null,
        ?string $signature = null,
    ): self {
        $graphCode = $data['graph_code'] ?? null;
        $flowId = $data['flow_id'] ?? null;
        $currentNodeId = $data['current_node'] ?? null;
        $contextData = $data['context'] ?? [];
        $historyData = $data['history'] ?? [];
        $createdAt = $data['created_at'] ?? null;
        $updatedAt = $data['updated_at'] ?? null;
        $lastTransitionAt = $data['last_transition_at'] ?? null;
        $graphVersion = $data['graph_version'] ?? null;
        $dslVersion = $data['dsl_version'] ?? null;

        if (!is_string($graphCode) || trim($graphCode) === '' || !is_int($currentNodeId)
            || ($flowId !== null && !is_int($flowId))) {
            throw new InvalidSessionStateException([
                'reason' => 'session_invalid_identifiers',
                'graph_code' => $graphCode,
                'flow_id' => $flowId,
                'current_node' => $currentNodeId,
            ]);
        }

        if (!is_array($contextData) || !is_array($historyData)) {
            throw new InvalidSessionStateException([
                'reason' => 'session_invalid_payload',
                'session' => $data,
            ]);
        }

        if (!is_int($createdAt) || !is_int($updatedAt) || !is_int($lastTransitionAt)) {
            throw new InvalidSessionStateException([
                'reason' => 'session_invalid_timestamps',
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
                'last_transition_at' => $lastTransitionAt,
            ]);
        }

        if ($graphVersion !== null && !is_string($graphVersion)) {
            throw new InvalidSessionStateException([
                'reason' => 'session_invalid_graph_version',
                'graph_version' => $graphVersion,
            ]);
        }

        if ($dslVersion !== null && !is_string($dslVersion)) {
            throw new InvalidSessionStateException([
                'reason' => 'session_invalid_dsl_version',
                'dsl_version' => $dslVersion,
            ]);
        }

        $state = new self(
            $graphCode,
            $currentNodeId,
            Context::fromArray($contextData, $contextPolicy),
            History::fromArray($historyData),
            $createdAt,
            $updatedAt,
            $lastTransitionAt,
            $graphVersion,
            $dslVersion,
            $flowId,
        );

        if ($integrity instanceof SessionIntegrityInterface) {
            // Every supplied signature representation must agree. An
            // explicit argument must not hide contradictory embedded data.
            $signatures = $signature === null ? [] : [$signature];
            foreach (['integrity', 'signature'] as $field) {
                if (array_key_exists($field, $data)) {
                    $signatures[] = $data[$field];
                }
            }
            $signature = $signatures[0] ?? null;
            foreach ($signatures as $candidate) {
                if (!is_string($candidate) || $candidate !== $signature) {
                    throw new SessionIntegrityException('signature_conflict');
                }
            }

            if (!is_string($signature) || $signature === '') {
                throw new SessionIntegrityException('signature_missing', [
                    'graph_code' => $graphCode,
                    'current_node' => $currentNodeId,
                ]);
            }

            if (!$integrity->verify($state, $signature)) {
                throw new SessionIntegrityException('signature_invalid', [
                    'graph_code' => $state->graphCode,
                    'current_node' => $state->currentNodeId,
                ]);
            }
        }

        return $state;
    }
}
