<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer;

use ExecKernel\Domain\Engine\PluginRegistry;

use DateTimeImmutable;
use DateTimeZone;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ImporterBrokenEdgeReferenceException;
use ExecKernel\Exception\ImporterInvalidTerminalOutputException;
use ExecKernel\Exception\ImporterMalformedSchemaException;
use ExecKernel\Exception\ImporterMissingNodeIdException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Exception\TimeDslException;
use ExecKernel\Infrastructure\Importer\Factory\EdgeFactory;
use ExecKernel\Infrastructure\Importer\Factory\LabelFactory;
use ExecKernel\Infrastructure\Importer\Factory\MetadataFactory;
use ExecKernel\Infrastructure\Importer\Factory\NodeFactory;
use ExecKernel\Infrastructure\Importer\Factory\RuleFactory;
use ExecKernel\Infrastructure\Importer\Factory\TerminalOutputFactory;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslParser;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Webhooks\WebhookConfig;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\GraphValidationResult;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

final class SchemaImporter
{
    private const DEPRECATION_WARNING_CODE = 'EK-WARN-033';

    private readonly DateTimeZone $timezone;

    private readonly ?DateTimeImmutable $clock;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $warnings = [];

    private readonly CompatibilityMatrix $compatibilityMatrix;

    public function __construct(
        private readonly NodeFactory $nodeFactory = new NodeFactory(),
        private readonly EdgeFactory $edgeFactory = new EdgeFactory(),
        private readonly MetadataFactory $metadataFactory = new MetadataFactory(),
        private readonly LabelFactory $labelFactory = new LabelFactory(),
        private readonly RuleFactory $ruleFactory = new RuleFactory(),
        private readonly TerminalOutputFactory $terminalOutputFactory = new TerminalOutputFactory(),
        private readonly TimeDslParser $timeDslParser = new TimeDslParser(),
        ?DateTimeImmutable $clock = null,
        private readonly string $timezoneId = 'UTC',
        private readonly bool $strict = false,
        /**
         * @var string[]|null
         */
        private readonly ?array $allowedCustomHandlers = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        ?CompatibilityMatrixLoaderInterface $compatibilityMatrixLoader = null,
        ?CompatibilityMatrix $compatibilityMatrix = null,
        private readonly ?PluginRegistry $pluginRegistry = null,
    ) {
        $this->timezone = new DateTimeZone($this->timezoneId);
        $this->clock = $clock?->setTimezone($this->timezone);
        $loader = $compatibilityMatrixLoader ?? new CompatibilityMatrixLoader();
        $this->compatibilityMatrix = $compatibilityMatrix ?? new CompatibilityMatrix($loader);
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function importJson(array $schema): Graph
    {
        $this->warnings = [];
        if (!array_key_exists('graph',$schema)) {
            return $this->importFlatJson($schema);
        }
        foreach (['graph_code','graphCode','graph_id','graphId','root_node_id','rootNodeId',
            'labels','metadata','outputs','conditions','metadatas'] as $field) {
            if (array_key_exists($field,$schema)) {
                throw new ImporterMalformedSchemaException(['reason'=>'mixed_schema_representations','field'=>$field]);
            }
        }
        $strict = ArrayGraphLoader::resolveStrictValidation($schema, $this->strict);
        $normalized = $this->normalizeJsonSchema($schema, $strict);

        return $this->buildGraph($normalized, 'schema_import', $strict);
    }

    private function importFlatJson(array $schema): Graph
    {
        $payload=JsonGraphLoader::normalizePayload($schema);
        $strict = ArrayGraphLoader::resolveStrictValidation($payload, $this->strict);
        $payload['strict_validation'] = $strict;
        unset($payload['strict']);
        $loader=new ArrayGraphLoader(payload:$payload,pluginRegistry:$this->pluginRegistry,
            allowedCustomHandlers:$this->allowedCustomHandlers,engineVersion:$this->engineVersion,
            compatibilityMode:$this->compatibilityMode);
        $graph=$loader->load('');
        $this->assertStrictVersions($graph->graphVersion,$graph->dslVersion,$graph->schemaVersion,$graph->graphCode,'schema_import');
        $this->warnDeprecatedModelVersion($graph->dslVersion,$graph->graphCode,'schema_import');
        $this->warnDeprecatedSchemaVersion($graph->schemaVersion,$graph->graphCode,'schema_import');
        if (($result=$loader->validationResult())!==null) {
            $this->mergeGraphValidationWarnings($result,$graph->graphCode,'schema_import');
        }
        return $graph;
    }

    public function importDsl(string $code): Graph
    {
        $this->warnings = [];
        $payload = (new FlowDslParser($this->timeDslParser, $this->clock, $this->ruleFactory))->parse($code);
        $graphCode = $payload['graph_code'];
        $graphVersion = $payload['graph_version'];
        $dslVersion = $payload['dsl_version'];
        $schemaVersion = $payload['schema_version'];
        $this->assertStrictVersions($graphVersion, $dslVersion, $schemaVersion, $graphCode, 'dsl_import');
        $this->warnDeprecatedVersionTags($payload['version_tags'], $graphVersion, $graphCode, 'dsl_import');
        $this->warnDeprecatedModelVersion($dslVersion, $graphCode, 'dsl_import');
        $this->warnDeprecatedSchemaVersion($schemaVersion, $graphCode, 'dsl_import');

        $payload['strict_validation'] = $this->strict;
        $loader = new ArrayGraphLoader(
            payload: $payload,
            pluginRegistry: $this->pluginRegistry,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        );
        $graph = $loader->load($graphCode);
        if (($result = $loader->validationResult()) !== null) {
            $this->mergeGraphValidationWarnings($result, $graphCode, 'dsl_import');
        }
        return $graph;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param array<string, mixed> $normalized
     */
    private function buildGraph(array $normalized, string $source, bool $strict): Graph
    {
        $graphCode = $normalized['graph_code'] ?? null;
        $graphId = $normalized['graph_id'] ?? null;
        if (!is_string($graphCode) || $graphCode === '') {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
            ]);
        }

        if ($graphId !== null && !is_int($graphId)) {
            throw new ImporterMalformedSchemaException(['field'=>'graph_id']);
        }

        $nodes = $normalized['nodes'] ?? null;
        $edges = $normalized['edges'] ?? null;
        $metadata = $normalized['metadata'] ?? null;
        $outputs = $normalized['outputs'] ?? null;
        $defaultLang = $normalized['default_lang'] ?? null;
        $allowedLangs = $normalized['allowed_langs'] ?? [];
        $graphVersion = $normalized['graph_version'] ?? null;
        $dslVersion = $normalized['dsl_version'] ?? null;
        $schemaVersion = $normalized['schema_version'] ?? null;
        $startNode = $normalized['start_node'] ?? null;
        $versionTags = $normalized['version_tags'] ?? [];

        if (!is_array($nodes) || !is_array($edges) || !is_array($metadata) || !is_array($outputs)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
            ]);
        }

        if ($defaultLang !== null && !is_string($defaultLang)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'default_lang' => $defaultLang,
            ]);
        }

        if (!is_array($allowedLangs)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'allowed_langs' => $allowedLangs,
            ]);
        }

        if ($graphVersion !== null && !is_string($graphVersion)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'graph_version' => $graphVersion,
            ]);
        }

        if ($dslVersion !== null && !is_string($dslVersion)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'dsl_version' => $dslVersion,
            ]);
        }

        if ($schemaVersion !== null && !is_string($schemaVersion)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'schema_version' => $schemaVersion,
            ]);
        }

        if ($schemaVersion !== null && $this->parseModelVersion($schemaVersion) === null) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'schema_version' => $schemaVersion,
            ]);
        }

        $this->assertStrictVersions($graphVersion, $dslVersion, $schemaVersion, $graphCode, $source);

        if ($startNode !== null && !is_int($startNode)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'start_node' => $startNode,
            ]);
        }

        if (!is_array($versionTags)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
                'version_tags' => $versionTags,
            ]);
        }

        $this->warnDeprecatedVersionTags($versionTags, $graphVersion, $graphCode, $source);
        $this->warnDeprecatedModelVersion($dslVersion, $graphCode, $source);
        $this->warnDeprecatedSchemaVersion($schemaVersion, $graphCode, $source);

        $this->rejectTodayPlaceholders($edges);

        $nodeObjects = [];
        $nodeIds = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                throw new ImporterMalformedSchemaException([
                    'node' => $node,
                ]);
            }
            $nodeObject = $this->nodeFactory->create($node);
            if (array_key_exists($nodeObject->id, $nodeIds)) {
                throw new ImporterMissingNodeIdException([
                    'node_id' => $nodeObject->id,
                ]);
            }
            $nodeIds[$nodeObject->id] = true;
            $nodeObjects[] = $nodeObject;
        }

        if (!is_int($startNode) || !array_key_exists($startNode, $nodeIds)) {
            throw new \ExecKernel\Exception\MissingRootException();
        }

        [$edgeConditions, $rawLabels, $rawConditions] = $this->collectEdgeConditions($edges);

        $rawData = new RawGraphData(
            rootNodeId: $startNode,
            graphCode: $graphCode,
            nodes: $nodes,
            edges: $edges,
            labels: $rawLabels,
            metadata: $metadata,
            outputs: $outputs,
            conditions: $rawConditions,
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            defaultLang: $defaultLang,
            allowedLangs: $allowedLangs,
            schemaVersion: $schemaVersion,
        );

        $validationResult = GraphValidationPipeline::default(
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
            strict: $strict,
            validators: $this->pluginRegistry?->instantiateValidators() ?? [],
            terminalOutputRegistry: $this->pluginRegistry?->terminalOutputRegistry(),
            allowedCustomHandlers: $this->allowedCustomHandlers,
            pluginRuleTypes: $this->pluginRegistry?->ruleTypes() ?? [],
        )->validate($rawData);

        $this->mergeGraphValidationWarnings($validationResult, $graphCode, $source);

        $edgesFrom = [];
        $edgeIds = [];
        $labelsByEdge = [];
        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            $edgeId = $edge['id'] ?? null;
            if (!is_int($edgeId)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            if (array_key_exists($edgeId, $edgeIds)) {
                throw new ImporterMalformedSchemaException([
                    'edge_id' => $edgeId,
                ]);
            }
            $edgeIds[$edgeId] = true;
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_int($from) || !is_int($to)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            if (!array_key_exists($from, $nodeIds) || !array_key_exists($to, $nodeIds)) {
                throw new ImporterBrokenEdgeReferenceException([
                    'edge' => $edge,
                ]);
            }

            $labels = $this->buildLabelsForEdge($edge);
            $labelsByEdge[$edgeId] = $labels;
            $conditions = $edgeConditions[$edgeId] ?? $this->buildRulesForEdge($edge);
            $edgeObject = $this->edgeFactory->create($edge, $labels, $conditions);
            $edgesFrom[$from][] = $edgeObject;
        }

        $terminalNodes = [];
        foreach ($nodeObjects as $nodeObject) {
            $terminalNodes[$nodeObject->id] = $nodeObject->isTerminal;
        }

        $metadataByNode = [];
        $metadataId = 1;
        foreach ($metadata as $entry) {
            if (!is_array($entry)) {
                throw new ImporterMalformedSchemaException([
                    'metadata' => $entry,
                ]);
            }
            if (!array_key_exists('id', $entry)) {
                $entry['id'] = $metadataId++;
            }
            $metadataObject = $this->metadataFactory->create($entry);
            $metadataByNode[$metadataObject->nodeId][$metadataObject->lang] = $metadataObject;
        }

        $outputsByNode = [];
        foreach ($outputs as $entry) {
            if (!is_array($entry)) {
                throw new ImporterMalformedSchemaException([
                    'output' => $entry,
                ]);
            }
            $nodeId = $entry['node_id'] ?? null;
            if (!is_int($nodeId)) {
                throw new ImporterInvalidTerminalOutputException([
                    'output' => $entry,
                ]);
            }
            if (!array_key_exists($nodeId, $nodeIds)) {
                throw new ImporterInvalidTerminalOutputException([
                    'output' => $entry,
                ]);
            }
            if (!($terminalNodes[$nodeId] ?? false)) {
                throw new ImporterInvalidTerminalOutputException([
                    'output' => $entry,
                ]);
            }
            $outputsByNode[$nodeId][] = $this->terminalOutputFactory->create($entry);
        }

        $conditionsPayload = [];
        foreach ($edgeConditions as $edgeId => $conditions) {
            foreach ($conditions as $condition) {
                if ($condition instanceof Condition) {
                    $conditionsPayload[$edgeId][] = $condition;
                    continue;
                }

                if (!is_array($condition)) {
                    continue;
                }

                $conditionsPayload[$edgeId][] = Condition::fromArray($condition);
            }
        }

        return new Graph(
            rootNodeId: $startNode,
            graphCode: $graphCode,
            graphId: $graphId,
            nodesById: $nodeObjects,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: $conditionsPayload,
            defaultLang: $defaultLang,
            allowedLangs: $allowedLangs,
            graphWebhooks: $this->normalizeWebhooks($normalized['webhooks']??[]),
            webhooksByNode: $this->nestedWebhooks($nodes),
            webhooksByEdge: $this->nestedWebhooks($edges),
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            schemaVersion: $schemaVersion,
        );
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    /** Alias groups are compared exactly; null is not an absent alias. */
    private function aliasValue(array $source,array $keys,mixed $default=null): mixed
    {
        $seen=false;$value=$default;
        foreach ($keys as $key) {
            if (!array_key_exists($key,$source)) continue;
            if ($seen && $source[$key]!==$value) {
                throw new ImporterMalformedSchemaException(['reason'=>'conflicting_aliases','field'=>$keys[0]]);
            }
            $seen=true;$value=$source[$key];
        }
        return $value;
    }

    private function crossAlias(array $outer,array $inner,array $keys): mixed
    {
        $value=$this->aliasValue($outer,$keys);
        $other=$this->aliasValue($inner,$keys);
        if (array_intersect($keys,array_keys($outer))!==[] && array_intersect($keys,array_keys($inner))!==[]
            && $value!==$other) {
            throw new ImporterMalformedSchemaException(['reason'=>'conflicting_aliases','field'=>$keys[0]]);
        }
        return array_intersect($keys,array_keys($outer))!==[]?$value:$other;
    }

    private function normalizeWebhooks(mixed $hooks): array
    {
        if (!is_array($hooks)||!array_is_list($hooks)) {
            throw new ImporterMalformedSchemaException(['field'=>'webhooks']);
        }
        $out=[];
        foreach ($hooks as $hook) {
            if (!is_array($hook)) throw new ImporterMalformedSchemaException(['field'=>'webhooks']);
            $out[]=WebhookConfig::fromArray($hook)->toArray();
        }
        return $out;
    }

    private function nestedWebhooks(array $rows): array
    {
        $out=[];
        foreach ($rows as $row) {
            if (array_key_exists('webhooks',$row)) $out[$row['id']]=$this->normalizeWebhooks($row['webhooks']);
        }
        return $out;
    }

    private function normalizeJsonSchema(array $schema, bool $strict): array
    {
        $graph = $schema['graph'] ?? null;
        if (!is_array($graph)) {
            throw new ImporterMalformedSchemaException([
                'graph' => $graph,
            ]);
        }

        $graphCode = $graph['code'] ?? null;
        if (!is_string($graphCode) || $graphCode === '') {
            throw new ImporterMalformedSchemaException([
                'graph' => $graph,
            ]);
        }

        if (array_key_exists('status', $graph)) {
            $this->recordDeprecationWarning(
                'Campo deprecado detectado en schema JSON.',
                [
                    'source' => 'schema_import',
                    'field' => 'graph.status',
                    'replacement' => 'graph.tags',
                    'graph_code' => $graphCode,
                    'value' => $graph['status'],
                ],
                'Usa graph.tags o graph.versionTags para declarar estados del grafo.',
            );
        }

        $nodes = $schema['nodes'] ?? null;
        $edges = $schema['edges'] ?? [];
        $terminals = $schema['terminals'] ?? [];

        if (!is_array($nodes) || !is_array($edges) || !is_array($terminals)) {
            throw new ImporterMalformedSchemaException([
                'graph_code' => $graphCode,
            ]);
        }

        $defaultLang = $this->aliasValue($graph,['defaultLang','default_lang']);
        $allowedLangs = $this->aliasValue($graph,['allowedLangs','allowed_langs'],[]);
        $graphVersion = $this->aliasValue($graph,['version','graph_version','graphVersion']);
        $schemaVersion = $this->crossAlias($schema,$graph,['schema_version','schemaVersion']);
        if (array_key_exists('start_node', $graph)) {
            throw new ImporterMalformedSchemaException(['reason' => 'schema_root_requires_startNode']);
        }
        $startNode = $graph['startNode'] ?? null;
        $dslVersion = $this->crossAlias($schema,$graph,['dsl_version','dslVersion']);
        $versionTags = $this->aliasValue($graph,['tags','versionTags','version_tags','status']);
        $graphId=$this->aliasValue($graph,['id','graph_id','graphId']);
        if ($graphId!==null && !is_int($graphId)) throw new ImporterMalformedSchemaException(['field'=>'graph.id']);

        if ($defaultLang !== null && !is_string($defaultLang)) {
            throw new ImporterMalformedSchemaException([
                'default_lang' => $defaultLang,
            ]);
        }

        if (!is_array($allowedLangs)) {
            throw new ImporterMalformedSchemaException([
                'allowed_langs' => $allowedLangs,
            ]);
        }

        if ($graphVersion !== null && !is_string($graphVersion)) {
            throw new ImporterMalformedSchemaException([
                'graph_version' => $graphVersion,
            ]);
        }

        if ($dslVersion !== null && !is_string($dslVersion)) {
            throw new ImporterMalformedSchemaException([
                'dsl_version' => $dslVersion,
            ]);
        }

        if ($schemaVersion !== null && !is_string($schemaVersion)) {
            throw new ImporterMalformedSchemaException([
                'schema_version' => $schemaVersion,
            ]);
        }

        if ($startNode !== null && !is_int($startNode)) {
            throw new ImporterMalformedSchemaException([
                'start_node' => $startNode,
            ]);
        }

        $normalizedTags = $this->normalizeVersionTags($versionTags, $strict);

        $terminalNodes = $this->normalizeTerminalNodes($terminals);

        $normalizedNodes = [];
        $normalizedMetadata = [];
        $metadataId = 1;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                throw new ImporterMalformedSchemaException([
                    'node' => $node,
                ]);
            }
            $nodeId = $node['id'] ?? null;
            if (!is_int($nodeId)) {
                throw new ImporterMissingNodeIdException([
                    'node' => $node,
                ]);
            }
            $type = array_key_exists('type', $node) ? $node['type'] : null;
            if (array_key_exists('type', $node) && !in_array($type, ['decision', 'terminal'], true)) {
                throw new ImporterMalformedSchemaException(['node_id' => $nodeId, 'reason' => 'unknown_node_type']);
            }
            if ($type === 'decision' && array_key_exists($nodeId, $terminalNodes)) {
                throw new ImporterMalformedSchemaException(['node_id' => $nodeId, 'reason' => 'contradictory_node_type']);
            }

            $isTerminal = $type === 'terminal' || array_key_exists($nodeId, $terminalNodes);
            foreach (['is_terminal','isTerminal'] as $field) {
                if (array_key_exists($field,$node) && $node[$field]!==$isTerminal) {
                    throw new ImporterMalformedSchemaException(['reason'=>'conflicting_node_type','node_id'=>$nodeId]);
                }
            }
            $normalizedNodes[] = [
                'id' => $nodeId,
                'is_terminal' => $isTerminal,
            ];

            if (array_key_exists('webhooks',$node)) {
                $normalizedNodes[array_key_last($normalizedNodes)]['webhooks']=$node['webhooks'];
            }
            $metadataBlock = $node['metadata'] ?? [];
            if (!is_array($metadataBlock)) {
                throw new ImporterMalformedSchemaException([
                    'node' => $node,
                ]);
            }

            $entries = $this->normalizeMetadataBlock($nodeId, $metadataBlock, $metadataId);
            $normalizedMetadata = array_merge($normalizedMetadata, $entries);
            $metadataId += count($entries);
        }

        $normalizedEdges = [];
        $edgeIds = [];
        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            $edgeId = $edge['id'] ?? null;
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            if (!is_int($edgeId) || !is_int($from) || !is_int($to)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            if (array_key_exists($edgeId, $edgeIds)) {
                throw new ImporterMalformedSchemaException([
                    'edge_id' => $edgeId,
                ]);
            }
            $edgeIds[$edgeId] = true;
            $labels = $edge['labels'] ?? [];
            $rules = $edge['rules'] ?? [];
            if (!is_array($labels) || !is_array($rules)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }

            $normalizedRules = $this->normalizeEdgeRules($edge, $rules);

            $normalizedEdges[] = [
                'id' => $edgeId,
                'from' => $from,
                'to' => $to,
                'labels' => $labels,
                'rules' => $normalizedRules,
            ];
            if (array_key_exists('webhooks',$edge)) {
                $normalizedEdges[array_key_last($normalizedEdges)]['webhooks']=$edge['webhooks'];
            }
        }

        $normalizedOutputs = [];
        foreach ($terminals as $terminal) {
            if (!is_array($terminal)) {
                throw new ImporterMalformedSchemaException([
                    'terminal' => $terminal,
                ]);
            }
            $nodeId = $terminal['nodeId'] ?? null;
            if (!is_int($nodeId)) {
                throw new ImporterInvalidTerminalOutputException([
                    'output' => $terminal,
                ]);
            }
            $normalizedOutputs[] = [
                'node_id' => $nodeId,
                'type' => $terminal['type'] ?? null,
                'url' => $terminal['url'] ?? null,
                'label' => $terminal['label'] ?? null,
                'open_behavior' => $this->aliasValue($terminal,['openBehavior','open_behavior']),
                'lang' => $terminal['lang'] ?? null,
                'content' => $terminal['content'] ?? null,
            ];
        }

        return [
            'graph_code' => $graphCode,
            'graph_id' => $graphId,
            'webhooks' => $this->crossAlias($schema,$graph,['webhooks'])??[],
            'graph_version' => $graphVersion,
            'start_node' => $startNode,
            'dsl_version' => $dslVersion,
            'schema_version' => $schemaVersion,
            'version_tags' => $normalizedTags,
            'nodes' => $normalizedNodes,
            'edges' => $normalizedEdges,
            'metadata' => $normalizedMetadata,
            'outputs' => $normalizedOutputs,
            'default_lang' => $defaultLang,
            'allowed_langs' => $allowedLangs,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $terminals
     * @return array<int, array<string, mixed>>
     */
    private function normalizeTerminalNodes(array $terminals): array
    {
        $indexed = [];
        foreach ($terminals as $terminal) {
            if (!is_array($terminal)) {
                throw new ImporterMalformedSchemaException([
                    'terminal' => $terminal,
                ]);
            }
            $nodeId = $terminal['nodeId'] ?? null;
            if (!is_int($nodeId)) {
                throw new ImporterInvalidTerminalOutputException([
                    'terminal' => $terminal,
                ]);
            }
            $indexed[$nodeId] = $terminal;
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed> $edge
     * @return array<string, mixed>
     */
    private function buildLabelsForEdge(array $edge): array
    {
        $labels = $edge['labels'] ?? [];
        if (!is_array($labels)) {
            throw new ImporterMalformedSchemaException([
                'edge' => $edge,
            ]);
        }

        $labelsByLang = [];
        foreach ($labels as $label) {
            if (!is_array($label)) {
                throw new ImporterMalformedSchemaException([
                    'label' => $label,
                ]);
            }
            $label['edge_id'] = $edge['id'] ?? null;
            $labelObject = $this->labelFactory->create($label);
            $labelsByLang[$labelObject->lang] = $labelObject;
        }

        return $labelsByLang;
    }

    /**
     * @param array<string, mixed> $edge
     * @return array<int, mixed>
     */
    private function buildRulesForEdge(array $edge): array
    {
        $rules = $edge['rules'] ?? [];
        if (!is_array($rules)) {
            throw new ImporterMalformedSchemaException([
                'edge' => $edge,
            ]);
        }

        $conditions = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                throw new ImporterMalformedSchemaException([
                    'rule' => $rule,
                ]);
            }
            $conditions[] = $this->ruleFactory->create($rule);
        }

        return $conditions;
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     * @return array{0: array<int, array<int, \ExecKernel\Domain\Graph\Condition>>, 1: array<int, array<string, mixed>>, 2: array<int, array<string, mixed>>}
     */
    private function collectEdgeConditions(array $edges): array
    {
        $edgeConditions = [];
        $rawLabels = [];
        $rawConditions = [];

        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }
            $edgeId = $edge['id'] ?? null;
            if (!is_int($edgeId)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }

            $labels = $edge['labels'] ?? [];
            if (!is_array($labels)) {
                throw new ImporterMalformedSchemaException([
                    'edge' => $edge,
                ]);
            }

            foreach ($labels as $label) {
                if (!is_array($label)) {
                    throw new ImporterMalformedSchemaException([
                        'label' => $label,
                    ]);
                }
                foreach (['edge_id','edgeId'] as $field) {
                    if (array_key_exists($field,$label) && $label[$field]!==$edgeId) {
                        throw new ImporterMalformedSchemaException(['reason'=>'conflicting_label_identity','edge_id'=>$edgeId]);
                    }
                }
                $label['edge_id'] = $edgeId;
                $rawLabels[] = $label;
            }

            $conditions = $this->buildRulesForEdge($edge);
            $edgeConditions[$edgeId] = $conditions;

            foreach ($conditions as $condition) {
                $conditionData = $condition->toArray();
                $conditionData['edge_id'] = $edgeId;
                $rawConditions[] = $conditionData;
            }
        }

        return [$edgeConditions, $rawLabels, $rawConditions];
    }

    /**
     * @param array<string, mixed> $edge
     * @param array<int, array<string, mixed>> $rules
     * @return array<int, array<string, mixed>>
     */
    private function normalizeEdgeRules(array $edge, array $rules): array
    {
        $normalized = $rules;
        $normalized = array_merge(
            $normalized,
            $this->normalizeRuleBlock($this->aliasValue($edge,['time_rules','timeRules','time']), 'time_window'),
        );
        $normalized = array_merge(
            $normalized,
            $this->normalizeRuleBlock($this->aliasValue($edge,['authz','authz_rules','authzRules','authzPolicies']), 'authz_policy'),
        );

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeRuleBlock(mixed $ruleBlock, string $defaultType): array
    {
        if ($ruleBlock === null) {
            return [];
        }

        if (!is_array($ruleBlock)) {
            throw new ImporterMalformedSchemaException(['field'=>'rules']);
        }

        $rules = $ruleBlock;
        if ($rules !== [] && !array_is_list($rules)) {
            $rules = [$rules];
        }

        $normalized = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                throw new ImporterMalformedSchemaException(['field'=>'rule']);
            }
            if (!array_key_exists('type', $rule) && !array_key_exists('rule', $rule)) {
                $rule['type'] = $defaultType;
            }
            $normalized[] = $rule;
        }

        return $normalized;
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     */
    private function rejectTodayPlaceholders(array $edges): void
    {
        foreach ($edges as $edge) {
            foreach (is_array($edge['rules'] ?? null) ? $edge['rules'] : [] as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                foreach (['start_date', 'end_date'] as $field) {
                    if (($rule[$field] ?? null) === 'TODAY' || ($rule['params'][$field] ?? null) === 'TODAY') {
                        throw TimeDslException::fromReason('unresolved_today_marker', ['field' => $field]);
                    }
                }
            }
        }
    }

    /**
     * @return string[]
     */
    private function normalizeVersionTags(mixed $tags, bool $strict): array
    {
        if ($tags === null) {
            return [];
        }

        if (is_string($tags)) {
            return $this->appendVersionTag([], $tags, $strict);
        }

        if (!is_array($tags)) {
            if ($strict) {
                throw new ImporterMalformedSchemaException([
                    'version_tags' => $tags,
                ]);
            }

            return [];
        }

        $normalized = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                if ($strict) {
                    throw new ImporterMalformedSchemaException([
                        'version_tag' => $tag,
                    ]);
                }
                continue;
            }
            $normalized = $this->appendVersionTag($normalized, $tag, $strict);
        }

        return $normalized;
    }

    /**
     * @param string[] $tags
     * @return string[]
     */
    private function appendVersionTag(array $tags, string $tag, bool $strict): array
    {
        $tag = strtolower($tag);
        $allowed = ['stable', 'draft', 'deprecated'];
        if (!in_array($tag, $allowed, true)) {
            if ($strict) {
                throw new ImporterMalformedSchemaException([
                    'version_tag' => $tag,
                ]);
            }

            return $tags;
        }

        if (!in_array($tag, $tags, true)) {
            $tags[] = $tag;
        }

        return $tags;
    }

    /**
     * @param array<string, mixed> $metadataBlock
     * @return array<int, array<string, mixed>>
     */
    private function normalizeMetadataBlock(int $nodeId, array $metadataBlock, int $startId): array
    {
        $titles = $metadataBlock['title'] ?? [];
        if ($titles !== [] && !is_array($titles)) {
            throw new ImporterMalformedSchemaException([
                'metadata' => $metadataBlock,
            ]);
        }

        $subtitles = $metadataBlock['subtitle'] ?? [];
        if ($subtitles !== [] && !is_array($subtitles)) {
            throw new ImporterMalformedSchemaException([
                'metadata' => $metadataBlock,
            ]);
        }

        $descriptions = $this->aliasValue($metadataBlock,['description','desc'],[]);
        if ($descriptions !== [] && !is_array($descriptions)) {
            throw new ImporterMalformedSchemaException([
                'metadata' => $metadataBlock,
            ]);
        }

        $extras=$metadataBlock['extras']??[];
        if (!is_array($extras)) throw new ImporterMalformedSchemaException(['field'=>'metadata.extras']);
        $entries = [];
        $languages = array_unique(array_merge(
            array_keys($titles),
            array_keys($subtitles),
            array_keys($descriptions),
            array_keys($extras),
        ));

        foreach ($languages as $lang) {
            $title = $titles[$lang] ?? '';
            if (!is_string($title)) {
                throw new ImporterMalformedSchemaException([
                    'metadata' => $metadataBlock,
                ]);
            }
            $subtitle = $subtitles[$lang] ?? null;
            if ($subtitle !== null && !is_string($subtitle)) {
                throw new ImporterMalformedSchemaException([
                    'metadata' => $metadataBlock,
                ]);
            }
            $description = $descriptions[$lang] ?? null;
            if ($description !== null && !is_string($description)) {
                throw new ImporterMalformedSchemaException([
                    'metadata' => $metadataBlock,
                ]);
            }
            if (isset($extras[$lang]) && !is_array($extras[$lang])) {
                throw new ImporterMalformedSchemaException(['field'=>'metadata.extras','lang'=>$lang]);
            }
            $entries[] = [
                'id' => $startId++,
                'node_id' => $nodeId,
                'lang' => $lang,
                'title' => $title,
                'subtitle' => $subtitle,
                'description' => $description,
                'extras' => $extras[$lang]??null,
            ];
        }

        return $entries;
    }

    /**
     * @param array<string> $tags
     */
    private function warnDeprecatedVersionTags(array $tags, ?string $graphVersion, string $graphCode, string $source): void
    {
        if (!in_array('deprecated', $tags, true)) {
            return;
        }

        $this->recordDeprecationWarning(
            'Versión marcada como deprecated en el schema.',
            [
                'source' => $source,
                'graph_code' => $graphCode,
                'graph_version' => $graphVersion,
                'version_tags' => $tags,
            ],
            'Programa la migración del grafo a una versión activa.',
        );
    }

    private function warnDeprecatedModelVersion(?string $dslVersion, string $graphCode, string $source): void
    {
        if ($dslVersion === null) {
            return;
        }

        $engineMajor = $this->parseSemverMajor($this->engineVersion);
        $modelVersion = $this->parseModelVersion($dslVersion);
        if ($engineMajor === null || $modelVersion === null) {
            return;
        }

        [$modelMajor, $modelMinor] = $modelVersion;
        $compatibility = $this->compatibilityMatrix->modelCompatibility($engineMajor, $modelMajor, $modelMinor);

        if ($compatibility->isWarning() && !$this->compatibilityMode->isStrict()) {
            $this->recordDeprecationWarning(
                'Versión DSL con compatibilidad deprecated detectada.',
                [
                    'source' => $source,
                    'graph_code' => $graphCode,
                    'engine_version' => $this->engineVersion,
                    'dsl_version' => $dslVersion,
                    'model_major' => $modelMajor,
                    'model_minor' => $modelMinor,
                    'compatibility' => $compatibility->value,
                ],
                'Actualiza el DSL para mantener compatibilidad completa.',
            );
        }
    }

    private function warnDeprecatedSchemaVersion(?string $schemaVersion, string $graphCode, string $source): void
    {
        if ($schemaVersion === null) {
            return;
        }

        $engineMajor = $this->parseSemverMajor($this->engineVersion);
        $modelVersion = $this->parseModelVersion($schemaVersion);
        if ($engineMajor === null || $modelVersion === null) {
            return;
        }

        [$modelMajor, $modelMinor] = $modelVersion;
        $compatibility = $this->compatibilityMatrix->modelCompatibility($engineMajor, $modelMajor, $modelMinor);

        if ($compatibility->isWarning() && !$this->compatibilityMode->isStrict()) {
            $this->recordDeprecationWarning(
                'Versión schema con compatibilidad deprecated detectada.',
                [
                    'source' => $source,
                    'graph_code' => $graphCode,
                    'engine_version' => $this->engineVersion,
                    'schema_version' => $schemaVersion,
                    'schema_major' => $modelMajor,
                    'schema_minor' => $modelMinor,
                    'compatibility' => $compatibility->value,
                ],
                'Actualiza el schema para mantener compatibilidad completa.',
            );
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function recordDeprecationWarning(string $message, array $context, ?string $hint = null): void
    {
        $warning = [
            'ek_code' => self::DEPRECATION_WARNING_CODE,
            'severity' => 'WARNING',
            'message' => $message,
            'context' => $context,
        ];

        if ($hint !== null) {
            $warning['hint'] = $hint;
        }

        $this->warnings[] = $warning;
    }

    private function mergeGraphValidationWarnings(GraphValidationResult $result, string $graphCode, string $source): void
    {
        if (!$result->hasWarnings()) {
            return;
        }

        foreach ($result->warnings() as $warning) {
            $this->recordGraphValidationWarning($warning, $graphCode, $source);
        }
    }

    private function recordGraphValidationWarning(GraphValidationWarning $warning, string $graphCode, string $source): void
    {
        $context = $warning->context;
        $context['graph_code'] = $graphCode;
        $context['source'] = $source;

        if ($warning->rule !== null) {
            $context['rule'] = $warning->rule;
        }

        $this->warnings[] = [
            'ek_code' => self::DEPRECATION_WARNING_CODE,
            'severity' => 'WARNING',
            'message' => $warning->message,
            'context' => $context,
        ];
    }

    private function parseSemverMajor(string $version): ?int
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::major($version);
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function parseModelVersion(string $version): ?array
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::model($version);
    }

    private function assertStrictVersions(
        ?string $graphVersion,
        ?string $dslVersion,
        ?string $schemaVersion,
        string $graphCode,
        string $source,
    ): void {
        if (!$this->compatibilityMode->isStrict()) {
            return;
        }

        $context = [
            'graph_code' => $graphCode,
            'source' => $source,
            'engine_version' => $this->engineVersion,
            'compatibility_mode' => $this->compatibilityMode->value,
        ];

        if ($graphVersion === null) {
            throw new VersionCompatibilityException('Versión de grafo requerida en modo estricto.', $context + [
                'graph_version' => $graphVersion,
            ]);
        }

        if ($dslVersion === null) {
            throw new VersionCompatibilityException('Versión DSL requerida en modo estricto.', $context + [
                'dsl_version' => $dslVersion,
            ]);
        }

        if ($schemaVersion === null) {
            throw new VersionCompatibilityException('Versión schema requerida en modo estricto.', $context + [
                'schema_version' => $schemaVersion,
            ]);
        }
    }
}
