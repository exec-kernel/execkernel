<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Loader;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\EdgeLabel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Condition;
use ExecKernel\Domain\Graph\Metadata;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Graph\TerminalOutput;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\LoaderInvalidArrayException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\GraphValidationResult;
use ExecKernel\Infrastructure\Validation\GraphValidationWarning;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Webhooks\WebhookConfig;
use ExecKernel\Observability\LoggerAdapterInterface;
use ExecKernel\Observability\NullExecKernelLogger;

/**
 * Loader que construye un Graph a partir de un payload array ya deserializado.
 *
 * Ensambla nodos, edges, labels, metadata, outputs y conditions aplicando validación estructural y reglas de consistencia.
 */
final class ArrayGraphLoader implements GraphLoaderInterface
{
    private LoggerAdapterInterface $logger;
    private bool $strictValidation = false;
    private ?GraphValidationResult $lastValidationResult = null;
    /**
     * @var string[]|null
     */
    private ?array $allowedCustomHandlers;
    private ?string $currentGraphCode = null;

    /**
     * @param array<string, mixed> $payload Datos del grafo en formato array (nodes, edges, labels, etc.).
     * @param array<string>|null $allowedCustomHandlers Allowlist de handlers para custom_rule (opcional).
     */
    public function __construct(
        private readonly array $payload,
        private readonly ?FlowEventsDispatcher $dispatcher = null,
        private readonly ?GraphLoadEventContext $eventContext = null,
        private readonly ?PluginRegistry $pluginRegistry = null,
        array|LoggerAdapterInterface|null $allowedCustomHandlers = null,
        ?LoggerAdapterInterface $logger = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
    ) {
        if ($allowedCustomHandlers instanceof LoggerAdapterInterface) {
            $logger = $allowedCustomHandlers;
            $allowedCustomHandlers = null;
        }

        $this->allowedCustomHandlers = is_array($allowedCustomHandlers)
            ? array_values(array_filter($allowedCustomHandlers, static fn (mixed $handler): bool => is_string($handler) && $handler !== ''))
            : null;

        $this->logger = $logger ?? new NullExecKernelLogger();
        $this->strictValidation = self::resolveStrictValidation($this->payload);
    }

    /** @internal Shared wire-policy contract; caller strict cannot be weakened. */
    public static function resolveStrictValidation(array $payload, bool $callerStrict = false): bool
    {
        foreach (['strict_validation', 'strict'] as $field) {
            if (array_key_exists($field, $payload) && !is_bool($payload[$field])) {
                throw new LoaderInvalidArrayException(['reason' => 'invalid_validation_policy', 'field' => $field]);
            }
        }
        if (isset($payload['strict_validation'], $payload['strict'])
            && $payload['strict_validation'] !== $payload['strict']) {
            throw new LoaderInvalidArrayException(['reason' => 'conflicting_aliases', 'field' => 'strict_validation']);
        }

        return $callerStrict || ($payload['strict_validation'] ?? $payload['strict'] ?? false);
    }

    /**
     * Carga y valida un grafo desde el payload en memoria, devolviendo un Graph indexado.
     *
     * @param string|int $graphCode Código esperado del grafo (se valida contra el payload).
     *
     * @throws LoaderInvalidArrayException Si el payload no cumple el formato mínimo esperado.
     * @throws GraphValidationException Si hay referencias inválidas entre nodos, edges o metadata.
     * @throws InvalidGraphStructureException Si la validación estructural detecta errores.
     */
    public function load(string|int $graphCode): Graph
    {
        $this->lastValidationResult = null;
        $loadStart = hrtime(true);
        if (array_key_exists('rootNodeId', $this->payload)) {
            throw new LoaderInvalidArrayException(['reason' => 'array_root_requires_root_node_id']);
        }
        $payloadGraphId = $this->payload['graph_id'] ?? null;
        if ($payloadGraphId !== null && !is_int($payloadGraphId)) {
            throw new LoaderInvalidArrayException(['graph_id' => $payloadGraphId]);
        }

        $payloadGraphCode = $this->payload['graph_code'] ?? null;
        if ($payloadGraphCode !== null && (!is_string($payloadGraphCode) || trim($payloadGraphCode) === '')) {
            throw new LoaderInvalidArrayException(['graph_code' => $payloadGraphCode]);
        }
        if ($payloadGraphCode === null) {
            if ($payloadGraphId === null) {
                throw new LoaderInvalidArrayException(['reason' => 'missing_graph_identity']);
            }
            $payloadGraphCode = (string) $payloadGraphId;
        }
        $this->currentGraphCode = $payloadGraphCode;

        $requestedGraphCode = (string) $graphCode;
        $matchesGraphCode = $requestedGraphCode === '' ? true : (string) $payloadGraphCode === $requestedGraphCode;
        $matchesGraphId = $requestedGraphCode === '' || $payloadGraphId === null
            ? false
            : (string) $payloadGraphId === $requestedGraphCode;

        if (!$matchesGraphCode && !$matchesGraphId) {
            throw new LoaderInvalidArrayException([
                'graph_code' => $graphCode,
                'payload_graph_code' => $payloadGraphCode,
                'payload_graph_id' => $payloadGraphId,
            ]);
        }

        $nodes = $this->payload['nodes'] ?? null;
        $edges = $this->payload['edges'] ?? null;
        $labels = $this->payload['labels'] ?? [];
        $metadata = $this->payload['metadata'] ?? [];
        $outputs = $this->payload['outputs'] ?? [];
        $conditions = $this->payload['conditions'] ?? [];
        $graphWebhooks = $this->payload['webhooks'] ?? [];
        $defaultLang = $this->payload['default_lang'] ?? null;
        $allowedLangs = $this->payload['allowed_langs'] ?? [];
        if (($defaultLang !== null && (!is_string($defaultLang) || $defaultLang === ''))
            || !is_array($allowedLangs)) {
            throw new LoaderInvalidArrayException(['reason' => 'invalid_language_configuration']);
        }
        foreach ($allowedLangs as $lang) {
            if (!is_string($lang) || $lang === '') {
                throw new LoaderInvalidArrayException(['reason' => 'invalid_allowed_language']);
            }
        }
        $allowedLangs = array_values($allowedLangs);
        foreach (['graph_version', 'dsl_version', 'schema_version'] as $field) {
            if (isset($this->payload[$field]) && !is_string($this->payload[$field])) {
                throw new LoaderInvalidArrayException(['field' => $field]);
            }
        }

        if (!is_array($nodes) || !is_array($edges) || !is_array($labels) || !is_array($metadata)
            || !is_array($outputs) || !is_array($conditions) || !is_array($graphWebhooks)) {
            throw new LoaderInvalidArrayException(['graph_id' => $payloadGraphId]);
        }

        // Validate the same normalized values that will be used to construct domain objects.
        $nodes = $this->normalizeNodes($nodes);
        $conditions = $this->normalizeConditionParams($conditions);
        $metadata = $this->assignMissingMetadataIds($metadata);

        $this->applyPluginValidators(
            $payloadGraphId,
            $nodes,
            $edges,
            $labels,
            $metadata,
            $outputs,
            $conditions,
            $defaultLang,
            $allowedLangs,
        );

        $this->dispatchEvent('graph.load.start', $payloadGraphId, [
            'loader' => static::class,
        ]);

        $nodesById = $this->buildNodes($nodes);
        $this->dispatchEvent('graph.load.nodes.indexed', $payloadGraphId);
        $edgesFrom = $this->buildEdges($edges, $nodesById);
        $this->dispatchEvent('graph.load.edges.indexed', $payloadGraphId);
        $edgesById = $this->flattenEdges($edgesFrom);
        $labelsByEdge = $this->buildLabels($labels, $edgesById);
        $metadataByNode = $this->buildMetadata($metadata, $nodesById);
        $this->dispatchEvent('graph.load.metadata.ready', $payloadGraphId);
        $outputsByNode = $this->buildOutputs($outputs, $nodesById);
        $conditionsByEdge = $this->buildConditions($conditions, $edgesById);
        $graphWebhookConfigs = $this->buildWebhooks($graphWebhooks);
        $nodeWebhooks = $this->buildNodeWebhooks($nodes);
        $edgeWebhooks = $this->buildEdgeWebhooks($edges);
        $graphVersion = $this->payload['graph_version'] ?? null;
        if (!is_string($graphVersion)) {
            $graphVersion = null;
        }
        $dslVersion = $this->payload['dsl_version'] ?? null;
        if (!is_string($dslVersion)) {
            $dslVersion = null;
        }
        $schemaVersion = $this->payload['schema_version'] ?? null;
        if (!is_string($schemaVersion)) {
            $schemaVersion = null;
        }

        $graph = new Graph(
            rootNodeId: $this->payload['root_node_id'],
            graphCode: $payloadGraphCode,
            graphId: $payloadGraphId,
            nodesById: $nodesById,
            edgesFrom: $edgesFrom,
            labelsByEdge: $labelsByEdge,
            metadataByNode: $metadataByNode,
            outputsByNode: $outputsByNode,
            conditionsByEdge: $conditionsByEdge,
            defaultLang: $defaultLang,
            allowedLangs: $allowedLangs,
            graphWebhooks: $graphWebhookConfigs,
            webhooksByNode: $nodeWebhooks,
            webhooksByEdge: $edgeWebhooks,
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            schemaVersion: $schemaVersion,
        );
        $checksum = GraphChecksumCalculator::calculate($graph);

        $durationMs = (hrtime(true) - $loadStart) / 1_000_000;

        $this->dispatchEvent('graph.load.complete', $payloadGraphId, [
            'loader' => static::class,
            'duration_ms' => $durationMs,
            'graph_version' => $graph->graphVersion,
            'nodes_count' => count($nodesById),
            'edges_count' => count($edgesById),
            'checksum' => $checksum,
        ]);

        $this->dispatchChecksumMismatch($payloadGraphId, $checksum);

        $this->safeLog('debug', 'Graph loaded', [
            'flow_id' => $payloadGraphId,
            'graph_code' => $payloadGraphCode,
            'loader' => static::class,
            'nodes_count' => count($nodesById),
            'edges_count' => count($edgesById),
            'languages' => $this->normalizeLanguages($defaultLang, $allowedLangs),
        ]);

        return $graph;
    }

    /**
     * @param string[] $allowedLangs
     * @return string[]
     */
    private function normalizeLanguages(?string $defaultLang, array $allowedLangs): array
    {
        $languages = [];

        if (is_string($defaultLang) && $defaultLang !== '') {
            $languages[] = $defaultLang;
        }

        foreach ($allowedLangs as $lang) {
            if (!is_string($lang) || $lang === '') {
                continue;
            }

            $languages[] = $lang;
        }

        return array_values(array_unique($languages));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, \ExecKernel\Observability\ObservationData::fields($context));
        } catch (\Throwable) {
            // Logging must never block loader execution.
        }
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, array<string, mixed>> $labels
     * @param array<int, array<string, mixed>> $metadata
     * @param array<int, array<string, mixed>> $outputs
     * @param array<int, array<string, mixed>> $conditions
     * @param string[] $allowedLangs
     */
    private function applyPluginValidators(
        ?int $payloadGraphId,
        array $nodes,
        array $edges,
        array $labels,
        array $metadata,
        array $outputs,
        array $conditions,
        ?string $defaultLang,
        array $allowedLangs,
    ): void {
        $validators = [];
        $terminalOutputRegistry = null;
        if ($this->pluginRegistry instanceof PluginRegistry) {
            $validators = $this->pluginRegistry->instantiateValidators();
            $terminalOutputRegistry = $this->pluginRegistry->terminalOutputRegistry();
        }

        $graphCode = $this->payload['graph_code'] ?? null;
        if (!is_string($graphCode) || $graphCode === '') {
            $graphCode = (string) $payloadGraphId;
        }

        $graphVersion = $this->payload['graph_version'] ?? null;
        if (!is_string($graphVersion)) {
            $graphVersion = null;
        }

        $dslVersion = $this->payload['dsl_version'] ?? null;
        if (!is_string($dslVersion)) {
            $dslVersion = null;
        }

        $schemaVersion = $this->payload['schema_version'] ?? null;
        if (!is_string($schemaVersion)) {
            $schemaVersion = null;
        }

        $rawData = new RawGraphData(
            rootNodeId: $this->payload['root_node_id'] ?? null,
            graphCode: $graphCode,
            nodes: $nodes,
            edges: $edges,
            labels: $labels,
            metadata: $metadata,
            outputs: $outputs,
            conditions: $conditions,
            graphVersion: $graphVersion,
            dslVersion: $dslVersion,
            defaultLang: $defaultLang,
            allowedLangs: $allowedLangs,
            schemaVersion: $schemaVersion,
        );

        try {
            // Punto de inyección del allowlist de custom_rule: pasar allowedCustomHandlers aquí al construir el pipeline.
            $validationResult = GraphValidationPipeline::default(
                engineVersion: $this->engineVersion,
                compatibilityMode: $this->compatibilityMode,
                strict: $this->strictValidation,
                validators: $validators,
                terminalOutputRegistry: $terminalOutputRegistry,
                allowedCustomHandlers: $this->allowedCustomHandlers,
                pluginRuleTypes: $this->pluginRegistry?->ruleTypes() ?? [],
            )
                ->validate($rawData);
            $this->lastValidationResult = $validationResult;
            $this->dispatchGraphValidationWarnings($payloadGraphId, $validationResult);
        } catch (VersionCompatibilityException $exception) {
            $this->dispatchGraphInvalid($payloadGraphId, $exception);
            throw $exception;
        } catch (\Throwable $exception) {
            $wrapped = $this->wrapValidationException($exception);
            $this->dispatchGraphInvalid($payloadGraphId, $wrapped);
            throw $wrapped;
        }
    }

    public function validationResult(): ?GraphValidationResult
    {
        return $this->lastValidationResult;
    }

    private function wrapValidationException(\Throwable $exception): InvalidGraphStructureException
    {
        if ($exception instanceof InvalidGraphStructureException) {
            return $exception;
        }

        if ($exception instanceof ExecKernelException) {
            return new InvalidGraphStructureException($exception->getMessage(), $exception->context + ['validation_ek_code'=>$exception->ekCode]);
        }

        return new InvalidGraphStructureException('Estructura de grafo inválida.', [
            'reason' => $exception->getMessage(),
        ]);
    }

    private function normalizeNodes(array $nodes): array
    {
        foreach ($nodes as $key => $node) {
            if (!is_array($node)) {
                throw new InvalidGraphStructureException('Nodo con formato inválido.');
            }
            $flag = $node['is_terminal'] ?? false;
            if (!is_bool($flag) && $flag !== 0 && $flag !== 1) {
                throw new InvalidGraphStructureException('Flag is_terminal inválido.', ['node_id' => $node['id'] ?? null]);
            }
            $node['is_terminal'] = (bool) $flag;
            $nodes[$key] = $node;
        }

        return $nodes;
    }

    private function normalizeConditionParams(array $conditions): array
    {
        foreach ($conditions as $key => $condition) {
            if (!is_array($condition)) {
                throw new InvalidGraphStructureException('Condición con formato inválido.');
            }
            if (is_string($condition['params'] ?? null)) {
                $decoded = json_decode($condition['params'], true);
                if (!is_array($decoded)) {
                    throw new InvalidGraphStructureException('Condición con params inválidos.', ['edge_id' => $condition['edge_id'] ?? null]);
                }
                $condition['params'] = $decoded;
                $conditions[$key] = $condition;
            }
        }

        return $conditions;
    }

    /**
     * The external graph model has no required metadata persistence ID.
     * Keep explicit legacy IDs and allocate deterministic local IDs for missing rows.
     */
    private function assignMissingMetadataIds(array $metadata): array
    {
        $used = [];
        $missing = [];
        foreach ($metadata as $key => $entry) {
            if (!is_array($entry)) {
                throw new InvalidGraphStructureException('Metadata con formato inválido.');
            }
            if (!array_key_exists('id', $entry)) {
                $missing[] = $key;
            } elseif (is_int($entry['id'])) {
                $used[$entry['id']] = true;
            } else {
                throw new InvalidGraphStructureException('Metadata con id inválido.');
            }
        }
        usort($missing, static function ($left, $right) use ($metadata): int {
            $a = $metadata[$left];
            $b = $metadata[$right];
            $aNode = is_int($a['node_id'] ?? null) ? $a['node_id'] : 0;
            $bNode = is_int($b['node_id'] ?? null) ? $b['node_id'] : 0;
            $aLang = is_string($a['lang'] ?? null) ? $a['lang'] : '';
            $bLang = is_string($b['lang'] ?? null) ? $b['lang'] : '';
            return [$aNode, $aLang] <=> [$bNode, $bLang];
        });
        $next = 1;
        foreach ($missing as $key) {
            while (isset($used[$next])) {
                $next++;
            }
            $metadata[$key]['id'] = $next++;
        }

        return $metadata;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, Node>
     */
    private function buildNodes(array $nodes): array
    {
        $indexed = [];

        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            if (!is_int($id)) {
                throw new LoaderInvalidArrayException(['node' => $node]);
            }

            $indexed[$id] = new Node(
                id: $id,
                isTerminal: (bool) ($node['is_terminal'] ?? false),
            );
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     * @param array<int, Node> $nodesById
     * @return array<int, Edge[]>
     */
    private function buildEdges(array $edges, array $nodesById): array
    {
        $indexed = [];

        foreach ($edges as $edge) {
            $id = $edge['id'] ?? null;
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;

            if (!is_int($id) || !is_int($from) || !is_int($to)) {
                throw new LoaderInvalidArrayException(['edge' => $edge]);
            }

            if (!array_key_exists($from, $nodesById) || !array_key_exists($to, $nodesById)) {
                throw new GraphValidationException('Edge con referencias a nodos inexistentes.', [
                    'edge_id' => $id,
                ]);
            }

            $indexed[$from][] = new Edge($id, $from, $to);
        }

        return $indexed;
    }

    /**
     * @param array<int, Edge[]> $edgesFrom
     * @return array<int, Edge>
     */
    private function flattenEdges(array $edgesFrom): array
    {
        $edgesById = [];

        foreach ($edgesFrom as $edges) {
            foreach ($edges as $edge) {
                $edgesById[$edge->id] = $edge;
            }
        }

        return $edgesById;
    }

    /**
     * @param array<int, array<string, mixed>> $labels
     * @param array<int, Edge> $edgesById
     * @return array<int, array<string, EdgeLabel>>
     */
    private function buildLabels(array $labels, array $edgesById): array
    {
        $indexed = [];

        foreach ($labels as $label) {
            $edgeId = $label['edge_id'] ?? null;
            $lang = $label['lang'] ?? null;
            $text = $label['text'] ?? null;

            if (!is_int($edgeId) || !is_string($lang) || !is_string($text)) {
                throw new LoaderInvalidArrayException(['label' => $label]);
            }

            if (!array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException('Label con edge_id inexistente.', [
                    'edge_id' => $edgeId,
                ]);
            }

            $indexed[$edgeId][$lang] = new EdgeLabel(
                edgeId: $edgeId,
                lang: $lang,
                text: $text,
                description: $label['description'] ?? null,
                extras: $label['extras'] ?? null,
            );
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $metadata
     * @param array<int, Node> $nodesById
     * @return array<int, array<string, Metadata>>
     */
    private function buildMetadata(array $metadata, array $nodesById): array
    {
        $indexed = [];

        foreach ($metadata as $entry) {
            $id = $entry['id'] ?? null;
            $nodeId = $entry['node_id'] ?? null;
            $lang = $entry['lang'] ?? null;
            $title = $entry['title'] ?? null;

            if (!is_int($id) || !is_int($nodeId) || !is_string($lang) || !is_string($title)) {
                throw new LoaderInvalidArrayException(['metadata' => $entry]);
            }

            if (!array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException('Metadata asociado a nodo inexistente.', [
                    'node_id' => $nodeId,
                ]);
            }

            $indexed[$nodeId][$lang] = new Metadata(
                id: $id,
                nodeId: $nodeId,
                lang: $lang,
                title: $title,
                subtitle: is_string($entry['subtitle'] ?? null) ? $entry['subtitle'] : null,
                description: is_string($entry['description'] ?? null) ? $entry['description'] : null,
                extras: is_array($entry['extras'] ?? null) ? $entry['extras'] : null,
            );
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $outputs
     * @param array<int, Node> $nodesById
     * @return array<int, TerminalOutput[]>
     */
    private function buildOutputs(array $outputs, array $nodesById): array
    {
        $indexed = [];

        foreach ($outputs as $output) {
            $nodeId = $output['node_id'] ?? null;
            $type = $output['type'] ?? null;

            if (!is_int($nodeId) || !is_string($type)) {
                throw new LoaderInvalidArrayException(['output' => $output]);
            }

            if (!array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException('TerminalOutput con nodo inexistente.', [
                    'node_id' => $nodeId,
                ]);
            }

            $indexed[$nodeId][] = new TerminalOutput(
                nodeId: $nodeId,
                type: $type,
                url: is_string($output['url'] ?? null) ? $output['url'] : null,
                label: is_string($output['label'] ?? null) ? $output['label'] : null,
                openBehavior: is_string($output['open_behavior'] ?? null) ? $output['open_behavior'] : null,
                lang: is_string($output['lang'] ?? null) ? $output['lang'] : null,
                content: is_string($output['content'] ?? null) ? $output['content'] : null,
            );
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     * @param array<int, Edge> $edgesById
     * @return array<int, Condition[]>
     */
    private function buildConditions(array $conditions, array $edgesById): array
    {
        $indexed = [];

        foreach ($conditions as $condition) {
            $edgeId = $condition['edge_id'] ?? null;
            $rule = $condition['rule'] ?? null;
            $params = $condition['params'] ?? [];
            $version = $condition['version'] ?? null;

            if (!is_int($edgeId) || !is_string($rule) || (!is_array($params) && !is_string($params))) {
                throw new LoaderInvalidArrayException(['condition' => $condition]);
            }

            if (!array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException('Condición con edge_id inexistente.', [
                    'edge_id' => $edgeId,
                ]);
            }

            if (is_string($params)) {
                $decoded = json_decode($params, true);
                if (!is_array($decoded)) {
                    throw new GraphValidationException('Condición con params inválidos.', [
                        'edge_id' => $edgeId,
                    ]);
                }
                $params = $decoded;
            }

            if ($version !== null && !is_string($version)) {
                throw new LoaderInvalidArrayException(['condition' => $condition]);
            }

            if ($rule === 'time_condition') {
                $rule = 'time';
            }

            if ($rule === 'time'
                && is_array($params)
                && ($params['operator'] ?? null) === 'between'
                && !array_key_exists('target', $params)) {
                $from = $params['from'] ?? null;
                $to = $params['to'] ?? null;
                if (is_string($from) && is_string($to)) {
                    $params['target'] = [$from, $to];
                }
            }

            $indexed[$edgeId][] = new Condition(
                rule: $rule,
                params: $params,
                version: $version,
            );
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $webhooks
     * @return array<int, array<string, mixed>>
     */
    private function buildWebhooks(array $webhooks): array
    {
        $indexed = [];

        foreach ($webhooks as $webhook) {
            if (!is_array($webhook)) {
                throw new LoaderInvalidArrayException(['webhook' => $webhook]);
            }

            $indexed[] = WebhookConfig::fromArray($webhook)->toArray();
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function buildNodeWebhooks(array $nodes): array
    {
        $indexed = [];

        foreach ($nodes as $node) {
            $nodeId = $node['id'] ?? null;
            $webhooks = $node['webhooks'] ?? null;

            if ($webhooks === null) {
                continue;
            }

            if (!is_int($nodeId) || !is_array($webhooks)) {
                throw new LoaderInvalidArrayException(['node' => $node]);
            }

            $indexed[$nodeId] = $this->buildWebhooks($webhooks);
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $edges
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function buildEdgeWebhooks(array $edges): array
    {
        $indexed = [];

        foreach ($edges as $edge) {
            $edgeId = $edge['id'] ?? null;
            $webhooks = $edge['webhooks'] ?? null;

            if ($webhooks === null) {
                continue;
            }

            if (!is_int($edgeId) || !is_array($webhooks)) {
                throw new LoaderInvalidArrayException(['edge' => $edge]);
            }

            $indexed[$edgeId] = $this->buildWebhooks($webhooks);
        }

        return $indexed;
    }

    private function dispatchEvent(string $event, ?int $graphId, array $payload = []): void
    {
        if (!$this->dispatcher instanceof FlowEventsDispatcher) {
            return;
        }

        if ($this->currentGraphCode !== null && $this->currentGraphCode !== '' && !array_key_exists('graph_code', $payload)) {
            $payload['graph_code'] = $this->currentGraphCode;
        }

        $this->dispatcher->dispatch(
            $event,
            $payload,
            $graphId,
            $this->eventContext?->sessionId,
            $this->eventContext?->timestamp,
        );
    }

    private function dispatchChecksumMismatch(?int $graphId, string $checksum): void
    {
        $expected = $this->eventContext?->expectedChecksum;
        if (!is_string($expected) || $expected === '') {
            return;
        }

        if ($checksum === $expected) {
            return;
        }

        $this->dispatchEvent('graph_checksum_mismatch', $graphId, [
            'checksum' => $checksum,
            'expected_checksum' => $expected,
            'loader' => static::class,
        ]);
    }

    private function dispatchGraphInvalid(?int $graphId, \Throwable $exception): void
    {
        $payload = $this->buildGraphInvalidPayload($graphId, $exception);
        $this->dispatchEvent('graph_invalid', $graphId, $payload);
    }

    private function dispatchGraphValidationWarnings(?int $graphId, GraphValidationResult $result): void
    {
        if (!$result->hasWarnings()) {
            return;
        }

        $warnings = array_map(
            static fn (GraphValidationWarning $warning): array => $warning->toArray(),
            $result->warnings(),
        );

        $payload = [
            'flow_id' => $graphId,
            'count' => count($warnings),
            'warnings' => $warnings,
            'loader' => static::class,
        ];

        $this->dispatchEvent('graph.validation.warning', $graphId, $payload);
        $this->safeLog('warning', 'Graph validation warnings', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGraphInvalidPayload(?int $graphId, \Throwable $exception): array
    {
        $ekCode = 'EK-VALID-001';
        $context = [];

        if ($exception instanceof ExecKernelException) {
            $ekCode = $exception->ekCode;
            $context = $exception->context;
        }

        $payload = [
            'flow_id' => $graphId,
            'ek_code' => $ekCode,
            'reason' => $exception->getMessage(),
            'loader' => static::class,
        ];

        if ($context !== []) {
            $payload['context'] = $context;
        }

        return $payload;
    }
}
