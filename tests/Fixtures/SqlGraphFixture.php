<?php

declare(strict_types=1);

/** Shared fixture for the real SQL read contract; not a production graph writer. */
final class SqlGraphFixture
{
    public static function richPayload(): array
    {
        return [
            'graph_code'=>'repo-roundtrip','graph_id'=>42,'root_node_id'=>20,
            'graph_version'=>'1.2.3','dsl_version'=>'1.0','schema_version'=>'1.0',
            'default_lang'=>'es','allowed_langs'=>['en','es'],
            'nodes'=>[
                ['id'=>5,'is_terminal'=>false],
                ['id'=>20,'is_terminal'=>false,'webhooks'=>[
                    ['url'=>'https://example.test/node-a','events'=>['node.enter'],'secret'=>'only-test'],
                    ['url'=>'https://example.test/node-b','events'=>['node.leave']],
                ]],
                ['id'=>90,'is_terminal'=>true],
                ['id'=>70,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>305,'from'=>20,'to'=>90,'webhooks'=>[
                    ['url'=>'https://example.test/edge-b','events'=>['edge.chosen']],
                    ['url'=>'https://example.test/edge-a','events'=>['edge.chosen']],
                ]],
                ['id'=>101,'from'=>20,'to'=>5],
                ['id'=>77,'from'=>5,'to'=>20],
                ['id'=>400,'from'=>5,'to'=>70],
            ],
            'metadata'=>[
                ['id'=>907,'node_id'=>20,'lang'=>'en','title'=>'Start','description'=>"line\nbreak",'extras'=>['typed'=>[3.0,true,null,['nested'=>'ñ']]]],
                ['id'=>3,'node_id'=>20,'lang'=>'es','title'=>'Inicio','subtitle'=>'Sub'],
                ['id'=>99,'node_id'=>5,'lang'=>'es','title'=>'Paso'],
            ],
            'labels'=>[
                ['edge_id'=>305,'lang'=>'en','text'=>'Finish','description'=>'Description','extras'=>['count'=>3.0,'flag'=>false]],
                ['edge_id'=>305,'lang'=>'es','text'=>'Terminar'],
                ['edge_id'=>101,'lang'=>'es','text'=>'Continuar'],
            ],
            'conditions'=>[
                ['edge_id'=>101,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18],'version'=>'1.0.0'],
                ['edge_id'=>101,'rule'=>'custom_rule','params'=>['handler'=>'audit_handler','options'=>['x'=>3.0,'y'=>false]]],
                ['edge_id'=>77,'rule'=>'visited_node','params'=>['nodeId'=>20]],
            ],
            'outputs'=>[
                ['node_id'=>90,'type'=>'mixed','url'=>'https://example.test/out','content'=>'<p>Salida</p>','lang'=>'es','open_behavior'=>'new_tab'],
                ['node_id'=>90,'type'=>'content','content'=>'Done','label'=>'Finish','lang'=>'en'],
            ],
            'webhooks'=>[
                ['url'=>'https://example.test/first','events'=>['terminal.reached'],'secret'=>'only-test'],
                ['url'=>'https://example.test/second','events'=>['node.enter']],
            ],
        ];
    }

    public static function createSchema(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = file_get_contents(__DIR__ . '/../../Infrastructure/Repository/schema/' . $driver . '.sql');
        if ($sql === false) {
            throw new RuntimeException('Missing test SQL schema.');
        }
        foreach (explode(';', $sql) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }

    /** Insert records in reverse physical order, preserving their declared positions. */
    public static function insertPayload(PDO $pdo, array $p): void
    {
        $id = $p['graph_id'];
        self::insert($pdo, 'graphs', [
            'id' => $id, 'code' => $p['graph_code'], 'root_node_id' => $p['root_node_id'],
            'graph_version' => $p['graph_version'] ?? null,
            'dsl_version' => $p['dsl_version'] ?? null,
            'schema_version' => $p['schema_version'] ?? null,
            'default_lang' => $p['default_lang'] ?? null,
            'allowed_langs' => self::json($p['allowed_langs'] ?? null),
        ]);
        $map = [
            'nodes'=>'graph_nodes', 'edges'=>'graph_edges', 'labels'=>'graph_edge_labels',
            'metadata'=>'graph_node_metadata', 'outputs'=>'graph_terminal_outputs',
            'conditions'=>'graph_edge_conditions', 'webhooks'=>'graph_webhooks',
        ];
        foreach ($map as $section => $table) {
            $rows = array_values($p[$section] ?? []);
            foreach (array_reverse($rows, true) as $position => $row) {
                if ($section === 'nodes') {
                    unset($row['webhooks']);
                    $row['is_terminal'] = (int) $row['is_terminal'];
                }
                if ($section === 'edges') {
                    unset($row['webhooks']);
                    $row['from_node_id'] = $row['from'];
                    $row['to_node_id'] = $row['to'];
                    unset($row['from'], $row['to']);
                }
                foreach (['extras','params','events'] as $field) {
                    if (array_key_exists($field,$row)) {
                        $row[$field] = self::json($row[$field]);
                    }
                }
                self::insert($pdo, $table, ['graph_id'=>$id,'sort_order'=>$position]+$row);
            }
        }
        // Preserve per-owner webhook order, independently of insertion order.
        foreach (['graph_node_webhooks'=>$p['nodes'], 'graph_edge_webhooks'=>$p['edges']] as $table=>$owners) {
            $rows = [];
            $field = $table === 'graph_node_webhooks' ? 'node_id' : 'edge_id';
            foreach ($owners as $owner) {
                foreach ($owner['webhooks'] ?? [] as $webhook) {
                    $rows[] = [$field=>$owner['id']] + $webhook;
                }
            }
            foreach (array_reverse($rows, true) as $position=>$row) {
                $row['events'] = self::json($row['events']);
                self::insert($pdo,$table,['graph_id'=>$id,'sort_order'=>$position]+$row);
            }
        }
    }

    private static function json(mixed $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function insert(PDO $pdo, string $table, array $row): void
    {
        $columns = implode(', ',array_keys($row));
        $placeholders = implode(', ',array_fill(0,count($row),'?'));
        $statement = $pdo->prepare("INSERT INTO $table ($columns) VALUES ($placeholders)");
        foreach (array_values($row) as $i=>$value) {
            $statement->bindValue($i+1,$value,match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();
    }
}

final class GraphAuditCountingPdo extends PDO
{
    public int $selectCount = 0;
    public ?Closure $beforeSelect = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query,'SELECT ')) {
            ++$this->selectCount;
            if ($this->beforeSelect !== null) {
                ($this->beforeSelect)($query);
            }
        }
        return parent::prepare($query,$options);
    }
}
