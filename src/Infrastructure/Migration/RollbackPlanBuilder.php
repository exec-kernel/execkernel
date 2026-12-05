<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use InvalidArgumentException;

final class RollbackPlanBuilder
{
    /**
     * Build a rollback plan based on the forward plan and snapshot.
     *
     * @param array<string, mixed> $graphSnapshot Snapshot used to resolve rollback state.
     * @return MigrationPlan Rollback plan derived from the original plan.
     *
     * @throws InvalidArgumentException When rollback data cannot be resolved.
     */
    public function build(
        MigrationPlan $plan,
        array $graphSnapshot,
        string $rollbackVersion,
        ?string $author = null,
        ?string $description = null,
        \ExecKernel\Domain\Versioning\CompatibilityMode $mode=\ExecKernel\Domain\Versioning\CompatibilityMode::LOOSE,
    ): MigrationPlan {
        if (trim($rollbackVersion) === '') {
            throw new InvalidArgumentException('La versión de rollback es obligatoria.');
        }

        $applier=new MigrationApplier();
        $applied=$applier->apply($plan,$graphSnapshot,$mode);
        \ExecKernel\Domain\Migration\MigrationVersion::assertNext($rollbackVersion,$applied);
        $nodes = $this->extractList($graphSnapshot, 'nodes');
        $edges = $this->extractList($graphSnapshot, 'edges');
        $labels = $this->extractList($graphSnapshot, 'labels');
        $metadata = $this->extractList($graphSnapshot, 'metadata');
        $conditions = $this->extractList($graphSnapshot, 'conditions');
        $disabledEdges = $this->extractList($graphSnapshot, 'disabled_edges');

        $nodesById = $this->indexById($nodes);
        $edgesById = $this->indexById($edges);

        $rollbackActions = [];
        foreach (array_reverse($plan->actions) as $action) {
            if (!is_array($action)) {
                throw new InvalidArgumentException('Cada acción de migración debe ser un array.');
            }

            $type = $this->resolveActionType($action);

            switch ($type) {
                case MigrationAction::ADD_NODE:
                    $rollbackActions[] = [
                        'type' => MigrationAction::REMOVE_NODE,
                        'nodeId' => $this->requireInt($action, 'nodeId'),
                    ];
                    break;
                case MigrationAction::REMOVE_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $node = $nodesById[$nodeId] ?? null;
                    if ($node === null) {
                        throw new InvalidArgumentException(sprintf('Nodo %d no disponible para rollback.', $nodeId));
                    }
                    $payload = $this->buildMetadataPayload($metadata, $nodeId);
                    $rollback = [
                        'type' => MigrationAction::ADD_NODE,
                        'nodeId' => $nodeId,
                        'metadata' => $payload,
                    ];
                    if (array_key_exists('is_terminal', $node)) {
                        $rollback['is_terminal'] = (bool) $node['is_terminal'];
                    }
                    $rollbackActions[] = $rollback;
                    break;
                case MigrationAction::RENAME_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->resolveLang($action, $graphSnapshot);
                    $title = $this->resolveNodeTitle($metadata, $nodeId, $lang);
                    $rollbackActions[] = [
                        'type' => MigrationAction::RENAME_NODE,
                        'nodeId' => $nodeId,
                        'lang' => $lang,
                        'title' => $title,
                    ];
                    break;
                case MigrationAction::UPDATE_NODE_METADATA:
                case MigrationAction::SET_TITLE:
                case MigrationAction::SET_SUBTITLE:
                case MigrationAction::SET_DESCRIPTION:
                case MigrationAction::ADD_TRANSLATION:
                case MigrationAction::REMOVE_TRANSLATION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $rollbackActions[] = [
                        'type' => MigrationAction::UPDATE_NODE_METADATA,
                        'nodeId' => $nodeId,
                        'metadata' => $this->buildMetadataPayload($metadata, $nodeId),
                    ];
                    break;
                case MigrationAction::MARK_AS_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $node = $nodesById[$nodeId] ?? null;
                    if ($node === null) {
                        throw new InvalidArgumentException(sprintf('Nodo %d no disponible para rollback.', $nodeId));
                    }
                    $rollbackActions[] = [
                        'type' => MigrationAction::SET_NODE_TERMINAL,
                        'nodeId' => $nodeId,
                        'is_terminal' => (bool) ($node['is_terminal'] ?? false),
                    ];
                    break;
                case MigrationAction::SET_NODE_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $node = $nodesById[$nodeId] ?? null;
                    if ($node === null) {
                        throw new InvalidArgumentException(sprintf('Nodo %d no disponible para rollback.', $nodeId));
                    }
                    $rollbackActions[] = [
                        'type' => MigrationAction::SET_NODE_TERMINAL,
                        'nodeId' => $nodeId,
                        'is_terminal' => (bool) ($node['is_terminal'] ?? false),
                    ];
                    break;
                case MigrationAction::ADD_EDGE:
                    $rollbackActions[] = [
                        'type' => MigrationAction::REMOVE_EDGE,
                        'edgeId' => $this->requireInt($action, 'edgeId'),
                    ];
                    break;
                case MigrationAction::REMOVE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $edge = $edgesById[$edgeId] ?? null;
                    if ($edge === null) {
                        throw new InvalidArgumentException(sprintf('Edge %d no disponible para rollback.', $edgeId));
                    }
                    $rollback = [
                        'type' => MigrationAction::ADD_EDGE,
                        'edgeId' => $edgeId,
                        'from' => $edge['from'] ?? null,
                        'to' => $edge['to'] ?? null,
                    ];
                    $labelsPayload = $this->buildLabelsPayload($labels, $edgeId);
                    if ($labelsPayload !== []) {
                        $rollback['labels'] = $labelsPayload;
                    }
                    $rulesPayload = $this->buildRulesPayload($conditions, $edgeId);
                    if ($rulesPayload !== []) {
                        $rollback['rules'] = $rulesPayload;
                    }
                    $rollbackActions[] = $rollback;
                    break;
                case MigrationAction::UPDATE_EDGE_LABELS:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rollbackActions[] = [
                        'type' => MigrationAction::UPDATE_EDGE_LABELS,
                        'edgeId' => $edgeId,
                        'labels' => $this->buildLabelsPayload($labels, $edgeId),
                    ];
                    break;
                case MigrationAction::UPDATE_EDGE_RULES:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rollbackActions[] = [
                        'type' => MigrationAction::UPDATE_EDGE_RULES,
                        'edgeId' => $edgeId,
                        'rules' => $this->buildRulesPayload($conditions, $edgeId),
                    ];
                    break;
                case MigrationAction::REMAP_EDGE_TARGET:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $edge = $edgesById[$edgeId] ?? null;
                    if ($edge === null) {
                        throw new InvalidArgumentException(sprintf('Edge %d no disponible para rollback.', $edgeId));
                    }
                    $rollbackActions[] = [
                        'type' => MigrationAction::REMAP_EDGE_TARGET,
                        'edgeId' => $edgeId,
                        'newTo' => $edge['to'] ?? null,
                    ];
                    break;
                case MigrationAction::DISABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    if (!array_key_exists($edgeId, $edgesById)) {
                        throw new InvalidArgumentException(sprintf('Edge %d no disponible para rollback.', $edgeId));
                    }
                    if (!in_array($edgeId, $disabledEdges, true)) {
                        $rollbackActions[] = [
                            'type' => MigrationAction::ENABLE_EDGE,
                            'edgeId' => $edgeId,
                        ];
                    }
                    break;
                case MigrationAction::ENABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    if (!array_key_exists($edgeId, $edgesById)) {
                        throw new InvalidArgumentException(sprintf('Edge %d no disponible para rollback.', $edgeId));
                    }
                    if (in_array($edgeId, $disabledEdges, true)) {
                        $rollbackActions[] = [
                            'type' => MigrationAction::DISABLE_EDGE,
                            'edgeId' => $edgeId,
                        ];
                    }
                    break;
                case MigrationAction::ADD_RULE:
                    $rollbackActions[] = [
                        'type' => MigrationAction::REMOVE_RULE,
                        'edgeId' => $this->requireInt($action, 'edgeId'),
                        'rule' => $this->requireArray($action, 'rule'),
                    ];
                    break;
                case MigrationAction::REMOVE_RULE:
                    $rollbackActions[] = [
                        'type' => MigrationAction::ADD_RULE,
                        'edgeId' => $this->requireInt($action, 'edgeId'),
                        'rule' => $this->requireArray($action, 'rule'),
                    ];
                    break;
                case MigrationAction::PATCH_RULE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulePayload = $this->restorePatchedRule($conditions, $edgeId, $this->requireArray($action, 'rule'));
                    $rollbackActions[] = [
                        'type' => MigrationAction::PATCH_RULE,
                        'edgeId' => $edgeId,
                        'rule' => $rulePayload,
                    ];
                    break;
                case MigrationAction::CREATE_FLOW_VERSION:
                    $rollbackActions[] = [
                        'type' => MigrationAction::DEPRECATE_FLOW_VERSION,
                        'value' => $this->requireFlowVersion($action),
                    ];
                    break;
                case MigrationAction::DEPRECATE_FLOW_VERSION:
                    $rollbackActions[] = [
                        'type' => MigrationAction::CREATE_FLOW_VERSION,
                        'value' => $this->requireFlowVersion($action),
                    ];
                    break;
                case MigrationAction::SET_DEFAULT_FLOW_VERSION:
                    $previous = $graphSnapshot['default_flow_version'] ?? null;
                    if (!is_string($previous) || $previous === '') {
                        throw new InvalidArgumentException('No se puede revertir SET_DEFAULT_FLOW_VERSION sin valor previo.');
                    }
                    $rollbackActions[] = [
                        'type' => MigrationAction::SET_DEFAULT_FLOW_VERSION,
                        'value' => $previous,
                    ];
                    break;
            }
        }

        $rollbackDescription = $description ?? sprintf('Rollback de %s', $plan->version);

        $rollback=new MigrationPlan(
            version: $rollbackVersion,
            author: $author ?? $plan->author,
            description: $rollbackDescription,
            actions: $rollbackActions,
            sourceSnapshotHash: \ExecKernel\Domain\Migration\MigrationSnapshot::hash($applied),
        );
        $restored=$applier->apply($rollback,$applied,$mode);
        if(\ExecKernel\Domain\Migration\MigrationSnapshot::content($restored)!==
            \ExecKernel\Domain\Migration\MigrationSnapshot::content($graphSnapshot)){
            throw new InvalidArgumentException('No se puede generar una compensación fiel; conservar la revisión original.');
        }
        return $rollback;
    }

    /**
     * @param array<string, mixed> $action
     */
    private function resolveActionType(array $action): MigrationAction
    {
        $rawType = $action['type'] ?? null;

        if ($rawType instanceof MigrationAction) {
            return $rawType;
        }

        if (is_string($rawType)) {
            $type = MigrationAction::tryFrom($rawType);
            if ($type !== null) {
                return $type;
            }
        }

        $value = is_scalar($rawType) ? (string) $rawType : 'desconocido';
        throw new InvalidArgumentException(sprintf('Tipo de acción inválido: %s.', $value));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function extractList(array $snapshot, string $key): array
    {
        $items = $snapshot[$key] ?? [];

        return is_array($items) ? $items : [];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function indexById(array $items): array
    {
        $indexed = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            if (is_int($id)) {
                $indexed[$id] = $item;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $action
     */
    private function requireInt(array $action, string $key): int
    {
        $value = $action[$key] ?? null;

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('La acción requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $action
     */
    private function requireString(array $action, string $key, array $fallbackKeys = []): string
    {
        $value = MigrationActionContract::alias($action,[$key,...$fallbackKeys]);

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('La acción requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $action
     * @param array<string, mixed> $graphSnapshot
     */
    private function resolveLang(array $action, array $graphSnapshot): string
    {
        if (array_key_exists('lang', $action)) {
            return $this->requireString($action, 'lang');
        }

        $defaultLang = $graphSnapshot['default_lang'] ?? null;
        if (is_string($defaultLang) && $defaultLang !== '') {
            return $defaultLang;
        }

        throw new InvalidArgumentException('La acción requiere lang válido.');
    }

    /**
     * @param array<string, mixed> $action
     * @return array<string, mixed>
     */
    private function requireArray(array $action, string $key): array
    {
        $value = $action[$key] ?? null;

        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('La acción requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $action
     */
    private function requireFlowVersion(array $action): string
    {
        $value=MigrationActionContract::alias($action,['value','version']);
        if(!is_string($value)||$value==='')throw new InvalidArgumentException('La acción requiere versión válida.');
        if(\ExecKernel\Domain\Versioning\VersionNumber::semver($value)===null)
            throw new InvalidArgumentException('La versión del flujo debe seguir formato SemVer.');
        return $value;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @return array<string, array<string, ?string>>
     */
    private function buildMetadataPayload(array $metadata, int $nodeId): array
    {
        $titles = [];
        $subtitles = [];
        $descriptions = [];

        foreach ($metadata as $entry) {
            if (($entry['node_id'] ?? null) !== $nodeId) {
                continue;
            }
            $lang = $entry['lang'] ?? null;
            if (!is_string($lang) || $lang === '') {
                continue;
            }
            $titles[$lang] = $entry['title'] ?? null;
            $subtitles[$lang] = $entry['subtitle'] ?? null;
            $descriptions[$lang] = $entry['description'] ?? null;
        }

        $payload = [];
        if ($titles !== []) {
            $payload['title'] = $titles;
        }
        if ($subtitles !== []) {
            $payload['subtitle'] = $subtitles;
        }
        if ($descriptions !== []) {
            $payload['description'] = $descriptions;
        }

        if ($payload === []) {
            $payload['title'] = [];
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     */
    private function resolveNodeTitle(array $metadata, int $nodeId, string $lang): string
    {
        foreach ($metadata as $entry) {
            if (($entry['node_id'] ?? null) !== $nodeId) {
                continue;
            }
            if (($entry['lang'] ?? null) !== $lang) {
                continue;
            }
            $title = $entry['title'] ?? null;
            if (is_string($title) && $title !== '') {
                return $title;
            }
        }

        throw new InvalidArgumentException(sprintf('No se pudo obtener el título previo del nodo %d.', $nodeId));
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @return array<string, string>
     */
    private function buildLabelsPayload(array $labels, int $edgeId): array
    {
        $payload = [];
        foreach ($labels as $entry) {
            if (($entry['edge_id'] ?? null) !== $edgeId) {
                continue;
            }
            $lang = $entry['lang'] ?? null;
            $text = $entry['text'] ?? null;
            if (!is_string($lang) || $lang === '' || !is_string($text) || $text === '') {
                continue;
            }
            $payload[$lang] = $text;
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @return array<int, array<string, mixed>>
     */
    private function buildRulesPayload(array $conditions, int $edgeId): array
    {
        $payload = [];
        foreach ($conditions as $entry) {
            if (($entry['edge_id'] ?? null) !== $edgeId) {
                continue;
            }
            $rule = $entry['rule'] ?? null;
            $params = $entry['params'] ?? null;
            if (!is_string($rule) || !is_array($params)) {
                continue;
            }
            $payload[] = [
                'rule' => $rule,
                'params' => $params,
            ] + (array_key_exists('version',$entry)?['version'=>$entry['version']]:[]);
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<string, mixed> $rulePayload
     * @return array<string, mixed>
     */
    private function restorePatchedRule(array $conditions, int $edgeId, array $rulePayload): array
    {
        $normalized = $this->normalizeRulePayload($rulePayload, $edgeId);
        foreach ($conditions as $condition) {
            if (($condition['edge_id'] ?? null) !== $edgeId) {
                continue;
            }
            if (($condition['rule'] ?? null) !== $normalized['rule']) {
                continue;
            }

            return [
                'rule' => $condition['rule'],
                'params' => $condition['params'] ?? [],
            ] + (array_key_exists('version',$condition)?['version'=>$condition['version']]:[]);
        }

        throw new InvalidArgumentException('No se pudo restaurar la regla parcheada.');
    }

    /**
     * @param array<string, mixed> $rulePayload
     * @return array{edge_id: int, rule: string, params: array<string, mixed>}
     */
    private function normalizeRulePayload(array $rulePayload, int $edgeId): array
    {
        return MigrationActionContract::rule($rulePayload,$edgeId);
    }
}
