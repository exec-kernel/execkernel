<?php

declare(strict_types=1);

namespace ExecKernel\Application\Api\Middleware;

use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Exception\MissingParameterException;
use ExecKernel\Replay\ReplayMode;

final class ReplayRequestValidator
{
    /**
     * @param array<string, mixed> $payload
     */
    public function validateExport(array $payload): ReplayExportRequest
    {
        $this->rejectSelectors($payload, ['start_step', 'end_step', 'replay_mode']);
        $sessionId = $payload['session_id'] ?? null;
        if (!is_string($sessionId) || trim($sessionId) === '') {
            throw new MissingParameterException('session_id');
        }

        $this->normalizeIdentity($sessionId, 'session_id');
        $mode = $payload['mode'] ?? null;
        $replayMode = null;
        if ($mode !== null) {
            if (!is_string($mode)) {
                throw new MalformedRequestException('mode debe ser string.', ['mode' => $mode]);
            }
            $replayMode = ReplayMode::tryFrom($mode);
            if ($replayMode === null) {
                throw new MalformedRequestException('mode inválido.', ['mode' => $mode]);
            }
        }

        $step = $this->normalizeOptionalInt($payload['step'] ?? null, 'step');
        $range = $payload['range'] ?? null;
        $rangeStart = null;
        $rangeEnd = null;

        if ($range !== null) {
            if (!is_string($range)) {
                throw new MalformedRequestException('range debe ser string.', ['range' => $range]);
            }

            if (!preg_match('/^\s*(\d+)\s*-\s*(\d+)\s*$/', $range, $matches)) {
                throw new MalformedRequestException('range debe tener el formato start-end.', ['range' => $range]);
            }

            $rangeStart = $this->normalizeOptionalInt($matches[1], 'range_start');
            $rangeEnd = $this->normalizeOptionalInt($matches[2], 'range_end');

            if ($rangeStart > $rangeEnd) {
                throw new MalformedRequestException('range no puede ser invertido.', [
                    'range_start' => $rangeStart,
                    'range_end' => $rangeEnd,
                ]);
            }
        }

        if ($step !== null && $rangeStart !== null) {
            throw new MalformedRequestException('step y range son mutuamente excluyentes.');
        }

        return new ReplayExportRequest($sessionId, $replayMode, $step, $rangeStart, $rangeEnd);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validateExecution(array $payload, string $action, ?string $sessionIdFromPath): ReplayExecutionRequest
    {
        $this->rejectSelectors($payload, ['step', 'range', 'mode']);
        if ($sessionIdFromPath !== null && array_key_exists('session_id', $payload)
            && $payload['session_id'] !== $sessionIdFromPath) {
            throw new MalformedRequestException('session_id contradictorio.');
        }
        $sessionId = $sessionIdFromPath;
        if ($sessionId === null) {
            $sessionId = $payload['session_id'] ?? null;
        }
        if (!is_string($sessionId) || trim($sessionId) === '') {
            throw new MissingParameterException('session_id');
        }

        $this->normalizeIdentity($sessionId, 'session_id');
        $replayMode = $this->resolveReplayMode($payload, $action);
        $graphCode = $this->normalizeGraphCode($payload['graph_code'] ?? null);
        $flowId = $this->normalizeFlowId($payload['flow_id'] ?? null);
        $engineVersion = $this->normalizeEngineVersion($payload['engine_version'] ?? null);
        $graphVersion = $this->normalizeIdentity($payload['graph_version'] ?? null, 'graph_version');
        $dslVersion = $this->normalizeIdentity($payload['dsl_version'] ?? null, 'dsl_version');
        $allowSideEffects = $this->normalizeOptionalBool($payload['allow_side_effects'] ?? null, 'allow_side_effects');
        $allowWebhooks = $this->normalizeOptionalBool($payload['allow_webhooks'] ?? null, 'allow_webhooks');

        $startStep = $this->normalizeOptionalInt($payload['start_step'] ?? null, 'start_step');
        $endStep = $this->normalizeOptionalInt($payload['end_step'] ?? null, 'end_step');

        if ($action === 'session' && ($startStep !== null || $endStep !== null)) {
            throw new MalformedRequestException('Use /api/replay/partial para seleccionar un rango.');
        }

        if ($action === 'partial') {
            if ($startStep === null) {
                throw new MissingParameterException('start_step');
            }
            if ($endStep === null) {
                throw new MissingParameterException('end_step');
            }
        }

        if ($startStep !== null && $endStep !== null && $startStep > $endStep) {
            throw new MalformedRequestException('start_step no puede ser mayor que end_step.', [
                'start_step' => $startStep,
                'end_step' => $endStep,
            ]);
        }

        $overrides = $payload['overrides'] ?? [];
        if (!is_array($overrides) || array_diff(array_keys($overrides), ['context']) !== []) {
            throw new MalformedRequestException('overrides debe ser un objeto.', ['overrides' => $overrides]);
        }

        $contextOverrides = $overrides['context'] ?? [];
        if ($contextOverrides === null) {
            $contextOverrides = [];
        }
        if (!is_array($contextOverrides) || count(array_filter(array_keys($contextOverrides), 'is_string')) !== count($contextOverrides)) {
            throw new MalformedRequestException('overrides.context debe ser un objeto.', [
                'context' => $contextOverrides,
            ]);
        }

        $sourceKind=array_key_exists('source_kind',$payload)?$payload['source_kind']:'debug_trace';
        if (!in_array($sourceKind,['debug_trace','state_export_scenario'],true)
            || ($sourceKind==='state_export_scenario' && $replayMode->isStrict())) {
            throw new MalformedRequestException('source_kind incompatible con replay_mode.');
        }

        return new ReplayExecutionRequest(
            $sessionId,
            $replayMode,
            $graphCode,
            $flowId,
            $startStep,
            $endStep,
            $engineVersion,
            $contextOverrides,
            $allowSideEffects,
            $allowWebhooks,
            $sourceKind,
            $graphVersion,
            $dslVersion,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function resolveReplayMode(array $payload, string $action): ReplayMode
    {
        $mode = $payload['replay_mode'] ?? null;

        if ($action === 'compare') {
            if ($mode !== null && $mode !== ReplayMode::REEVALUATION->value) {
                throw new MalformedRequestException('replay_mode debe ser reeval para compare.', [
                    'replay_mode' => $mode,
                ]);
            }

            return ReplayMode::REEVALUATION;
        }

        if ($mode === null) {
            return ReplayMode::STRICT;
        }

        if (!is_string($mode)) {
            throw new MalformedRequestException('replay_mode debe ser string.', ['replay_mode' => $mode]);
        }

        $replayMode = ReplayMode::tryFrom($mode);
        if ($replayMode === null) {
            throw new MalformedRequestException('replay_mode inválido.', ['replay_mode' => $mode]);
        }

        return $replayMode;
    }

    private function normalizeIdentity(mixed $value, string $field): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || trim($value) === '' || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new MalformedRequestException($field . ' debe ser string no vacío.');
        }
        return $value;
    }

    /** @param array<string,mixed> $payload @param list<string> $selectors */
    private function rejectSelectors(array $payload, array $selectors): void
    {
        foreach ($selectors as $selector) {
            if (array_key_exists($selector, $payload)) {
                throw new MalformedRequestException('Selector no válido para esta ruta.');
            }
        }
    }

    private function normalizeGraphCode(mixed $graphCode): ?string
    {
        return $this->normalizeIdentity($graphCode, 'graph_code');
    }

    private function normalizeFlowId(mixed $flowId): ?int
    {
        if ($flowId === null || is_int($flowId)) return $flowId;
        throw new MalformedRequestException('flow_id debe ser un entero JSON.');
    }

    private function normalizeEngineVersion(mixed $engineVersion): ?string
    {
        return $this->normalizeIdentity($engineVersion, 'engine_version');
    }

    private function normalizeOptionalInt(mixed $value, string $field): ?int
    {
        if ($value === null) return null;
        if (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $digits = ltrim($value, '0');
            $value = filter_var($digits === '' ? '0' : $digits, FILTER_VALIDATE_INT);
        }
        if (!is_int($value) || $value < 0) {
            throw new MalformedRequestException($field . ' debe ser un entero no negativo representable.');
        }
        return $value;
    }

    private function normalizeOptionalBool(mixed $value, string $field): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (!is_bool($value)) {
            throw new MalformedRequestException(sprintf('%s debe ser booleano.', $field), [$field => $value]);
        }

        return $value;
    }
}

final class ReplayExportRequest
{
    public function __construct(
        public readonly string $sessionId,
        public readonly ?ReplayMode $mode,
        public readonly ?int $step,
        public readonly ?int $rangeStart,
        public readonly ?int $rangeEnd,
    ) {
    }
}

final class ReplayExecutionRequest
{
    /**
     * @param array<string, mixed> $contextOverrides
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly ReplayMode $mode,
        public readonly ?string $graphCode,
        public readonly ?int $flowId,
        public readonly ?int $startStep,
        public readonly ?int $endStep,
        public readonly ?string $engineVersion,
        public readonly array $contextOverrides,
        public readonly ?bool $allowSideEffects,
        public readonly ?bool $allowWebhooks,
        public readonly string $sourceKind = 'debug_trace',
        public readonly ?string $graphVersion = null,
        public readonly ?string $dslVersion = null,
    ) {
    }
}
