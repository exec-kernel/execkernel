<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Exception\DuplicateEdgeException;
use ExecKernel\Exception\DuplicateEdgeIdException;
use ExecKernel\Exception\DuplicateLabelException;
use ExecKernel\Exception\DuplicateMetadataException;
use ExecKernel\Exception\DuplicateNodeIdException;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\EmptyGraphException;
use ExecKernel\Exception\NonTerminalOutputException;

/**
 * Agregado raíz que representa un grafo de ExecKernel con nodos, edges, metadata
 * y salidas terminales indexadas para navegación determinista.
 *
 * Parámetros principales: $graphCode, $nodesById, $edgesFrom, $metadataByNode y
 * $outputsByNode, junto con versiones y configuración de idiomas/webhooks.
 *
 * Excepciones relevantes: GraphValidationException, DuplicateNodeIdException,
 * DuplicateEdgeIdException, DuplicateEdgeException, DuplicateLabelException y
 * DuplicateMetadataException.
 */
final class Graph
{
    /**
     * @param int|null $graphId
     * @param array<int, Node> $nodesById
     * @param array<int, Edge[]> $edgesFrom
     * @param array<int, array<string, EdgeLabel>> $labelsByEdge
     * @param array<int, array<string, Metadata>> $metadataByNode
     * @param array<int, TerminalOutput[]> $outputsByNode
     * @param array<int, array<int, Condition|array<string, mixed>>> $conditionsByEdge
     * @param string[] $allowedLangs
     * @param array<int, array<string, mixed>> $graphWebhooks
     * @param array<int, array<int, array<string, mixed>>> $webhooksByNode
     * @param array<int, array<int, array<string, mixed>>> $webhooksByEdge
     *
     * Propósito: normalizar e indexar los componentes del grafo para su uso
     * por el motor de navegación.
     *
     * Parámetros principales: $nodesById, $edgesFrom, $metadataByNode y
     * $outputsByNode, además de idiomas permitidos y webhooks.
     *
     * Excepciones relevantes: GraphValidationException, DuplicateNodeIdException,
     * DuplicateEdgeIdException, DuplicateEdgeException, DuplicateLabelException,
     * DuplicateMetadataException.
     */
    public function __construct(
        public readonly string $graphCode,
        array $nodesById,
        public readonly int $rootNodeId,
        /**
         * @deprecated Usa graphCode como identificador canónico del grafo. Opcional en compatibilidad.
         */
        public readonly ?int $graphId = null,
        array $edgesFrom = [],
        array $labelsByEdge = [],
        array $metadataByNode = [],
        array $outputsByNode = [],
        array $conditionsByEdge = [],
        public readonly ?string $defaultLang = null,
        array $allowedLangs = [],
        array $graphWebhooks = [],
        array $webhooksByNode = [],
        array $webhooksByEdge = [],
        public readonly ?string $graphVersion = null,
        public readonly ?string $dslVersion = null,
        public readonly ?string $schemaVersion = null,
    ) {
        $indexedNodes = $this->indexNodes($nodesById);
        if ($indexedNodes === []) {
            throw new EmptyGraphException();
        }
        if (!isset($indexedNodes[$rootNodeId])) {
            throw new GraphValidationException('El nodo raíz no existe.', ['node_id' => $rootNodeId], 'EK-GRAPH-001');
        }
        if ($indexedNodes[$rootNodeId]->isTerminal) {
            throw new GraphValidationException('El nodo raíz no puede ser terminal.', ['node_id' => $rootNodeId], 'EK-GRAPH-020');
        }
        $indexedEdgesFrom = $this->indexEdges($edgesFrom, $indexedNodes);
        $terminalById = [];
        foreach ($indexedNodes as $nodeId => $node) {
            $terminalById[$nodeId] = $node->isTerminal;
        }
        $targetsBySource = [];
        foreach ($indexedEdgesFrom as $nodeId => $edges) {
            foreach ($edges as $edge) {
                $targetsBySource[$nodeId][] = $edge->toNode;
            }
        }
        GraphTopology::assertExecutable($rootNodeId, $terminalById, $targetsBySource, $graphCode);
        $flattenedEdges = $this->flattenEdges($indexedEdgesFrom);
        $indexedLabels = $this->indexLabels($labelsByEdge, $flattenedEdges);
        $indexedMetadata = $this->indexMetadata($metadataByNode, $indexedNodes);
        $indexedOutputs = $this->indexOutputs($outputsByNode, $indexedNodes);
        $indexedConditions = $this->indexConditions($conditionsByEdge, $flattenedEdges);
        $indexedGraphWebhooks = $this->indexWebhookList($graphWebhooks);
        $indexedNodeWebhooks = $this->indexNodeWebhooks($webhooksByNode, $indexedNodes);
        $indexedEdgeWebhooks = $this->indexEdgeWebhooks($webhooksByEdge, $flattenedEdges);

        [$indexedEdgesFrom, $indexedMetadata, $indexedOutputs] = $this->ensureNodeArrays(
            $indexedNodes,
            $indexedEdgesFrom,
            $indexedMetadata,
            $indexedOutputs,
        );
        [$indexedLabels, $indexedConditions] = $this->ensureEdgeArrays(
            $flattenedEdges,
            $indexedLabels,
            $indexedConditions,
        );

        $languages = [];
        foreach ($allowedLangs as $key => $lang) {
            if (!is_string($lang)) {
                throw new GraphValidationException('Idioma permitido inválido.', ['reason' => 'invalid_allowed_language']);
            }
            $languages[$key] = $lang;
        }
        $this->allowedLangs = $languages;
        $this->nodesById = $indexedNodes;
        $this->edgesFrom = $indexedEdgesFrom;
        $this->edgesById = $flattenedEdges;
        $this->labelsByEdge = $indexedLabels;
        $this->metadataByNode = $indexedMetadata;
        $this->outputsByNode = $indexedOutputs;
        $this->conditionsByEdge = $indexedConditions;
        $this->graphWebhooks = $indexedGraphWebhooks;
        $this->webhooksByNode = $indexedNodeWebhooks;
        $this->webhooksByEdge = $indexedEdgeWebhooks;
    }

    /**
     * @var array<int, Node>
     */
    public readonly array $nodesById;

    /** @var string[] */
    public readonly array $allowedLangs;

    /**
     * @var array<int, Edge[]>
     */
    public readonly array $edgesFrom;

    /**
     * @var array<int, Edge>
     */
    public readonly array $edgesById;

    /**
     * @var array<int, array<string, EdgeLabel>>
     */
    public readonly array $labelsByEdge;

    /**
     * @var array<int, array<string, Metadata>>
     */
    public readonly array $metadataByNode;

    /**
     * @var array<int, TerminalOutput[]>
     */
    public readonly array $outputsByNode;

    /**
     * @var array<int, Condition[]>
     */
    public readonly array $conditionsByEdge;

    /**
     * @var array<int, array<string, mixed>>
     */
    public readonly array $graphWebhooks;

    /**
     * @var array<int, array<int, array<string, mixed>>>
     */
    public readonly array $webhooksByNode;

    /**
     * @var array<int, array<int, array<string, mixed>>>
     */
    public readonly array $webhooksByEdge;

    /**
     * @param array<int, Node> $nodesById
     * @return array<int, Node>
     */
    private function indexNodes(array $nodesById): array
    {
        $indexed = [];

        foreach ($nodesById as $key => $node) {
            if (!($node instanceof Node)) {
                throw new GraphValidationException('Nodo inválido en la definición del grafo.', [
                    'node' => $node,
                ]);
            }

            $id = $node->id;
            if (array_key_exists($id, $indexed)) {
                throw new DuplicateNodeIdException($id);
            }

            $indexed[$id] = $node;
        }

        return $indexed;
    }

    /**
     * @param array<int, Edge[]> $edgesFrom
     * @param array<int, Node> $nodesById
     * @return array<int, Edge[]>
     */
    private function indexEdges(array $edgesFrom, array $nodesById): array
    {
        $indexed = [];

        foreach ($edgesFrom as $fromId => $edges) {
            if (!array_key_exists($fromId, $nodesById)) {
                throw new GraphValidationException('Edge con referencia a nodo inexistente.', [
                    'from_node' => $fromId,
                ]);
            }

            if (!is_array($edges)) {
                throw new GraphValidationException('Grupo de edges inválido.', ['from_node' => $fromId]);
            }

            foreach ($edges as $edge) {
                if (!($edge instanceof Edge)) {
                    throw new GraphValidationException('Edge inválido en la definición del grafo.', [
                        'edge' => $edge,
                    ]);
                }

                if ($edge->fromNode !== $fromId) {
                    throw new GraphValidationException('Edge con origen incoherente con su índice.', [
                        'edge_id' => $edge->id,
                        'from_node' => $edge->fromNode,
                        'index_node_id' => $fromId,
                    ]);
                }

                if ($edge->fromNode === $edge->toNode) {
                    throw new GraphValidationException('Self-loop directo no permitido.', ['edge_id' => $edge->id], 'EK-GRAPH-031');
                }

                if (!array_key_exists($edge->toNode, $nodesById)) {
                    throw new GraphValidationException('Edge con destino inexistente.', [
                        'edge_id' => $edge->id,
                        'to_node' => $edge->toNode,
                    ]);
                }

                $indexed[$fromId][] = $edge;
            }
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

        foreach ($edgesFrom as $fromId => $edges) {
            $targets = [];

            foreach ($edges as $edge) {
                if (array_key_exists($edge->id, $edgesById)) {
                    throw new DuplicateEdgeIdException($edge->id);
                }
                if (array_key_exists($edge->toNode, $targets)) {
                    throw new DuplicateEdgeException($fromId, $edge->toNode);
                }

                $targets[$edge->toNode] = true;
                $edgesById[$edge->id] = $edge;
            }
        }

        return $edgesById;
    }

    /**
     * @param array<int, array<string, EdgeLabel>> $labelsByEdge
     * @param array<int, Edge> $edgesById
     * @return array<int, array<string, EdgeLabel>>
     */
    private function indexLabels(array $labelsByEdge, array $edgesById): array
    {
        $indexed = [];

        foreach ($labelsByEdge as $edgeId => $labels) {
            if (!array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException('Label asociado a un edge inexistente.', [
                    'edge_id' => $edgeId,
                ]);
            }

            if (!is_array($labels)) {
                throw new GraphValidationException('Grupo de labels inválido.', ['edge_id' => $edgeId]);
            }

            foreach ($labels as $lang => $label) {
                if (!($label instanceof EdgeLabel)) {
                    throw new GraphValidationException('Label inválido en el grafo.', [
                        'label' => $label,
                    ]);
                }

                if ($label->edgeId !== $edgeId || $label->lang !== $lang) {
                    throw new GraphValidationException('Label incoherente con su índice.', [
                        'edge_id' => $edgeId,
                        'lang' => $lang,
                    ]);
                }

                if (array_key_exists($lang, $indexed[$edgeId] ?? [])) {
                    throw new DuplicateLabelException($edgeId, $lang);
                }

                $indexed[$edgeId][$lang] = $label;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, Metadata>> $metadataByNode
     * @param array<int, Node> $nodesById
     * @return array<int, array<string, Metadata>>
     */
    private function indexMetadata(array $metadataByNode, array $nodesById): array
    {
        $indexed = [];

        foreach ($metadataByNode as $nodeId => $metadataList) {
            if (!array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException('Metadata referenciando un nodo inexistente.', [
                    'node_id' => $nodeId,
                ]);
            }

            if (!is_array($metadataList)) {
                throw new GraphValidationException('Grupo de metadata inválido.', ['node_id' => $nodeId]);
            }

            foreach ($metadataList as $lang => $metadata) {
                if (!($metadata instanceof Metadata)) {
                    throw new GraphValidationException('Metadata inválido en el grafo.', [
                        'metadata' => $metadata,
                    ]);
                }

                if ($metadata->nodeId !== $nodeId || $metadata->lang !== $lang) {
                    throw new GraphValidationException('Metadata incoherente con su índice.', [
                        'node_id' => $nodeId,
                        'lang' => $lang,
                    ]);
                }

                if (array_key_exists($lang, $indexed[$nodeId] ?? [])) {
                    throw new DuplicateMetadataException($nodeId, $lang);
                }

                $indexed[$nodeId][$lang] = $metadata;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, TerminalOutput[]> $outputsByNode
     * @param array<int, Node> $nodesById
     * @return array<int, TerminalOutput[]>
     */
    private function indexOutputs(array $outputsByNode, array $nodesById): array
    {
        $indexed = [];

        foreach ($outputsByNode as $nodeId => $outputs) {
            if (!array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException('Salida terminal referenciando nodo inexistente.', [
                    'node_id' => $nodeId,
                ]);
            }

            if (!is_array($outputs)) {
                throw new GraphValidationException('Grupo de outputs inválido.', ['node_id' => $nodeId]);
            }
            if ($outputs !== [] && !$nodesById[$nodeId]->isTerminal) {
                throw new NonTerminalOutputException($nodeId);
            }

            foreach ($outputs as $output) {
                if (!($output instanceof TerminalOutput)) {
                    throw new GraphValidationException('TerminalOutput inválido en el grafo.', [
                        'output' => $output,
                    ]);
                }

                // Null nodeId is the historical adapter form: the index binds the output.
                if ($output->nodeId !== null && $output->nodeId !== $nodeId) {
                    throw new GraphValidationException('TerminalOutput incoherente con su índice.', [
                        'node_id' => $nodeId,
                        'output_node_id' => $output->nodeId,
                    ]);
                }

                $indexed[$nodeId][] = $output;
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, array<int, Condition|array<string, mixed>>> $conditionsByEdge
     * @param array<int, Edge> $edgesById
     * @return array<int, Condition[]>
     */
    private function indexConditions(array $conditionsByEdge, array $edgesById): array
    {
        $indexed = [];

        foreach ($conditionsByEdge as $edgeId => $conditions) {
            if (!array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException('Condición asociada a un edge inexistente.', [
                    'edge_id' => $edgeId,
                ]);
            }

            if (!is_array($conditions)) {
                throw new GraphValidationException('Grupo de condiciones inválido.', ['edge_id' => $edgeId]);
            }

            if (count($conditions) > PerformanceBudget::MAX_CONDITIONS_PER_EDGE) {
                throw new GraphValidationException('Edge supera el máximo de condiciones permitidas.', [
                    'edge_id' => $edgeId,
                    'conditions_count' => count($conditions),
                    'max_conditions' => PerformanceBudget::MAX_CONDITIONS_PER_EDGE,
                ]);
            }

            foreach ($conditions as $condition) {
                if ($condition instanceof Condition) {
                    $indexed[$edgeId][] = $condition;
                    continue;
                }

                if (!is_array($condition)) {
                    throw new GraphValidationException('Condición inválida en el grafo.', [
                        'condition' => $condition,
                    ]);
                }

                $indexed[$edgeId][] = Condition::fromArray($condition);
            }
        }

        return $indexed;
    }

    /**
     * @param array<int, array<string, mixed>> $webhooks
     * @return array<int, array<string, mixed>>
     */
    private function indexWebhookList(array $webhooks): array
    {
        $indexed = [];

        foreach ($webhooks as $webhook) {
            if (!is_array($webhook)) {
                throw new GraphValidationException('Webhook inválido en el grafo.', [
                    'webhook' => $webhook,
                ]);
            }

            $indexed[] = DeclarativeArray::snapshot($webhook);
        }

        return $indexed;
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $webhooksByNode
     * @param array<int, Node> $nodesById
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function indexNodeWebhooks(array $webhooksByNode, array $nodesById): array
    {
        $indexed = [];

        foreach ($webhooksByNode as $nodeId => $webhooks) {
            if (!array_key_exists($nodeId, $nodesById)) {
                throw new GraphValidationException('Webhook asociado a nodo inexistente.', [
                    'node_id' => $nodeId,
                ]);
            }

            if (!is_array($webhooks)) {
                throw new GraphValidationException('Grupo de webhooks de nodo inválido.', ['node_id' => $nodeId]);
            }
            $indexed[$nodeId] = $this->indexWebhookList($webhooks);
        }

        return $indexed;
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $webhooksByEdge
     * @param array<int, Edge> $edgesById
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function indexEdgeWebhooks(array $webhooksByEdge, array $edgesById): array
    {
        $indexed = [];

        foreach ($webhooksByEdge as $edgeId => $webhooks) {
            if (!array_key_exists($edgeId, $edgesById)) {
                throw new GraphValidationException('Webhook asociado a edge inexistente.', [
                    'edge_id' => $edgeId,
                ]);
            }

            if (!is_array($webhooks)) {
                throw new GraphValidationException('Grupo de webhooks de edge inválido.', ['edge_id' => $edgeId]);
            }
            $indexed[$edgeId] = $this->indexWebhookList($webhooks);
        }

        return $indexed;
    }

    /**
     * @param array<int, Node> $nodesById
     * @param array<int, Edge[]> $edgesFrom
     * @param array<int, array<string, Metadata>> $metadataByNode
     * @param array<int, TerminalOutput[]> $outputsByNode
     * @return array{array<int, Edge[]>, array<int, array<string, Metadata>>, array<int, TerminalOutput[]>}
     */
    private function ensureNodeArrays(
        array $nodesById,
        array $edgesFrom,
        array $metadataByNode,
        array $outputsByNode,
    ): array {
        foreach (array_keys($nodesById) as $nodeId) {
            if (!array_key_exists($nodeId, $edgesFrom)) {
                $edgesFrom[$nodeId] = [];
            }
            if (!array_key_exists($nodeId, $metadataByNode)) {
                $metadataByNode[$nodeId] = [];
            }
            if (!array_key_exists($nodeId, $outputsByNode)) {
                $outputsByNode[$nodeId] = [];
            }
        }

        return [$edgesFrom, $metadataByNode, $outputsByNode];
    }

    /**
     * @param array<int, Edge> $edgesById
     * @param array<int, array<string, EdgeLabel>> $labelsByEdge
     * @param array<int, Condition[]> $conditionsByEdge
     * @return array{array<int, array<string, EdgeLabel>>, array<int, Condition[]>}
     */
    private function ensureEdgeArrays(
        array $edgesById,
        array $labelsByEdge,
        array $conditionsByEdge,
    ): array {
        foreach (array_keys($edgesById) as $edgeId) {
            if (!array_key_exists($edgeId, $labelsByEdge)) {
                $labelsByEdge[$edgeId] = [];
            }
            if (!array_key_exists($edgeId, $conditionsByEdge)) {
                $conditionsByEdge[$edgeId] = [];
            }
        }

        return [$labelsByEdge, $conditionsByEdge];
    }
}
