<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Graph;

interface GraphLoaderInterface
{
    /**
     * Carga un grafo completo y emite eventos de carga si se inyecta un FlowEventsDispatcher.
     *
     * Orden de eventos:
     * - graph.load.start
     * - graph.load.nodes.indexed
     * - graph.load.edges.indexed
     * - graph.load.metadata.ready
     * - graph.load.complete
     * - graph_checksum_mismatch (si expectedChecksum difiere)
     *
     * Cada evento debe incluir `graph_code` (identificador canónico del grafo) y,
     * si existe un identificador legacy, también `flow_id`. Si la capa llamante lo
     * aporta mediante GraphLoadEventContext, se incluyen `session_id` y `timestamp`.
     */
    public function load(string|int $graphCode): Graph;
}
