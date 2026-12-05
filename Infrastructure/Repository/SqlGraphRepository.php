<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Repository;

use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Exception\LoaderInvalidArrayException;
use PDO;
use PDOException;
use PDOStatement;

/** SQL read adapter for the complete persisted graph aggregate. */
final class SqlGraphRepository implements GraphRepositoryInterface
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function fetch(string|int $graphCode): array
    {
        $ownsTransaction = false;
        try {
            if ($this->connection->inTransaction()) {
                throw new LoaderInvalidArrayException(['reason' => 'graph_snapshot_requires_own_transaction']);
            }
            if ($this->connection->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                throw new LoaderInvalidArrayException(['reason' => 'graph_repository_requires_pdo_exception_mode']);
            }
            $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'mysql') {
                // Applies only to the next transaction; all tables must be InnoDB.
                if ($this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') === false) {
                    throw new LoaderInvalidArrayException(['reason' => 'graph_snapshot_isolation_failed']);
                }
            } elseif ($driver !== 'sqlite') {
                throw new LoaderInvalidArrayException(['reason' => 'unsupported_graph_sql_driver']);
            }
            if (!$this->connection->beginTransaction()) {
                throw new LoaderInvalidArrayException(['reason' => 'graph_snapshot_begin_failed']);
            }
            $ownsTransaction = true;

            $row = $this->findGraph($graphCode);
            if ($row === null) {
                throw new GraphValidationException('Grafo no encontrado.', ['graph_code' => $graphCode]);
            }
            $graphId = $this->integer($row['id'], 'graph_id');
            if (!is_string($row['code']) || trim($row['code']) === '') {
                throw new InvalidGraphStructureException('Código de grafo SQL inválido.');
            }
            $nodes = $this->rows('graph_nodes', 'id, is_terminal', $graphId);
            $edges = $this->rows('graph_edges', 'id, from_node_id, to_node_id', $graphId);
            foreach ($nodes as &$node) {
                $flag = $node['is_terminal'];
                if ($flag !== 0 && $flag !== 1) {
                    throw new InvalidGraphStructureException('Flag terminal SQL inválido.');
                }
                $node['is_terminal'] = $flag === 1;
            }
            unset($node);
            foreach ($edges as &$edge) {
                $edge['from'] = $edge['from_node_id'];
                $edge['to'] = $edge['to_node_id'];
                unset($edge['from_node_id'], $edge['to_node_id']);
            }
            unset($edge);

            $labels = $this->rows('graph_edge_labels', 'edge_id, lang, text, description, extras', $graphId);
            $metadata = $this->rows('graph_node_metadata', 'id, node_id, lang, title, subtitle, description, extras', $graphId);
            foreach ($labels as &$label) {
                $label['extras'] = $this->jsonArray($label['extras'], 'label.extras', true);
            }
            unset($label);
            foreach ($metadata as &$entry) {
                $entry['extras'] = $this->jsonArray($entry['extras'], 'metadata.extras', true);
            }
            unset($entry);
            $outputs = $this->rows('graph_terminal_outputs', 'node_id, type, url, label, open_behavior, lang, content', $graphId);
            $conditions = $this->rows('graph_edge_conditions', 'edge_id, rule, params, version', $graphId);
            foreach ($conditions as &$condition) {
                $condition['params'] = $this->jsonArray($condition['params'], 'condition.params');
            }
            unset($condition);

            $graphWebhooks = $this->webhookRows('graph_webhooks', null, $graphId);
            $nodeWebhooks = $this->webhookRows('graph_node_webhooks', 'node_id', $graphId);
            $edgeWebhooks = $this->webhookRows('graph_edge_webhooks', 'edge_id', $graphId);
            $payload = [
                'graph_id' => $graphId,
                'graph_code' => $row['code'],
                'root_node_id' => $this->integer($row['root_node_id'], 'root_node_id'),
                'nodes' => $this->attachWebhooks($nodes, $nodeWebhooks, 'node_id'),
                'edges' => $this->attachWebhooks($edges, $edgeWebhooks, 'edge_id'),
                'labels' => $labels,
                'metadata' => $metadata,
                'outputs' => $outputs,
                'conditions' => $conditions,
                'webhooks' => $graphWebhooks,
                'default_lang' => $row['default_lang'],
                'allowed_langs' => $this->jsonArray($row['allowed_langs'], 'allowed_langs', true, true) ?? [],
                'graph_version' => $row['graph_version'],
                'dsl_version' => $row['dsl_version'],
                'schema_version' => $row['schema_version'],
            ];

            if (!$this->connection->commit()) {
                throw new LoaderInvalidArrayException(['reason' => 'graph_snapshot_commit_failed']);
            }
            $ownsTransaction = false;
            return $payload;
        } catch (PDOException $exception) {
            // SQL driver errors may contain private values; do not expose their text.
            throw new LoaderInvalidArrayException(['reason' => 'sql_graph_read_failed', 'sql_state' => (string) $exception->getCode()]);
        } finally {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
        }
    }

    private function findGraph(string|int $graphCode): ?array
    {
        $columns = 'id, code, root_node_id, graph_version, dsl_version, schema_version, default_lang, allowed_langs';
        if (is_string($graphCode)) {
            $row = $this->statement("SELECT $columns FROM graphs WHERE code = :code", ':code', $graphCode)->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                if ($row['code'] !== $graphCode) {
                    throw new InvalidGraphStructureException('Identidad SQL incoherente; code requiere comparación exacta.');
                }
                return $row;
            }
            // Existing numeric adapter lookup is independent of the graph repository cleanup.
            $legacyId = filter_var($graphCode, FILTER_VALIDATE_INT);
            if ($legacyId === false) {
                return null;
            }
        } else {
            $legacyId = $graphCode;
        }
        $row = $this->statement("SELECT $columns FROM graphs WHERE id = :id", ':id', $legacyId)->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** SQL fragments are fixed internal constants, never input from callers. */
    private function rows(string $table, string $columns, int $graphId): array
    {
        $rows = $this->statement(
            "SELECT $columns, sort_order FROM $table WHERE graph_id = :graph_id ORDER BY sort_order ASC",
            ':graph_id', $graphId,
        )->fetchAll(PDO::FETCH_ASSOC);
        $lastPosition = -1;
        foreach ($rows as &$row) {
            foreach (['id', 'node_id', 'edge_id', 'from_node_id', 'to_node_id', 'is_terminal', 'sort_order'] as $field) {
                if (array_key_exists($field, $row)) {
                    $row[$field] = $this->integer($row[$field], $field);
                }
            }
            if ($row['sort_order'] <= $lastPosition) {
                throw new InvalidGraphStructureException('Orden SQL inválido o duplicado.', ['table' => $table]);
            }
            $lastPosition = $row['sort_order'];
            unset($row['sort_order']);
        }
        unset($row);
        return $rows;
    }

    private function statement(string $sql, string $parameter, string|int $value): PDOStatement
    {
        $statement = $this->connection->prepare($sql);
        if ($statement === false
            || !$statement->bindValue($parameter, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR)
            || !$statement->execute()) {
            throw new LoaderInvalidArrayException(['reason' => 'sql_graph_read_failed']);
        }
        return $statement;
    }

    private function integer(mixed $value, string $field): int
    {
        if (is_string($value) && preg_match('/^-?(0|[1-9][0-9]*)$/D', $value) === 1) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (!is_int($value)) {
            throw new InvalidGraphStructureException('Valor entero SQL inválido.', ['field' => $field]);
        }
        return $value;
    }

    private function jsonArray(mixed $value, string $field, bool $nullable = false, bool $list = false): ?array
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new InvalidGraphStructureException('JSON SQL inválido.', ['field' => $field]);
            }
        }
        if (!is_array($value) || ($list && !array_is_list($value))) {
            throw new InvalidGraphStructureException('Estructura JSON SQL inválida.', ['field' => $field]);
        }
        return $value;
    }

    private function webhookRows(string $table, ?string $owner, int $graphId): array
    {
        $rows = $this->rows($table, ($owner === null ? '' : "$owner, ") . 'url, events, secret', $graphId);
        $result = [];
        foreach ($rows as $row) {
            $events = $this->jsonArray($row['events'], 'webhook.events', list: true);
            foreach ($events as $event) {
                if (!is_string($event) || $event === '') {
                    throw new InvalidGraphStructureException('Evento webhook SQL inválido.');
                }
            }
            $entry = ['url' => $row['url'], 'events' => $events, 'secret' => $row['secret']];
            if ($owner === null) {
                $result[] = $entry;
            } else {
                $result[$row[$owner]][] = $entry;
            }
        }
        return $result;
    }

    private function attachWebhooks(array $rows, array $indexed, string $owner): array
    {
        foreach ($rows as &$row) {
            if (array_key_exists($row['id'], $indexed)) {
                $row['webhooks'] = $indexed[$row['id']];
                unset($indexed[$row['id']]);
            }
        }
        unset($row);
        if ($indexed !== []) {
            throw new InvalidGraphStructureException('Webhook SQL con propietario inexistente.', ['field' => $owner]);
        }
        return $rows;
    }
}
