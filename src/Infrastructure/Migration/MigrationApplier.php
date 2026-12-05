<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use InvalidArgumentException;

final class MigrationApplier
{
    /**
     * Create a migration applier with its validator.
     *
     * @param MigrationValidator $validator Validator to run before applying.
     */
    public function __construct(private readonly MigrationValidator $validator = new MigrationValidator())
    {
    }

    /**
     * Apply a migration plan to a graph snapshot.
     *
     * @param array<string, mixed> $graphSnapshot
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the plan is invalid for the snapshot.
     */
    public function apply(MigrationPlan $plan, array $graphSnapshot, CompatibilityMode $mode): array
    {
        $graphSnapshot=\ExecKernel\Domain\Migration\MigrationSnapshot::detached($graphSnapshot);
        $this->validator->validate($plan, $graphSnapshot, $mode);

        $snapshot = $graphSnapshot;
        $nodes = $this->extractList($snapshot, 'nodes');
        $edges = $this->extractList($snapshot, 'edges');
        $labels = $this->extractList($snapshot, 'labels');
        $metadata = $this->extractList($snapshot, 'metadata');
        $outputs = $this->extractList($snapshot, 'outputs');
        $conditions = $this->extractList($snapshot, 'conditions');
        $flowVersions = $this->extractList($snapshot, 'flow_versions');
        $disabledEdges = $this->extractList($snapshot, 'disabled_edges');

        $nodesById = $this->indexById($nodes);
        $edgesById = $this->indexById($edges);

        foreach ($plan->actions as $action) {
            if (!is_array($action)) {
                throw new InvalidArgumentException('Cada acción de migración debe ser un array.');
            }

            $type = $this->resolveActionType($action);

            switch ($type) {
                case MigrationAction::ADD_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $metadataPayload = $this->requireArray($action, 'metadata');
                    if (array_key_exists($nodeId,$nodesById)) break; // validated exact no-op
                    $node=['id'=>$nodeId];
                    $isTerminal=$this->resolveOptionalBool($action,['is_terminal','isTerminal']);
                    if($isTerminal!==null)$node['is_terminal']=$isTerminal;
                    $nodes[]=$node;$nodesById[$nodeId]=$node;

                    $metadataEntries = $this->normalizeMetadataPayload($metadataPayload, $nodeId);
                    $metadata = $this->upsertMetadataEntries($metadata, $metadataEntries);
                    break;
                case MigrationAction::REMOVE_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    unset($nodesById[$nodeId]);
                    $nodes = $this->filterById($nodes, $nodeId);
                    $metadata = $this->filterByNodeId($metadata, $nodeId);
                    $outputs = $this->filterByNodeId($outputs, $nodeId);
                    $edges = $this->filterEdgesByNode($edges, $nodeId);
                    $edgesById = $this->indexById($edges);
                    $labels = $this->filterByEdgeIds($labels, array_keys($edgesById));
                    $conditions = $this->filterByEdgeIds($conditions, array_keys($edgesById));
                    break;
                case MigrationAction::UPDATE_NODE_METADATA:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $metadataPayload = $this->requireArray($action, 'metadata');
                    $metadata = $this->replaceMetadataForNode($metadata, $nodeId, $metadataPayload);
                    break;
                case MigrationAction::MARK_AS_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $nodes = $this->updateNodeTerminalFlag($nodes, $nodeId, true);
                    $nodesById = $this->indexById($nodes);
                    break;
                case MigrationAction::SET_NODE_TERMINAL:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $isTerminal = $this->requireBool($action, ['is_terminal', 'isTerminal']);
                    $nodes = $this->updateNodeTerminalFlag($nodes, $nodeId, $isTerminal);
                    $nodesById = $this->indexById($nodes);
                    break;
                case MigrationAction::SET_TITLE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['title', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'title', $value);
                    break;
                case MigrationAction::SET_SUBTITLE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['subtitle', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'subtitle', $value);
                    break;
                case MigrationAction::SET_DESCRIPTION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->requireString($action, 'lang');
                    $value = $this->requireString($action, 'value', ['description', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'description', $value);
                    break;
                case MigrationAction::ADD_TRANSLATION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->requireString($action, 'lang');
                    $payload = $this->extractTranslationPayload($action);
                    $metadata = $this->mergeTranslation($metadata, $nodeId, $lang, $payload);
                    break;
                case MigrationAction::REMOVE_TRANSLATION:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->requireString($action, 'lang');
                    $metadata = $this->filterByNodeAndLang($metadata, $nodeId, $lang);
                    break;
                case MigrationAction::RENAME_NODE:
                    $nodeId = $this->requireInt($action, 'nodeId');
                    $lang = $this->resolveLang($action, $snapshot);
                    $title = $this->requireString($action, 'title', ['name', 'value', 'text']);
                    $metadata = $this->setMetadataField($metadata, $nodeId, $lang, 'title', $title);
                    break;
                case MigrationAction::ADD_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $from = $this->requireInt($action, 'from');
                    $to = $this->requireInt($action, 'to');
                    $labelsPayload = $this->resolveOptionalArray($action, 'labels');
                    $rulesPayload = $this->resolveOptionalArray($action, 'rules');

                    if(array_key_exists($edgeId,$edgesById))break; // validated exact no-op
                    $edge=['id'=>$edgeId,'from'=>$from,'to'=>$to];
                    $edges[]=$edge;$edgesById[$edgeId]=$edge;

                    if ($labelsPayload !== null) {
                        $labels = $this->upsertLabelsEntries($labels, $this->normalizeLabelsPayload($labelsPayload, $edgeId));
                    }

                    if ($rulesPayload !== null) {
                        $conditions = $this->upsertConditionsEntries(
                            $conditions,
                            $this->normalizeRulesPayload($rulesPayload, $edgeId, 'rules')
                        );
                    }
                    break;
                case MigrationAction::REMOVE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    unset($edgesById[$edgeId]);
                    $edges = $this->filterById($edges, $edgeId);
                    $labels = $this->filterByEdgeId($labels, $edgeId);
                    $conditions = $this->filterByEdgeId($conditions, $edgeId);
                    $disabledEdges = array_values(array_filter(
                        $disabledEdges,
                        static fn (int $id): bool => $id !== $edgeId
                    ));
                    break;
                case MigrationAction::UPDATE_EDGE_LABELS:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $labelsPayload = $this->requireArray($action, 'labels');
                    $labels = $this->replaceLabelsForEdge($labels, $edgeId, $labelsPayload);
                    break;
                case MigrationAction::UPDATE_EDGE_RULES:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulesPayload = $this->requireArray($action, 'rules');
                    $conditions = $this->replaceConditionsForEdge($conditions, $edgeId, $rulesPayload, 'rules');
                    break;
                case MigrationAction::REMAP_EDGE_TARGET:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $newTo = $this->requireInt($action, 'newTo');
                    if (array_key_exists($edgeId, $edgesById)) {
                        $edgesById[$edgeId]['to'] = $newTo;
                        $edges = $this->replaceEdgeTarget($edges, $edgeId, $newTo);
                    }
                    break;
                case MigrationAction::DISABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    if (!in_array($edgeId, $disabledEdges, true)) {
                        $disabledEdges[] = $edgeId;
                    }
                    break;
                case MigrationAction::ENABLE_EDGE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $disabledEdges = array_values(array_filter(
                        $disabledEdges,
                        static fn (int $id): bool => $id !== $edgeId
                    ));
                    break;
                case MigrationAction::ADD_RULE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulePayload = $this->requireArray($action, 'rule');
                    $conditions = $this->upsertConditionsEntries(
                        $conditions,
                        [$this->normalizeRulePayload($rulePayload, $edgeId, 'rule')]
                    );
                    break;
                case MigrationAction::REMOVE_RULE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulePayload = $this->requireArray($action, 'rule');
                    $conditions = $this->removeCondition($conditions, $edgeId, $rulePayload);
                    break;
                case MigrationAction::PATCH_RULE:
                    $edgeId = $this->requireInt($action, 'edgeId');
                    $rulePayload = $this->requireArray($action, 'rule');
                    $conditions = $this->patchCondition($conditions, $edgeId, $rulePayload);
                    break;
                case MigrationAction::CREATE_FLOW_VERSION:
                    $flowVersion = $this->requireFlowVersion($action);
                    if (!in_array($flowVersion, $flowVersions, true)) {
                        $flowVersions[] = $flowVersion;
                    }
                    break;
                case MigrationAction::DEPRECATE_FLOW_VERSION:
                    $flowVersion = $this->requireFlowVersion($action);
                    $flowVersions = array_values(array_filter(
                        $flowVersions,
                        static fn (string $entry): bool => $entry !== $flowVersion
                    ));
                    if (($snapshot['default_flow_version'] ?? null) === $flowVersion) {
                        $snapshot['default_flow_version'] = null;
                    }
                    break;
                case MigrationAction::SET_DEFAULT_FLOW_VERSION:
                    $flowVersion = $this->requireFlowVersion($action);
                    $snapshot['default_flow_version'] = $flowVersion;
                    if (!in_array($flowVersion, $flowVersions, true)) {
                        $flowVersions[] = $flowVersion;
                    }
                    break;
            }
        }

        $snapshot['nodes'] = $nodes;
        $snapshot['edges'] = $edges;
        $snapshot['labels'] = $labels;
        $snapshot['metadata'] = $metadata;
        $snapshot['outputs'] = $outputs;
        $snapshot['conditions'] = $conditions;
        $snapshot['flow_versions'] = $flowVersions;
        if ($disabledEdges !== []) {
            $snapshot['disabled_edges'] = $disabledEdges;
        } elseif (array_key_exists('disabled_edges', $snapshot)) {
            unset($snapshot['disabled_edges']);
        }

        $applied = $snapshot['applied_migrations'] ?? [];
        if (!is_array($applied)) {
            $applied = [];
        }
        if (!in_array($plan->version, $applied, true)) {
            $applied[] = $plan->version;
        }
        $snapshot['applied_migrations'] = $applied;

        $this->validator->validateSnapshot($snapshot, $mode);

        return $snapshot;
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
    private function resolveOptionalBool(array $action, array $keys): ?bool
    {
        foreach($keys as $key)if(array_key_exists($key,$action))return $this->requireBool($action,$keys);
        return null;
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
     * @param array<string, mixed> $snapshot
     */
    private function resolveLang(array $action, array $snapshot): string
    {
        if (array_key_exists('lang', $action)) {
            return $this->requireString($action, 'lang');
        }

        $defaultLang = $snapshot['default_lang'] ?? null;
        if (is_string($defaultLang) && $defaultLang !== '') {
            return $defaultLang;
        }

        throw new InvalidArgumentException('La acción requiere lang válido.');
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
     * @param array<int, array<string, mixed>> $items
     * @param int[] $edgeIds
     * @return array<int, array<string, mixed>>
     */
    private function filterByEdgeIds(array $items, array $edgeIds): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => in_array($item['edge_id'] ?? null, $edgeIds, true)
        ));
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     * @return array<int, array<string, mixed>>
     */
    private function filterEdgesByNode(array $edges, int $nodeId): array
    {
        return array_values(array_filter(
            $edges,
            static fn (array $edge): bool => ($edge['from'] ?? null) !== $nodeId && ($edge['to'] ?? null) !== $nodeId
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
     * @return array<int, array<string, mixed>>
     */
    private function replaceMetadataForNode(array $metadata, int $nodeId, array $payload): array
    {
        $metadata = $this->filterByNodeId($metadata, $nodeId);

        return $this->upsertMetadataEntries($metadata, $this->normalizeMetadataPayload($payload, $nodeId));
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function upsertMetadataEntries(array $metadata, array $entries): array
    {
        foreach ($entries as $entry) {
            $nodeId = $entry['node_id'] ?? null;
            $lang = $entry['lang'] ?? null;
            if (!is_int($nodeId) || !is_string($lang)) {
                continue;
            }
            $metadata = $this->setMetadataEntry($metadata, $nodeId, $lang, $entry);
        }

        return $metadata;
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
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function updateNodeTerminalFlag(array $nodes, int $nodeId, bool $isTerminal): array
    {
        foreach ($nodes as $index => $node) {
            if (($node['id'] ?? null) === $nodeId) {
                $node['is_terminal'] = $isTerminal;
                $nodes[$index] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function replaceLabelsForEdge(array $labels, int $edgeId, array $payload): array
    {
        $labels = $this->filterByEdgeId($labels, $edgeId);

        return $this->upsertLabelsEntries($labels, $this->normalizeLabelsPayload($payload, $edgeId));
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function upsertLabelsEntries(array $labels, array $entries): array
    {
        foreach ($entries as $entry) {
            $edgeId = $entry['edge_id'] ?? null;
            $lang = $entry['lang'] ?? null;
            if (!is_int($edgeId) || !is_string($lang)) {
                continue;
            }
            $labels = $this->setLabelEntry($labels, $edgeId, $lang, $entry);
        }

        return $labels;
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    private function setLabelEntry(array $labels, int $edgeId, string $lang, array $entry): array
    {
        foreach ($labels as $index => $existing) {
            if (($existing['edge_id'] ?? null) === $edgeId && ($existing['lang'] ?? null) === $lang) {
                $labels[$index] = array_merge($existing, $entry);
                return $labels;
            }
        }

        $labels[] = $entry;

        return $labels;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<string, mixed> $rulesPayload
     * @return array<int, array<string, mixed>>
     */
    private function replaceConditionsForEdge(array $conditions, int $edgeId, array $rulesPayload, string $contextKey): array
    {
        $conditions = $this->filterByEdgeId($conditions, $edgeId);

        return $this->upsertConditionsEntries($conditions, $this->normalizeRulesPayload($rulesPayload, $edgeId, $contextKey));
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function upsertConditionsEntries(array $conditions, array $entries): array
    {
        foreach ($entries as $entry) {
            $edgeId = $entry['edge_id'] ?? null;
            $rule = $entry['rule'] ?? null;
            $params = $entry['params'] ?? null;
            if (!is_int($edgeId) || !is_string($rule) || !is_array($params)) {
                continue;
            }
            if (!MigrationActionContract::conditionExists($conditions,$entry)) {
                $conditions[] = $entry;
            }
        }

        return $conditions;
    }


    /**
     * @param array<string, mixed> $metadataPayload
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
}
