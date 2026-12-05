<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Migration\MigrationValidatorInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use InvalidArgumentException;

final class MigrationValidator implements MigrationValidatorInterface
{
    /**
     * Validate a migration plan against a graph snapshot.
     *
     * @param array<string, mixed> $graphSnapshot
     *
     * @throws InvalidArgumentException When the plan or snapshot is invalid.
     */
    public function validate(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): void
    {
        if (!is_array($plan->actions) || $plan->actions === []) {
            throw new InvalidArgumentException('El plan de migración debe incluir al menos una acción.');
        }

        \ExecKernel\Domain\Migration\MigrationSnapshot::validateShape($graphSnapshot);
        if(!array_is_list($plan->actions))throw new InvalidArgumentException('Las acciones deben ser una lista.');
        if($plan->sourceSnapshotHash!==null&&$plan->sourceSnapshotHash!==\ExecKernel\Domain\Migration\MigrationSnapshot::hash($graphSnapshot))
            throw new InvalidArgumentException('El snapshot no coincide con el origen de la migración.');
        $this->assertStrictSnapshotHasActiveMetadata($graphSnapshot, $mode);
        $this->assertVersionIsUnique($plan, $graphSnapshot);

        $nodes = $this->extractList($graphSnapshot, 'nodes');
        $edges = $this->extractList($graphSnapshot, 'edges');
        $labels = $this->extractList($graphSnapshot, 'labels');
        $metadata = $this->extractList($graphSnapshot, 'metadata');
        $outputs = $this->extractList($graphSnapshot, 'outputs');
        $conditions = $this->extractList($graphSnapshot, 'conditions');

        $nodesById = $this->indexById($nodes);
        $edgesById = $this->indexById($edges);
        $activeNodes = $this->extractActiveIds($graphSnapshot, 'active_nodes');
        $activeEdges = $this->extractActiveIds($graphSnapshot, 'active_edges');
        $trackFlowVersions = true;
        $flowVersions = $this->extractFlowVersions($graphSnapshot);
        if ($trackFlowVersions && $flowVersions === null) {
            $flowVersions = [];
        }
        $defaultFlowVersion = $trackFlowVersions
            ? $this->extractOptionalStringValue($graphSnapshot, 'default_flow_version')
            : null;

        foreach ($plan->actions as $action) {
            if (!is_array($action)) {
                throw new InvalidArgumentException('Cada acción de migración debe ser un array.');
            }

            $type = $this->resolveActionType($action);

            switch ($type) {
                case MigrationAction::ADD_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $metadataPayload = $this->requireArray($action, 'metadata');
                    if ($this->shouldSkipExistingNode($nodeId, $nodesById, $mode)) {
                        MigrationActionContract::assertExistingNode($nodesById[$nodeId],$metadata,$action,$this->normalizeMetadataPayload($metadataPayload,$nodeId));
                        break;
                    }
                    $node = ['id' => $nodeId];
                    $isTerminal = $this->resolveOptionalBool($action, ['is_terminal', 'isTerminal']);
                    if ($isTerminal !== null) {
                        $node['is_terminal'] = $isTerminal;
                    }
                    $nodesById[$nodeId] = $node;
                    $nodes[] = $node;
                    $metadata = array_merge($metadata, $this->normalizeMetadataPayload($metadataPayload, $nodeId));
                    break;
                case MigrationAction::REMOVE_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $this->assertNodeHasNoEdges($nodeId, $edgesById);
                    $this->assertNotActiveNode($nodeId, $activeNodes, $mode);
                    unset($nodesById[$nodeId]);
                    $nodes = $this->filterById($nodes, $nodeId);
                    $metadata = $this->filterByNodeId($metadata, $nodeId);
                    $outputs = $this->filterByNodeId($outputs, $nodeId);
                    break;
                case MigrationAction::UPDATE_NODE_METADATA:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $metadataPayload = $this->requireArray($action, 'metadata');
                    $metadata = $this->replaceMetadataForNode($metadata, $nodeId, $metadataPayload);
                    break;
                case MigrationAction::SET_TITLE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['title', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'title', $value);
                    break;
                case MigrationAction::SET_SUBTITLE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['subtitle', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'subtitle', $value);
                    break;
                case MigrationAction::SET_DESCRIPTION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['description', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'description', $value);
                    break;
                case MigrationAction::ADD_TRANSLATION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->requireString($action, 'lang');
                    $payload = $this->extractTranslationPayload($action);
                    $metadata = $this->mergeTranslation($metadata, $nodeId, $lang, $payload);
                    break;
                case MigrationAction::REMOVE_TRANSLATION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->requireString($action, 'lang');
                    $metadata = $this->filterByNodeAndLang($metadata, $nodeId, $lang);
                    break;
                case MigrationAction::RENAME_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $lang = $this->resolveLang($action, $graphSnapshot);
                    $title = $this->requireString($action, 'title', ['name', 'value', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'title', $title);
                    break;
                case MigrationAction::MARK_AS_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    if(!($nodesById[$nodeId]['is_terminal']??false))$this->assertNotActiveNode($nodeId,$activeNodes,$mode);
                    $nodesById[$nodeId]['is_terminal'] = true;
                    $nodes = $this->updateNodeTerminalFlag($nodes, $nodeId, true);
                    break;
                case MigrationAction::SET_NODE_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $this->assertNodeExists($nodeId, $nodesById);
                    $isTerminal = $this->requireBool($action, ['is_terminal', 'isTerminal']);
                    if(($nodesById[$nodeId]['is_terminal']??false)!==$isTerminal)$this->assertNotActiveNode($nodeId,$activeNodes,$mode);
                    $nodesById[$nodeId]['is_terminal'] = $isTerminal;
                    $nodes = $this->updateNodeTerminalFlag($nodes, $nodeId, $isTerminal);
                    break;
                case MigrationAction::ADD_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $from = $this->requireInt($action, 'from');
                    $to = $this->requireInt($action, 'to');
                    $labelsPayload = $this->resolveOptionalArray($action, 'labels');
                    $rulesPayload = $this->resolveOptionalArray($action, 'rules');
                    if ($this->shouldSkipExistingEdge($edgeId, $edgesById, $mode)) {
                        MigrationActionContract::assertExistingEdge($edgesById[$edgeId],$from,$to,$labels,$conditions,
                            $labelsPayload===null?null:$this->normalizeLabelsPayload($labelsPayload,$edgeId),
                            $rulesPayload===null?null:$this->normalizeRulesPayload($rulesPayload,$edgeId,'rules'));
                        break;
                    }
                    $this->assertNodeExists($from, $nodesById);
                    $this->assertNodeExists($to, $nodesById);
                    $edge = ['id' => $edgeId, 'from' => $from, 'to' => $to];
                    $edgesById[$edgeId] = $edge;
                    $edges[] = $edge;
                    if ($labelsPayload !== null) {
                        $labels = array_merge($labels, $this->normalizeLabelsPayload($labelsPayload, $edgeId));
                    }
                    if ($rulesPayload !== null) {
                        $conditions = array_merge($conditions, $this->normalizeRulesPayload($rulesPayload, $edgeId, 'rules'));
                    }
                    break;
                case MigrationAction::REMOVE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    $this->assertNotActiveEdge($edgeId, $activeEdges, $mode);
                    unset($edgesById[$edgeId]);
                    $edges = $this->filterById($edges, $edgeId);
                    $labels = $this->filterByEdgeId($labels, $edgeId);
                    $conditions = $this->filterByEdgeId($conditions, $edgeId);
                    break;
                case MigrationAction::UPDATE_EDGE_RULES:
                case MigrationAction::UPDATE_EDGE_LABELS:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    if ($type === MigrationAction::UPDATE_EDGE_LABELS) {
                        $labelsPayload = $this->requireArray($action, 'labels');
                        $labels = $this->replaceLabelsForEdge($labels, $edgeId, $labelsPayload);
                    }
                    if ($type === MigrationAction::UPDATE_EDGE_RULES) {
                        $this->assertNotActiveEdge($edgeId,$activeEdges,$mode);
                        $rulesPayload = $this->requireArray($action, 'rules');
                        $conditions = $this->replaceConditionsForEdge($conditions, $edgeId, $rulesPayload, 'rules');
                    }
                    break;
                case MigrationAction::REMAP_EDGE_TARGET:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $newTo = $this->requireInt($action, 'newTo');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    $this->assertNodeExists($newTo, $nodesById);
                    $this->assertNotActiveEdge($edgeId, $activeEdges, $mode);
                    $edgesById[$edgeId]['to'] = $newTo;
                    $edges = $this->replaceEdgeTarget($edges, $edgeId, $newTo);
                    break;
                case MigrationAction::DISABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    $this->assertNotActiveEdge($edgeId, $activeEdges, $mode);
                    break;
                case MigrationAction::ENABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    break;
                case MigrationAction::ADD_RULE:
                case MigrationAction::REMOVE_RULE:
                case MigrationAction::PATCH_RULE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulePayload = $this->requireArray($action, 'rule');
                    $this->assertEdgeExists($edgeId, $edgesById);
                    $this->assertNotActiveEdge($edgeId,$activeEdges,$mode);
                    if ($type === MigrationAction::ADD_RULE) {
                        $normalizedRule = $this->normalizeRulePayload($rulePayload, $edgeId, 'rule');
                        if ($this->conditionExists($conditions, $normalizedRule)) {
                            if ($mode->isStrict()) {
                                throw new InvalidArgumentException('Regla duplicada en migración.');
                            }
                            break;
                        }
                        $conditions[] = $normalizedRule;
                    }
                    if ($type === MigrationAction::REMOVE_RULE) {
                        $conditions = $this->removeCondition($conditions, $edgeId, $rulePayload);
                    }
                    if ($type === MigrationAction::PATCH_RULE) {
                        $conditions = $this->patchCondition($conditions, $edgeId, $rulePayload);
                    }
                    break;
                case MigrationAction::CREATE_FLOW_VERSION:
                case MigrationAction::DEPRECATE_FLOW_VERSION:
                case MigrationAction::SET_DEFAULT_FLOW_VERSION:
                    $flowVersion = $this->requireFlowVersion($action);
                    $this->assertSemver($flowVersion);
                    if ($trackFlowVersions) {
                        if ($type === MigrationAction::CREATE_FLOW_VERSION) {
                            $flowVersions = $this->addFlowVersion($flowVersions, $flowVersion);
                        }
                        if ($type === MigrationAction::DEPRECATE_FLOW_VERSION) {
                            $this->assertFlowVersionExists($flowVersion, $flowVersions, 'deprecar');
                            $flowVersions = $this->removeFlowVersion($flowVersions, $flowVersion);
                            if ($defaultFlowVersion === $flowVersion) {
                                $defaultFlowVersion = null;
                            }
                        }
                        if ($type === MigrationAction::SET_DEFAULT_FLOW_VERSION) {
                            $this->assertFlowVersionExists($flowVersion, $flowVersions, 'definir por defecto');
                            $defaultFlowVersion = $flowVersion;
                        }
                    }
                    break;
            }
        }

        $this->validatePostMigrationGraph(
            $graphSnapshot,
            $nodes,
            $edges,
            $labels,
            $metadata,
            $outputs,
            $conditions,
            $mode
        );
    }

    /**
     * Validate a graph snapshot without applying a migration plan.
     *
     * @param array<string, mixed> $graphSnapshot
     *
     * @throws InvalidArgumentException When the snapshot is invalid.
     */
    public function validateSnapshot(array $graphSnapshot, CompatibilityMode $mode): void
    {
        \ExecKernel\Domain\Migration\MigrationSnapshot::validateShape($graphSnapshot);
        $this->assertStrictSnapshotHasActiveMetadata($graphSnapshot, $mode);
        $nodes = $this->extractList($graphSnapshot, 'nodes');
        $edges = $this->extractList($graphSnapshot, 'edges');
        $labels = $this->extractList($graphSnapshot, 'labels');
        $metadata = $this->extractList($graphSnapshot, 'metadata');
        $outputs = $this->extractList($graphSnapshot, 'outputs');
        $conditions = $this->extractList($graphSnapshot, 'conditions');

        $this->validatePostMigrationGraph(
            $graphSnapshot,
            $nodes,
            $edges,
            $labels,
            $metadata,
            $outputs,
            $conditions,
            $mode
        );
    }

    /**
     * @param array<string, mixed> $graphSnapshot
     */
    private function assertStrictSnapshotHasActiveMetadata(array $graphSnapshot, CompatibilityMode $mode): void
    {
        if (!$mode->isStrict()) {
            return;
        }

        $hasActiveNodes = array_key_exists('active_nodes', $graphSnapshot);
        $hasActiveEdges = array_key_exists('active_edges', $graphSnapshot);

        if (!$hasActiveNodes || !$hasActiveEdges) {
            throw new InvalidArgumentException('El snapshot estricto requiere active_nodes y active_edges.');
        }

        if (!is_array($graphSnapshot['active_nodes']) || !is_array($graphSnapshot['active_edges'])) {
            throw new InvalidArgumentException('El snapshot estricto requiere active_nodes y active_edges.');
        }
    }

    private function assertVersionIsUnique(MigrationPlan $plan, array $graphSnapshot): void
    {
        \ExecKernel\Domain\Migration\MigrationVersion::assertNext($plan->version,$graphSnapshot);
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
     * @param array<string, mixed> $graphSnapshot
     * @return array<int, array<string, mixed>>
     */
    private function extractList(array $graphSnapshot, string $key): array
    {
        $items = $graphSnapshot[$key] ?? [];

        return is_array($items) ? $items : [];
    }

    /**
     * @param array<string, mixed> $graphSnapshot
     * @return int[]
     */
    private function extractActiveIds(array $graphSnapshot, string $key): array
    {
        $ids = $graphSnapshot[$key] ?? [];

        if (!is_array($ids)) {
            return [];
        }

        $filtered = [];
        foreach ($ids as $id) {
            if (is_int($id)) {
                $filtered[] = $id;
            }
        }

        return $filtered;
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
     * @param array<int, string> $keys
     */
    private function requireBool(array $action, array $keys): bool
    {
        $value=MigrationActionContract::alias($action,$keys);
        if(!is_bool($value))throw new InvalidArgumentException('La acción requiere flag booleano válido.');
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

        $defaultLang = $this->extractOptionalStringValue($graphSnapshot, 'default_lang');
        if ($defaultLang !== null) {
            return $defaultLang;
        }

        throw new InvalidArgumentException('La acción requiere lang válido.');
    }

    /**
     * @param array<int, array<string, mixed>> $nodesById
     */
    private function assertNodeExists(int $nodeId, array $nodesById): void
    {
        if (!array_key_exists($nodeId, $nodesById)) {
            throw new InvalidArgumentException(sprintf('Nodo inexistente: %d.', $nodeId));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodesById
     */
    private function shouldSkipExistingNode(int $nodeId, array $nodesById, CompatibilityMode $mode): bool
    {
        if (array_key_exists($nodeId, $nodesById)) {
            if ($mode->isStrict()) {
                throw new InvalidArgumentException(sprintf('Nodo duplicado en migración: %d.', $nodeId));
            }

            return true;
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $edgesById
     */
    private function assertEdgeExists(int $edgeId, array $edgesById): void
    {
        if (!array_key_exists($edgeId, $edgesById)) {
            throw new InvalidArgumentException(sprintf('Edge inexistente: %d.', $edgeId));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $edgesById
     */
    private function shouldSkipExistingEdge(int $edgeId, array $edgesById, CompatibilityMode $mode): bool
    {
        if (array_key_exists($edgeId, $edgesById)) {
            if ($mode->isStrict()) {
                throw new InvalidArgumentException(sprintf('Edge duplicado en migración: %d.', $edgeId));
            }

            return true;
        }

        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $edgesById
     */
    private function assertNodeHasNoEdges(int $nodeId, array $edgesById): void
    {
        foreach ($edgesById as $edge) {
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if ($from === $nodeId || $to === $nodeId) {
                throw new InvalidArgumentException(sprintf('Nodo %d referenciado por edges existentes.', $nodeId));
            }
        }
    }

    /**
     * @param int[] $activeNodes
     */
    private function assertNotActiveNode(int $nodeId, array $activeNodes, CompatibilityMode $mode): void
    {
        if ($mode->isStrict() && in_array($nodeId, $activeNodes, true)) {
            throw new InvalidArgumentException(sprintf('No se puede eliminar un nodo activo (%d) en modo estricto.', $nodeId));
        }
    }

    /**
     * @param int[] $activeEdges
     */
    private function assertNotActiveEdge(int $edgeId, array $activeEdges, CompatibilityMode $mode): void
    {
        if ($mode->isStrict() && in_array($edgeId, $activeEdges, true)) {
            throw new InvalidArgumentException(sprintf('No se puede modificar un edge activo (%d) en modo estricto.', $edgeId));
        }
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
    private function resolveOptionalArray(array $action, string $key): ?array
    {
        if (!array_key_exists($key, $action)) {
            return null;
        }

        return $this->requireArray($action, $key);
    }

    /**
     * @param array<string, mixed> $action
     * @param string[] $keys
     */
    private function resolveOptionalBool(array $action, array $keys): ?bool
    {
        foreach($keys as $key)if(array_key_exists($key,$action))return $this->requireBool($action,$keys);
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function filterById(array $items, int $id): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['id'] ?? null) !== $id
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function filterByNodeId(array $items, int $nodeId): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['node_id'] ?? null) !== $nodeId
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function filterByEdgeId(array $items, int $edgeId): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['edge_id'] ?? null) !== $edgeId
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     * @return array<int, array<string, mixed>>
     */
    private function replaceEdgeTarget(array $edges, int $edgeId, int $newTo): array
    {
        foreach ($edges as $index => $edge) {
            if (($edge['id'] ?? null) === $edgeId) {
                $edge['to'] = $newTo;
                $edges[$index] = $edge;
            }
        }

        return $edges;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function replaceMetadataForNode(array $metadata, int $nodeId, array $payload): array
    {
        $metadata = $this->filterByNodeId($metadata, $nodeId);

        return array_merge($metadata, $this->normalizeMetadataPayload($payload, $nodeId));
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @return array<int, array<string, mixed>>
     */
    private function setMetadataField(array $metadata, int $nodeId, string $lang, string $field, string $value): array
    {
        $entry = [
            'node_id' => $nodeId,
            'lang' => $lang,
            $field => $value,
        ];

        return $this->setMetadataEntry($metadata, $nodeId, $lang, $entry);
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    private function setMetadataEntry(array $metadata, int $nodeId, string $lang, array $entry): array
    {
        foreach ($metadata as $index => $existing) {
            if (($existing['node_id'] ?? null) === $nodeId && ($existing['lang'] ?? null) === $lang) {
                $metadata[$index] = array_merge($existing, $entry);
                return $metadata;
            }
        }

        $metadata[] = $entry;

        return $metadata;
    }

    /**
     * @param array<string, mixed> $action
     * @return array<string, ?string>
     */
    private function extractTranslationPayload(array $action): array
    {
        $payload = [
            'title' => $action['title'] ?? null,
            'subtitle' => $action['subtitle'] ?? null,
            'description' => $action['description'] ?? null,
        ];

        foreach ($payload as $key => $value) {
            if ($value !== null && !is_string($value)) {
                throw new InvalidArgumentException(sprintf('La acción requiere %s válido.', $key));
            }
        }

        if ($payload['title'] === null && $payload['subtitle'] === null && $payload['description'] === null) {
            throw new InvalidArgumentException('La traducción debe incluir al menos un campo de metadata.');
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @param array<string, ?string> $payload
     * @return array<int, array<string, mixed>>
     */
    private function mergeTranslation(array $metadata, int $nodeId, string $lang, array $payload): array
    {
        $entry = [
            'node_id' => $nodeId,
            'lang' => $lang,
            'title' => $payload['title'] ?? null,
            'subtitle' => $payload['subtitle'] ?? null,
            'description' => $payload['description'] ?? null,
        ];

        return $this->setMetadataEntry($metadata, $nodeId, $lang, $entry);
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @return array<int, array<string, mixed>>
     */
    private function filterByNodeAndLang(array $metadata, int $nodeId, string $lang): array
    {
        return array_values(array_filter(
            $metadata,
            static fn (array $entry): bool => ($entry['node_id'] ?? null) !== $nodeId || ($entry['lang'] ?? null) !== $lang
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function replaceLabelsForEdge(array $labels, int $edgeId, array $payload): array
    {
        $labels = $this->filterByEdgeId($labels, $edgeId);

        return array_merge($labels, $this->normalizeLabelsPayload($payload, $edgeId));
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<string, mixed> $rulesPayload
     * @return array<int, array<string, mixed>>
     */
    private function replaceConditionsForEdge(array $conditions, int $edgeId, array $rulesPayload, string $contextKey): array
    {
        $conditions = $this->filterByEdgeId($conditions, $edgeId);

        return array_merge($conditions, $this->normalizeRulesPayload($rulesPayload, $edgeId, $contextKey));
    }

    /**
     * @param array<int, array<string, mixed>> $metadataPayload
     * @return array<int, array<string, mixed>>
     */
    private function normalizeMetadataPayload(array $metadataPayload, int $nodeId): array
    {
        if ($metadataPayload === []) {
            return [];
        }

        if (array_is_list($metadataPayload)) {
            $normalized = [];
            foreach ($metadataPayload as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Metadata inválida en acción.');
                }
                $lang = $entry['lang'] ?? null;
                if (!is_string($lang) || $lang === '') {
                    throw new InvalidArgumentException('Metadata requiere lang válido.');
                }

                $normalized[] = [
                    'node_id' => $nodeId,
                    'lang' => $lang,
                    'title' => $this->resolveOptionalString($entry, 'title'),
                    'subtitle' => $this->resolveOptionalString($entry, 'subtitle'),
                    'description' => $this->resolveOptionalString($entry, 'description'),
                ];
            }

            return $normalized;
        }

        $title = $metadataPayload['title'] ?? null;
        $subtitle = $metadataPayload['subtitle'] ?? null;
        $description = $metadataPayload['description'] ?? null;

        $this->assertOptionalTranslationArray($title, 'title');
        $this->assertOptionalTranslationArray($subtitle, 'subtitle');
        $this->assertOptionalTranslationArray($description, 'description');

        $langs = array_unique(array_merge(
            is_array($title) ? array_keys($title) : [],
            is_array($subtitle) ? array_keys($subtitle) : [],
            is_array($description) ? array_keys($description) : [],
        ));

        $normalized = [];
        foreach ($langs as $lang) {
            if (!is_string($lang) || $lang === '') {
                throw new InvalidArgumentException('Metadata requiere lang válido.');
            }
            $normalized[] = [
                'node_id' => $nodeId,
                'lang' => $lang,
                'title' => $title[$lang] ?? null,
                'subtitle' => $subtitle[$lang] ?? null,
                'description' => $description[$lang] ?? null,
            ];
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function normalizeLabelsPayload(array $payload, int $edgeId): array
    {
        if ($payload === []) {
            return [];
        }

        if (array_is_list($payload)) {
            $normalized = [];
            foreach ($payload as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException('Labels inválidos en acción.');
                }
                $lang = $entry['lang'] ?? null;
                $text = $entry['text'] ?? null;
                if (!is_string($lang) || $lang === '' || !is_string($text) || $text === '') {
                    throw new InvalidArgumentException('Label requiere lang y text válidos.');
                }
                $normalized[] = [
                    'edge_id' => $edgeId,
                    'lang' => $lang,
                    'text' => $text,
                ];
            }

            return $normalized;
        }

        $normalized = [];
        foreach ($payload as $lang => $text) {
            if (!is_string($lang) || $lang === '' || !is_string($text) || $text === '') {
                throw new InvalidArgumentException('Label requiere lang y text válidos.');
            }
            $normalized[] = [
                'edge_id' => $edgeId,
                'lang' => $lang,
                'text' => $text,
            ];
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $rulesPayload
     * @return array<int, array<string, mixed>>
     */
    private function normalizeRulesPayload(array $rulesPayload, int $edgeId, string $contextKey): array
    {
        $normalized = [];
        foreach ($rulesPayload as $rulePayload) {
            if (!is_array($rulePayload)) {
                throw new InvalidArgumentException(sprintf('Regla inválida en %s.', $contextKey));
            }
            $normalized[] = $this->normalizeRulePayload($rulePayload, $edgeId, $contextKey);
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $rulePayload
     * @return array{edge_id: int, rule: string, params: array<string, mixed>}
     */
    private function normalizeRulePayload(array $rulePayload, int $edgeId, string $contextKey): array
    {
        return MigrationActionContract::rule($rulePayload,$edgeId);
    }

    private function normalizeRuleName(string $ruleName): string
    {
        return strtolower($ruleName);
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<string, mixed> $rulePayload
     * @return array<int, array<string, mixed>>
     */
    private function removeCondition(array $conditions, int $edgeId, array $rulePayload): array
    {
        return MigrationActionContract::remove($conditions,$edgeId,$rulePayload);
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<string, mixed> $rulePayload
     * @return array<int, array<string, mixed>>
     */
    private function patchCondition(array $conditions, int $edgeId, array $rulePayload): array
    {
        return MigrationActionContract::patch($conditions,$edgeId,$rulePayload);
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array{edge_id: int, rule: string, params: array<string, mixed>} $target
     */
    private function conditionExists(array $conditions, array $target): bool
    {
        return MigrationActionContract::conditionExists($conditions,$target);
    }

    private function resolveOptionalString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Metadata requiere %s válido.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractOptionalStringValue(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload)) {
            return null;
        }

        $value = $payload[$key];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf('El campo %s debe ser un string válido.', $key));
        }

        return $value;
    }

    private function assertOptionalTranslationArray(mixed $value, string $key): void
    {
        if ($value === null) {
            return;
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException(sprintf('Metadata requiere %s válido.', $key));
        }
        foreach ($value as $lang => $text) {
            if (!is_string($lang) || $lang === '' || ($text !== null && !is_string($text))) {
                throw new InvalidArgumentException(sprintf('Metadata requiere %s válido.', $key));
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function updateNodeTerminalFlag(array $nodes, int $nodeId, bool $isTerminal): array
    {
        foreach ($nodes as $index => $node) {
            if (($node['id'] ?? null) === $nodeId) {
                $node['is_terminal'] = $isTerminal;
                $nodes[$index] = $node;
                break;
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $graphSnapshot
     * @return string[]|null
     */
    private function extractFlowVersions(array $graphSnapshot): ?array
    {
        if (!array_key_exists('flow_versions', $graphSnapshot)) {
            return null;
        }

        $versions = $graphSnapshot['flow_versions'];
        if (!is_array($versions)) {
            return [];
        }

        $filtered = array_values(array_filter($versions, static fn ($version): bool => is_string($version) && $version !== ''));

        return array_values(array_unique($filtered));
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

    private function assertSemver(string $version): void
    {
        if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version) !== 1) {
            throw new InvalidArgumentException('La versión del flujo debe seguir formato SemVer.');
        }
    }

    /**
     * @param string[] $versions
     */
    private function addFlowVersion(array $versions, string $version): array
    {
        if (!in_array($version, $versions, true)) {
            $versions[] = $version;
        }

        return $versions;
    }

    /**
     * @param string[] $versions
     */
    private function removeFlowVersion(array $versions, string $version): array
    {
        return array_values(array_filter($versions, static fn (string $entry): bool => $entry !== $version));
    }

    /**
     * @param string[] $versions
     */
    private function assertFlowVersionExists(string $version, array $versions, string $verb): void
    {
        if (!in_array($version, $versions, true)) {
            throw new InvalidArgumentException(sprintf('No se puede %s una versión inexistente (%s).', $verb, $version));
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, array<string, mixed>> $labels
     * @param array<int, array<string, mixed>> $metadata
     * @param array<int, array<string, mixed>> $outputs
     * @param array<int, array<string, mixed>> $conditions
     */
    private function validatePostMigrationGraph(
        array $graphSnapshot,
        array $nodes,
        array $edges,
        array $labels,
        array $metadata,
        array $outputs,
        array $conditions,
        CompatibilityMode $mode
    ): void {
        $versionMetadata = $this->requireMigrationSnapshotMetadata($graphSnapshot);

        $rawData = new RawGraphData(
            rootNodeId: $graphSnapshot['root_node_id'] ?? null,
            graphCode: $versionMetadata['graph_code'],
            nodes: $nodes,
            edges: $edges,
            labels: $labels,
            metadata: $metadata,
            outputs: $outputs,
            conditions: $conditions,
            graphVersion: $versionMetadata['graph_version'],
            dslVersion: $versionMetadata['dsl_version'],
            defaultLang: $graphSnapshot['default_lang'] ?? null,
            allowedLangs: is_array($graphSnapshot['allowed_langs'] ?? null) ? $graphSnapshot['allowed_langs'] : [],
            schemaVersion: $versionMetadata['schema_version'],
        );

        GraphValidationPipeline::default(
            engineVersion: $versionMetadata['engine_version'],
            compatibilityMode: $mode,
            strict: $mode->isStrict(),
        )->validate($rawData);
    }

    /**
     * @param array<string, mixed> $graphSnapshot
     * @return array{
     *   engine_version: string,
     *   graph_code: string,
     *   graph_version: string,
     *   dsl_version: string,
     *   schema_version: string
     * }
     */
    private function requireMigrationSnapshotMetadata(array $graphSnapshot): array
    {
        $requiredKeys = [
            'engine_version',
            'graph_code',
            'graph_version',
            'dsl_version',
            'schema_version',
        ];

        $values = [];
        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $graphSnapshot)) {
                throw new InvalidArgumentException(sprintf('El snapshot de migración requiere %s.', $key));
            }

            $value = $graphSnapshot[$key];
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('El snapshot de migración requiere %s válido.', $key));
            }

            $values[$key] = $value;
        }

        return $values;
    }
}
