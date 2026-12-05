<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Migration;

use ExecKernel\Domain\Migration\MigrationAction;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use InvalidArgumentException;

final class MigrationCliAdapter
{
    /**
     * Build the CLI adapter with its migration collaborators.
     *
     * @param MigrationPlanParser $parser Parser used to load migration plans from disk.
     * @param MigrationValidator $validator Validator used to check plans and snapshots.
     * @param MigrationApplier $applier Applier that executes migration plans.
     * @param RollbackPlanBuilder $rollbackBuilder Builder for rollback plans.
     */
    public function __construct(
        private readonly MigrationPlanParser $parser = new MigrationPlanParser(),
        private readonly MigrationValidator $validator = new MigrationValidator(),
        private readonly MigrationApplier $applier = new MigrationApplier(),
        private readonly RollbackPlanBuilder $rollbackBuilder = new RollbackPlanBuilder(),
    ) {
    }

    /**
     * Load a migration plan from disk and normalize it for inspection.
     *
     * @param string $planPath Path to the migration plan file.
     * @return array<string, mixed> Normalized plan payload.
     *
     * @throws InvalidArgumentException When the plan cannot be parsed.
     */
    public function inspect(string $planPath): array
    {
        $plan = $this->parser->parseFile($planPath);

        return $this->planToArray($plan);
    }

    /**
     * Validate a migration plan against a graph snapshot.
     *
     * @param string $planPath Path to the migration plan file.
     * @param string $graphPath Path to the graph snapshot file.
     * @param CompatibilityMode $mode Compatibility enforcement mode.
     *
     * @throws InvalidArgumentException When the plan or snapshot is invalid.
     */
    public function validate(string $planPath, string $graphPath, CompatibilityMode $mode): void
    {
        $plan = $this->parser->parseFile($planPath);
        $snapshot = $this->loadSnapshot($graphPath);

        // Validate the actual materialized candidate on a detached copy.
        // The simulation alone cannot acknowledge final snapshot validity.
        $this->applier->apply($plan, $snapshot, $mode);
    }

    /**
     * Apply a migration plan to a graph snapshot and return the updated snapshot.
     *
     * @param string $planPath Path to the migration plan file.
     * @param string $graphPath Path to the graph snapshot file.
     * @param CompatibilityMode $mode Compatibility enforcement mode.
     * @return array<string, mixed> Updated graph snapshot payload.
     *
     * @throws InvalidArgumentException When the plan or snapshot is invalid.
     */
    public function apply(string $planPath, string $graphPath, CompatibilityMode $mode): array
    {
        $plan = $this->parser->parseFile($planPath);
        $snapshot = $this->loadSnapshot($graphPath);

        return $this->applier->apply($plan, $snapshot, $mode);
    }

    /**
     * Build and apply a rollback plan using before/after snapshots.
     *
     * @param string $planPath Path to the migration plan file.
     * @param string $graphBeforePath Path to the snapshot before the migration.
     * @param string $graphAfterPath Path to the snapshot after the migration.
     * @param string $rollbackVersion Version tag to assign to the rollback plan.
     * @param CompatibilityMode $mode Compatibility enforcement mode.
     * @param string|null $author Optional author name for the rollback plan.
     * @param string|null $description Optional description for the rollback plan.
     * @return array<string, mixed> Rollback plan and updated snapshot payload.
     *
     * @throws InvalidArgumentException When the plan or snapshots are invalid.
     */
    public function rollback(
        string $planPath,
        string $graphBeforePath,
        string $graphAfterPath,
        string $rollbackVersion,
        CompatibilityMode $mode,
        ?string $author = null,
        ?string $description = null,
    ): array {
        $plan = $this->parser->parseFile($planPath);
        $graphBefore = $this->loadSnapshot($graphBeforePath);
        $rollbackPlan = $this->rollbackBuilder->build(
            plan: $plan,
            graphSnapshot: $graphBefore,
            rollbackVersion: $rollbackVersion,
            author: $author,
            description: $description,
            mode: $mode,
        );
        $graphAfter = $this->loadSnapshot($graphAfterPath);
        $rolledBackSnapshot = $this->applier->apply($rollbackPlan, $graphAfter, $mode);

        return [
            'rollback_plan' => $this->planToArray($rollbackPlan),
            'graph_snapshot' => $rolledBackSnapshot,
        ];
    }

    /**
     * List migration plan files in the given directory.
     *
     * @param string $directory Directory containing migration plan files.
     * @return array<int, string>
     *
     * @throws InvalidArgumentException When the directory cannot be read.
     */
    public function listPlans(string $directory): array
    {
        if (!is_dir($directory)) {
            throw new InvalidArgumentException(sprintf('Directorio de migraciones no encontrado: %s.', $directory));
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new InvalidArgumentException(sprintf('No se pudo listar el directorio: %s.', $directory));
        }

        $plans = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }

            $lower = strtolower($entry);
            if (str_ends_with($lower, '.json') || str_ends_with($lower, '.yaml') || str_ends_with($lower, '.yml') || str_ends_with($lower,'.femig')) {
                $plans[] = $entry;
            }
        }

        sort($plans, SORT_STRING);

        return $plans;
    }

    /**
     * Build a migration plan by diffing two graph snapshots.
     *
     * @param string $graphBeforePath Path to the snapshot before changes.
     * @param string $graphAfterPath Path to the snapshot after changes.
     * @param string $version Migration version identifier.
     * @param string|null $author Optional author name for the plan.
     * @param string|null $description Optional description for the plan.
     * @return MigrationPlan Generated migration plan.
     *
     * @throws InvalidArgumentException When inputs or snapshots are invalid.
     */
    public function diff(
        string $graphBeforePath,
        string $graphAfterPath,
        string $version,
        ?string $author = null,
        ?string $description = null,
    ): MigrationPlan {
        if (trim($version) === '') {
            throw new InvalidArgumentException('La versión de la migración es obligatoria para generar diff.');
        }

        $graphBefore = $this->loadSnapshot($graphBeforePath);
        $graphAfter = $this->loadSnapshot($graphAfterPath);

        $this->validator->validateSnapshot($graphBefore,CompatibilityMode::LOOSE);
        $this->validator->validateSnapshot($graphAfter,CompatibilityMode::LOOSE);
        if($graphBefore['graph_code']!==$graphAfter['graph_code'])
            throw new InvalidArgumentException('No se puede generar diff entre grafos distintos.');
        $actions = $this->buildDiffActions($graphBefore, $graphAfter);

        $plan=new MigrationPlan(
            version: $version,
            author: $author,
            description: $description,
            actions: $actions,
            sourceSnapshotHash: \ExecKernel\Domain\Migration\MigrationSnapshot::hash($graphBefore),
        );
        $candidate=$this->applier->apply($plan,$graphBefore,CompatibilityMode::LOOSE);
        if(\ExecKernel\Domain\Migration\MigrationSnapshot::content($candidate)!==
            \ExecKernel\Domain\Migration\MigrationSnapshot::content($graphAfter)){
            throw new InvalidArgumentException('El diff no representa todos los cambios; se requiere un plan explícito.');
        }
        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadSnapshot(string $path): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf('Snapshot no encontrado: %s.', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('No se pudo leer el snapshot: %s.', $path));
        }

        try {
            return (new \ExecKernel\SessionStore\SessionStatePersistenceSerializer())->decode($contents);
        }catch(\ExecKernel\Exception\SerializationException){
            throw new InvalidArgumentException('Snapshot JSON inválido o ambiguo.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildDiffActions(array $graphBefore, array $graphAfter): array
    {
        $beforeNodes = $this->indexById($this->extractList($graphBefore, 'nodes'));
        $afterNodes = $this->indexById($this->extractList($graphAfter, 'nodes'));

        $beforeEdges = $this->indexById($this->extractList($graphBefore, 'edges'));
        $afterEdges = $this->indexById($this->extractList($graphAfter, 'edges'));

        $beforeMetadata = $this->extractList($graphBefore, 'metadata');
        $afterMetadata = $this->extractList($graphAfter, 'metadata');
        $beforeLabels = $this->extractList($graphBefore, 'labels');
        $afterLabels = $this->extractList($graphAfter, 'labels');
        $beforeConditions = $this->extractList($graphBefore, 'conditions');
        $afterConditions = $this->extractList($graphAfter, 'conditions');

        $actions = [];

        ksort($beforeNodes);
        ksort($afterNodes);
        ksort($beforeEdges);
        ksort($afterEdges);

        foreach ($afterNodes as $nodeId => $node) {
            if (!array_key_exists($nodeId, $beforeNodes)) {
                $metadataPayload = $this->buildMetadataPayload($afterMetadata, $nodeId);
                $action = [
                    'type' => MigrationAction::ADD_NODE,
                    'nodeId' => $nodeId,
                    'metadata' => $metadataPayload,
                ];
                if (array_key_exists('is_terminal', $node)) {
                    $action['is_terminal'] = (bool) $node['is_terminal'];
                }
                $actions[] = $action;
            }
        }

        foreach ($afterEdges as $edgeId => $edge) {
            if (!array_key_exists($edgeId, $beforeEdges)) {
                $from = $edge['from'] ?? null;
                $to = $edge['to'] ?? null;
                if (!is_int($from) || !is_int($to)) {
                    throw new InvalidArgumentException(sprintf('Edge %d inválido para diff.', $edgeId));
                }
                $action = [
                    'type' => MigrationAction::ADD_EDGE,
                    'edgeId' => $edgeId,
                    'from' => $from,
                    'to' => $to,
                ];
                $labelsPayload = $this->buildLabelsPayload($afterLabels, $edgeId);
                if ($labelsPayload !== []) {
                    $action['labels'] = $labelsPayload;
                }
                $rulesPayload = $this->buildRulesPayload($afterConditions, $edgeId);
                if ($rulesPayload !== []) {
                    $action['rules'] = $rulesPayload;
                }
                $actions[] = $action;
            }
        }

        foreach ($beforeEdges as $edgeId => $edge) {
            if (!array_key_exists($edgeId, $afterEdges)) {
                $actions[] = [
                    'type' => MigrationAction::REMOVE_EDGE,
                    'edgeId' => $edgeId,
                ];
            }
        }

        foreach($afterEdges as $id=>$edge){
            if(!isset($beforeEdges[$id]))continue;
            if($beforeEdges[$id]['from']!==$edge['from'])throw new InvalidArgumentException('Cambio de origen de edge requiere un plan explícito.');
            if($beforeEdges[$id]['to']!==$edge['to'])$actions[]=['type'=>MigrationAction::REMAP_EDGE_TARGET,'edgeId'=>$id,'newTo'=>$edge['to']];
        }

        foreach ($beforeNodes as $nodeId => $node) {
            if (!array_key_exists($nodeId, $afterNodes)) {
                $actions[] = [
                    'type' => MigrationAction::REMOVE_NODE,
                    'nodeId' => $nodeId,
                ];
            }
        }

        foreach($afterNodes as $id=>$node){
            if(!isset($beforeNodes[$id]))continue;
            if(($beforeNodes[$id]['is_terminal']??false)!==($node['is_terminal']??false))
                $actions[]=['type'=>MigrationAction::SET_NODE_TERMINAL,'nodeId'=>$id,'is_terminal'=>$node['is_terminal']??false];
        }

        $metadataByNodeBefore = $this->indexMetadataByNode($beforeMetadata);
        $metadataByNodeAfter = $this->indexMetadataByNode($afterMetadata);

        foreach ($afterNodes as $nodeId => $_node) {
            if (!array_key_exists($nodeId, $beforeNodes)) {
                continue;
            }
            $beforeByLang = $metadataByNodeBefore[$nodeId] ?? [];
            $afterByLang = $metadataByNodeAfter[$nodeId] ?? [];
            if ($beforeByLang === $afterByLang) {
                continue;
            }

            $metadataAction = $this->buildMetadataDiffAction($nodeId, $beforeByLang, $afterByLang, $afterMetadata);
            if ($metadataAction !== null) {
                $actions[] = $metadataAction;
            }
        }

        $labelsByEdgeBefore = $this->indexLabelsByEdge($beforeLabels);
        $labelsByEdgeAfter = $this->indexLabelsByEdge($afterLabels);

        foreach ($afterEdges as $edgeId => $_edge) {
            if (!array_key_exists($edgeId, $beforeEdges)) {
                continue;
            }
            $beforeEdgeLabels = $labelsByEdgeBefore[$edgeId] ?? [];
            $afterEdgeLabels = $labelsByEdgeAfter[$edgeId] ?? [];
            ksort($beforeEdgeLabels);
            ksort($afterEdgeLabels);
            if ($beforeEdgeLabels === $afterEdgeLabels) {
                continue;
            }
            $actions[] = [
                'type' => MigrationAction::UPDATE_EDGE_LABELS,
                'edgeId' => $edgeId,
                'labels' => $this->buildLabelsPayload($afterLabels, $edgeId),
            ];
        }

        $conditionsByEdgeBefore = $this->indexConditionsByEdge($beforeConditions);
        $conditionsByEdgeAfter = $this->indexConditionsByEdge($afterConditions);

        foreach ($afterEdges as $edgeId => $_edge) {
            if (!array_key_exists($edgeId, $beforeEdges)) {
                continue;
            }
            $beforeRules = $conditionsByEdgeBefore[$edgeId] ?? [];
            $afterRules = $conditionsByEdgeAfter[$edgeId] ?? [];

            if ($this->normalizeConditionsForCompare($beforeRules) === $this->normalizeConditionsForCompare($afterRules)) {
                continue;
            }

            $patchAction = $this->buildPatchRuleAction($edgeId, $beforeRules, $afterRules);
            if ($patchAction !== null) {
                $actions[] = $patchAction;
                continue;
            }

            // Cambios complejos (duplicados o múltiples reglas) se dejan como reemplazo completo.
            // Transformaciones más sofisticadas requieren migración manual explícita.
            $actions[] = [
                'type' => MigrationAction::UPDATE_EDGE_RULES,
                'edgeId' => $edgeId,
                'rules' => $this->buildRulesPayload($afterConditions, $edgeId),
            ];
        }

        return $actions;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @return array<string, array<string, string|null>>
     */
    private function buildMetadataPayload(array $metadata, int $nodeId): array
    {
        $titles = [];
        $subtitles = [];
        $descriptions = [];

        foreach ($metadata as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (($entry['node_id'] ?? null) !== $nodeId) {
                continue;
            }
            $lang = $entry['lang'] ?? null;
            if (!is_string($lang) || $lang === '') {
                continue;
            }
            if (array_key_exists('title', $entry)) {
                $titles[$lang] = is_string($entry['title']) ? $entry['title'] : null;
            }
            if (array_key_exists('subtitle', $entry)) {
                $subtitles[$lang] = is_string($entry['subtitle']) ? $entry['subtitle'] : null;
            }
            if (array_key_exists('description', $entry)) {
                $descriptions[$lang] = is_string($entry['description']) ? $entry['description'] : null;
            }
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

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @return array<string, string>
     */
    private function buildLabelsPayload(array $labels, int $edgeId): array
    {
        $payload = [];
        foreach ($labels as $entry) {
            if (!is_array($entry)) {
                continue;
            }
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
            if (!is_array($entry)) {
                continue;
            }
            if (($entry['edge_id'] ?? null) !== $edgeId) {
                continue;
            }
            $rule = $entry['rule'] ?? null;
            if (!is_string($rule) || $rule === '') {
                continue;
            }
            $params = $entry['params'] ?? [];
            if (!is_array($params)) {
                $params = [];
            }
            $payload[] = [
                'rule' => $rule,
                'params' => $params,
            ] + (array_key_exists('version',$entry)?['version'=>$entry['version']]:[]);
        }

        return $payload;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @return array<int, array<string, array<string, string|null>>>
     */
    private function indexMetadataByNode(array $metadata): array
    {
        $indexed = [];
        foreach ($metadata as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $nodeId = $entry['node_id'] ?? null;
            $lang = $entry['lang'] ?? null;
            if (!is_int($nodeId) || !is_string($lang) || $lang === '') {
                continue;
            }
            $indexed[$nodeId][$lang] = [
                'title' => array_key_exists('title', $entry) && is_string($entry['title']) ? $entry['title'] : null,
                'subtitle' => array_key_exists('subtitle', $entry) && is_string($entry['subtitle']) ? $entry['subtitle'] : null,
                'description' => array_key_exists('description', $entry) && is_string($entry['description'])
                    ? $entry['description']
                    : null,
            ];
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @return array<int, array<string, string>>
     */
    private function indexLabelsByEdge(array $labels): array
    {
        $indexed = [];
        foreach ($labels as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $edgeId = $entry['edge_id'] ?? null;
            $lang = $entry['lang'] ?? null;
            $text = $entry['text'] ?? null;
            if (!is_int($edgeId) || !is_string($lang) || $lang === '' || !is_string($text) || $text === '') {
                continue;
            }
            $indexed[$edgeId][$lang] = $text;
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @return array<int, array<int, array{rule: string, params: array<string, mixed>}>>
     */
    private function indexConditionsByEdge(array $conditions): array
    {
        $indexed = [];
        foreach ($conditions as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $edgeId = $entry['edge_id'] ?? null;
            $rule = $entry['rule'] ?? null;
            $params = $entry['params'] ?? null;
            if (!is_int($edgeId) || !is_string($rule) || $rule === '' || !is_array($params)) {
                continue;
            }
            $indexed[$edgeId][] = [
                'rule' => strtolower($rule),
                'params' => $params,
            ] + (array_key_exists('version',$entry)?['version'=>$entry['version']]:[]);
        }

        return $indexed;
    }

    /**
     * @param array<string, array<string, string|null>> $beforeByLang
     * @param array<string, array<string, string|null>> $afterByLang
     * @param array<int, array<string, mixed>> $afterMetadata
     * @return array<string, mixed>|null
     */
    private function buildMetadataDiffAction(
        int $nodeId,
        array $beforeByLang,
        array $afterByLang,
        array $afterMetadata,
    ): ?array {
        $changes = [];
        $requiresFull = false;
        $langs = array_values(array_unique(array_merge(array_keys($beforeByLang), array_keys($afterByLang))));
        foreach ($langs as $lang) {
            $beforeEntry = $beforeByLang[$lang] ?? ['title' => null, 'subtitle' => null, 'description' => null];
            $afterEntry = $afterByLang[$lang] ?? ['title' => null, 'subtitle' => null, 'description' => null];
            if (!array_key_exists($lang, $afterByLang) && array_key_exists($lang, $beforeByLang)) {
                $requiresFull = true;
            }
            foreach (['title', 'subtitle', 'description'] as $field) {
                $beforeValue = $beforeEntry[$field] ?? null;
                $afterValue = $afterEntry[$field] ?? null;
                if ($beforeValue === $afterValue) {
                    continue;
                }
                if ($afterValue === null) {
                    $requiresFull = true;
                    continue;
                }
                $changes[] = [
                    'field' => $field,
                    'lang' => $lang,
                    'value' => $afterValue,
                ];
            }
        }

        if ($requiresFull || count($changes) !== 1) {
            return [
                'type' => MigrationAction::UPDATE_NODE_METADATA,
                'nodeId' => $nodeId,
                'metadata' => $this->buildMetadataPayload($afterMetadata, $nodeId),
            ];
        }

        $change = $changes[0];
        $field = $change['field'];
        if ($field === 'title') {
            $type = MigrationAction::SET_TITLE;
        } elseif ($field === 'subtitle') {
            $type = MigrationAction::SET_SUBTITLE;
        } else {
            $type = MigrationAction::SET_DESCRIPTION;
        }

        return [
            'type' => $type,
            'nodeId' => $nodeId,
            'lang' => $change['lang'],
            'value' => $change['value'],
        ];
    }

    /**
     * @param array<int, array{rule: string, params: array<string, mixed>}> $conditions
     * @return array<int, array{rule: string, params: array<string, mixed>}>
     */
    private function normalizeConditionsForCompare(array $conditions): array
    {
        // Rule sequence is observable; do not sort by a lossy JSON key.
        return $conditions;
    }

    /**
     * @param array<int, array{rule: string, params: array<string, mixed>}> $beforeRules
     * @param array<int, array{rule: string, params: array<string, mixed>}> $afterRules
     * @return array<string, mixed>|null
     */
    private function buildPatchRuleAction(int $edgeId, array $beforeRules, array $afterRules): ?array
    {
        $beforeMap = $this->mapConditionsByRule($beforeRules);
        $afterMap = $this->mapConditionsByRule($afterRules);

        if ($beforeMap === null || $afterMap === null) {
            return null;
        }

        $beforeKeys = array_keys($beforeMap);
        $afterKeys = array_keys($afterMap);
        if ($beforeKeys !== $afterKeys) {
            return null;
        }

        $changed = [];
        foreach ($beforeMap as $rule => $params) {
            if ($params !== $afterMap[$rule]) {
                $changed[$rule] = $afterMap[$rule];
            }
        }

        if (count($changed) !== 1) {
            return null;
        }

        $rule = array_key_first($changed);
        if ($rule === null) {
            return null;
        }

        return [
            'type' => MigrationAction::PATCH_RULE,
            'edgeId' => $edgeId,
            'rule' => [
                'rule' => $rule,
                'params' => $changed[$rule],
            ],
        ];
    }

    /**
     * @param array<int, array{rule: string, params: array<string, mixed>}> $conditions
     * @return array<string, array<string, mixed>>|null
     */
    private function mapConditionsByRule(array $conditions): ?array
    {
        $map = [];
        foreach ($conditions as $condition) {
            $rule = $condition['rule'] ?? null;
            if (!is_string($rule) || $rule === '') {
                return null;
            }
            if (array_key_exists($rule, $map)) {
                return null;
            }
            if(array_key_exists('version',$condition))return null;
            $map[$rule] = $condition['params'] ?? [];
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function planToArray(MigrationPlan $plan): array
    {
        return [
            'version' => $plan->version,
            'author' => $plan->author,
            'description' => $plan->description,
            'actions' => $plan->actions,
            'actions_count' => count($plan->actions),
        ] + ($plan->sourceSnapshotHash===null?[]:['source_snapshot_hash'=>$plan->sourceSnapshotHash]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractList(array $snapshot, string $key): array
    {
        $items = $snapshot[$key] ?? [];

        if (!is_array($items)) {
            throw new InvalidArgumentException(sprintf('Snapshot inválido: %s debe ser una lista.', $key));
        }

        return $items;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function indexById(array $items): array
    {
        $indexed = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = $item['id'] ?? null;
            if (!is_int($id)) {
                continue;
            }
            $indexed[$id] = $item;
        }

        return $indexed;
    }
}
