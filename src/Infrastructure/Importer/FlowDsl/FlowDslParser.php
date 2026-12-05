<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer\FlowDsl;

use DateTimeImmutable;
use ExecKernel\Exception\ImporterParseException;
use ExecKernel\Exception\MissingRootException;
use ExecKernel\Exception\MultipleRootsException;
use ExecKernel\Infrastructure\Importer\Factory\RuleFactory;
use ExecKernel\Infrastructure\Importer\TimeDslParser;

/** Recursive-descent parser of the one graph grammar; emits ArrayGraphLoader input. */
final class FlowDslParser
{
    private array $tokens = [];
    private int $at = 0;
    private string $source = '';
    private ?string $graphCode = null;

    public function __construct(
        private readonly TimeDslParser $timeParser = new TimeDslParser(),
        private readonly ?DateTimeImmutable $clock = null,
        private readonly RuleFactory $ruleFactory = new RuleFactory(),
    ) {
    }

    /** @return array<string,mixed> */
    public function parse(string $source): array
    {
        $this->source = $source;
        $this->at = 0;
        $this->graphCode = null;
        $this->tokens = (new FlowDslLexer())->tokenize($source);
        $this->expect('flow');
        $this->graphCode = $this->name();
        $this->expect('{');

        $p = [
            'graph_code' => $this->graphCode, 'graph_id' => null, 'root_node_id' => null,
            'graph_version' => null, 'dsl_version' => null, 'schema_version' => null,
            'default_lang' => null, 'allowed_langs' => [], 'version_tags' => [],
            'nodes' => [], 'edges' => [], 'metadata' => [], 'labels' => [],
            'conditions' => [], 'outputs' => [], 'webhooks' => [],
        ];
        $seen = [];
        $terminals = [];
        while (!$this->accept('}')) {
            $field = $this->atom();
            $this->unique($seen, $field);
            switch ($field) {
                case 'lang':
                    $p['allowed_langs'][] = $this->language();
                    while ($this->accept(',')) {
                        $p['allowed_langs'][] = $this->language();
                    }
                    break;
                case 'default_lang':
                    $p['default_lang'] = $this->accept('null') ? null : $this->language();
                    break;
                case 'graph_id':
                    $p['graph_id'] = $this->integer();
                    break;
                case 'version':
                case 'dsl_version':
                case 'schema_version':
                    $p[$field === 'version' ? 'graph_version' : $field] = $this->name();
                    break;
                case 'tags':
                    $p['version_tags'] = $this->arrayValue();
                    if (!array_is_list($p['version_tags'])) {
                        $this->fail('invalid_version_tags');
                    }
                    foreach ($p['version_tags'] as $tag) {
                        if (!in_array($tag, ['stable', 'draft', 'deprecated'], true)) {
                            $this->fail('invalid_version_tag');
                        }
                    }
                    break;
                case 'nodes':
                    $this->nodes($p);
                    break;
                case 'edges':
                    $this->edges($p);
                    break;
                case 'terminals':
                    $terminals = $this->terminals($p);
                    break;
                case 'webhooks':
                    $p['webhooks'] = $this->arrayValue();
                    break;
                case 'description':
                case 'default_context':
                    // Not represented in Graph. Never accept and discard a declaration.
                    $this->fail('unsupported_graph_field', $field);
                default:
                    $this->fail('unknown_flow_field', $field);
            }
            $this->accept(';');
        }
        if ($this->current()['kind'] !== 'eof') {
            $this->fail('trailing_input');
        }
        if ($p['root_node_id'] === null) {
            throw new MissingRootException();
        }
        if (!isset($seen['nodes'], $seen['edges'])) {
            $this->fail('missing_graph_block');
        }
        if (!isset($seen['default_lang'])) {
            $p['default_lang'] = $p['allowed_langs'][0] ?? null;
        }
        foreach ($terminals as $id => $_) {
            if (!array_key_exists($id, $p['nodes'])) {
                $this->fail('unknown_terminal_node');
            }
            $p['nodes'][$id]['is_terminal'] = true;
        }
        $p['nodes'] = array_values($p['nodes']);
        $p['edges'] = array_values($p['edges']);

        return $p;
    }

    private function nodes(array &$p): void
    {
        $this->expect('{');
        while (!$this->accept('}')) {
            $this->expect('node');
            $id = $this->integer();
            if (array_key_exists($id, $p['nodes'])) {
                $this->fail('duplicate_node');
            }
            $flags = [];
            while ($this->is('root') || $this->is('terminal')) {
                $flag = $this->atom();
                $this->unique($flags, $flag);
                if ($flag === 'root') {
                    if ($p['root_node_id'] !== null) {
                        throw new MultipleRootsException(2);
                    }
                    $p['root_node_id'] = $id;
                }
            }
            $node = ['id' => $id, 'is_terminal' => isset($flags['terminal'])];
            $langs = [];
            if ($this->accept('{')) {
                while (!$this->accept('}')) {
                    $field = $this->atom();
                    if ($field === 'meta') {
                        $lang = $this->language();
                        $this->unique($langs, $lang);
                        $row = $this->fields(['id'=>'int','title'=>'string','subtitle'=>'nullable_string','description'=>'nullable_string','extras'=>'nullable_array']);
                        if (!array_key_exists('title', $row)) {
                            $this->fail('missing_metadata_title');
                        }
                        $p['metadata'][] = ['node_id'=>$id,'lang'=>$lang] + $row;
                    } elseif ($field === 'webhooks' && !array_key_exists('webhooks', $node)) {
                        $node['webhooks'] = $this->arrayValue();
                    } else {
                        $this->fail('unknown_or_duplicate_node_field', $field);
                    }
                    $this->accept(';');
                }
            }
            $p['nodes'][$id] = $node;
        }
    }

    private function edges(array &$p): void
    {
        $this->expect('{');
        while (!$this->accept('}')) {
            $this->expect('edge');
            $id = $this->integer();
            if (array_key_exists($id, $p['edges'])) {
                $this->fail('duplicate_edge');
            }
            $this->expect(':');
            $from = $this->integer();
            $this->expect('->');
            $to = $this->integer();
            $edge = ['id'=>$id,'from'=>$from,'to'=>$to];
            $langs = [];
            $this->expect('{');
            while (!$this->accept('}')) {
                $field = $this->atom();
                if ($field === 'label') {
                    $lang = $this->language();
                    $this->unique($langs, $lang);
                    $row = ['edge_id'=>$id,'lang'=>$lang,'text'=>$this->string()];
                    if ($this->is('{')) {
                        $row += $this->fields(['description'=>'nullable_string','extras'=>'nullable_array']);
                    }
                    $p['labels'][] = $row;
                } elseif ($field === 'when') {
                    foreach ($this->condition() as $rule) {
                        $p['conditions'][] = ['edge_id'=>$id] + $rule;
                    }
                } elseif ($field === 'webhooks' && !array_key_exists('webhooks', $edge)) {
                    $edge['webhooks'] = $this->arrayValue();
                } else {
                    $this->fail('unknown_or_duplicate_edge_field', $field);
                }
                $this->accept(';');
            }
            $p['edges'][$id] = $edge;
        }
    }

    /** @return list<array<string,mixed>> */
    private function condition(): array
    {
        $name = $this->atom();
        if ($name === 'time' && $this->is('{')) {
            $start = $this->current()['end'];
            $this->expect('{');
            while (!$this->is('}')) {
                if ($this->current()['kind'] === 'eof' || $this->is('{')) {
                    $this->fail('invalid_time_block');
                }
                $this->at++;
            }
            $end = $this->current()['offset'];
            $this->expect('}');
            $body = substr($this->source, $start, $end - $start);
            $compiled = $this->timeParser->compileInline('time {' . $body . '}', $this->clock?->format('Y-m-d'));
            if ($compiled === null || $compiled === []) {
                $this->fail('empty_time_block');
            }
            $result = [];
            foreach ($compiled as $rule) {
                $result[] = $this->ruleFactory->create($rule)->toArray();
            }
            return $result;
        }

        // Full representation of every declarative rule, including typed params and version.
        if ($name === 'condition') {
            $ruleName = $this->name();
            $fields = $this->fields(['params'=>'array','version'=>'nullable_string']);
            return [['rule'=>$ruleName,'params'=>$fields['params'] ?? []] + (isset($fields['version']) ? ['version'=>$fields['version']] : [])];
        }

        if ($name === 'visited_node') {
            return [['rule'=>'visited_node','params'=>['nodeId'=>$this->integer()]]];
        }
        if ($name === 'context_value') {
            $key = $this->name();
            $operator = $this->current()['value'];
            if (!in_array($operator, ['==','!=','>','<','>=','<=','in','not_in','exists','not_exists'], true)
                || $this->current()['kind'] === 'string') {
                $this->fail('invalid_context_operator');
            }
            $this->at++;
            return [['rule'=>'context_value','params'=>[
                'key'=>$key, 'operator'=>$operator,
                'value'=>in_array($operator, ['exists','not_exists'], true) ? null : $this->value(),
            ]]];
        }
        if ($name === 'rule') {
            return [['rule'=>'custom_rule','params'=>['handler'=>$this->string()]]];
        }
        $this->fail('rule_block_required');
    }

    /** @return array<int,true> */
    private function terminals(array &$p): array
    {
        $marked = [];
        $this->expect('{');
        while (!$this->accept('}')) {
            $this->expect('terminal');
            $id = $this->integer();
            if (isset($marked[$id])) {
                $this->fail('duplicate_terminal_block');
            }
            $marked[$id] = true;
            $this->expect('{');
            while (!$this->accept('}')) {
                $this->expect('output');
                $type = $this->name();
                $row = $this->fields(['lang'=>'language','url'=>'nullable_string','content'=>'nullable_string','label'=>'nullable_string','open_behavior'=>'nullable_string','value'=>'string']);
                if (array_key_exists('value', $row)) {
                    $target = match ($type) {
                        'url', 'redirect' => 'url',
                        'content' => 'content',
                        default => $this->fail('ambiguous_output_value'),
                    };
                    if (array_key_exists($target, $row)) {
                        $this->fail('duplicate_output_value');
                    }
                    $row[$target] = $row['value'];
                    unset($row['value']);
                }
                $p['outputs'][] = ['node_id'=>$id,'type'=>$type] + $row;
            }
        }
        return $marked;
    }

    private function fields(array $types): array
    {
        $this->expect('{');
        $result = [];
        $seen = [];
        while (!$this->accept('}')) {
            $field = $this->atom();
            $this->unique($seen, $field);
            if (!isset($types[$field])) {
                $this->fail('unknown_field', $field);
            }
            $result[$field] = match ($types[$field]) {
                'int' => $this->integer(),
                'string' => $this->string(),
                'language' => $this->language(),
                'array' => $this->arrayValue(),
                'nullable_string' => $this->accept('null') ? null : $this->string(),
                'nullable_array' => $this->accept('null') ? null : $this->arrayValue(),
            };
            $this->accept(';');
        }
        return $result;
    }

    private function arrayValue(): array
    {
        $value = $this->value();
        if (!is_array($value)) {
            $this->fail('expected_array_or_map');
        }
        return $value;
    }

    private function value(int $depth = 0): mixed
    {
        if ($depth > 64) {
            $this->fail('value_nesting_limit');
        }
        if ($this->accept('[')) {
            $items = [];
            if (!$this->accept(']')) {
                do {
                    $items[] = $this->value($depth + 1);
                } while ($this->accept(','));
                $this->expect(']');
            }
            return $items;
        }
        if ($this->accept('{')) {
            $items = [];
            if (!$this->accept('}')) {
                do {
                    $key = $this->name();
                    if (array_key_exists($key, $items)) {
                        $this->fail('duplicate_map_key');
                    }
                    $this->expect(':');
                    $items[$key] = $this->value($depth + 1);
                } while ($this->accept(','));
                $this->expect('}');
            }
            return $items;
        }
        if ($this->current()['kind'] === 'string') {
            return $this->string();
        }
        $token = $this->atom();
        if (in_array($token, ['true','false','null'], true)) {
            return match ($token) {'true'=>true,'false'=>false,'null'=>null};
        }
        if (preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/D', $token) === 1) {
            $number = json_decode($token, true);
            if ((!is_int($number) && !is_float($number)) || (is_float($number) && !is_finite($number))
                || (is_float($number) && !strpbrk($token, '.eE'))) {
                $this->fail('numeric_value_out_of_range');
            }
            return $number;
        }
        $this->fail('invalid_literal');
    }

    private function integer(): int
    {
        $token = $this->atom();
        $value = preg_match('/^-?(?:0|[1-9]\d*)$/D', $token) === 1 ? json_decode($token, true) : null;
        if (!is_int($value)) {
            $this->fail('expected_integer');
        }
        return $value;
    }

    private function language(): string
    {
        // Keep the same field-specific language validation as the other loaders.
        // Metadata/labels have a stricter language contract than configuration strings.
        return $this->name();
    }

    private function unique(array &$seen, string $key): void
    {
        if (isset($seen[$key])) {
            $this->fail('duplicate_declaration', $key);
        }
        $seen[$key] = true;
    }

    private function name(): string
    {
        return $this->current()['kind'] === 'string' ? $this->string() : $this->atom();
    }

    private function atom(): string
    {
        if ($this->current()['kind'] !== 'atom') {
            $this->fail('expected_identifier');
        }
        return $this->tokens[$this->at++]['value'];
    }

    private function string(): string
    {
        if ($this->current()['kind'] !== 'string') {
            $this->fail('expected_string');
        }
        return $this->tokens[$this->at++]['value'];
    }

    private function current(): array
    {
        return $this->tokens[$this->at];
    }

    private function is(string $value): bool
    {
        $token = $this->current();
        return $token['kind'] !== 'string' && $token['kind'] !== 'eof' && $token['value'] === $value;
    }

    private function accept(string $value): bool
    {
        if (!$this->is($value)) {
            return false;
        }
        $this->at++;
        return true;
    }

    private function expect(string $value): void
    {
        if (!$this->accept($value)) {
            $this->fail('expected_token', $value);
        }
    }

    private function fail(string $reason, ?string $expected = null): never
    {
        $token = $this->current();
        throw new ImporterParseException([
            'format'=>'flowdsl','graph_code'=>$this->graphCode,'reason'=>$reason,
            'line'=>$token['line'],'column'=>$token['column'],'expected'=>$expected,
        ]);
    }
}
