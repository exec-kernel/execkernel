<?php

declare(strict_types=1);

namespace ExecKernel\Infrastructure\Importer;

use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Domain\Versioning\CompatibilityMatrixLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\InvalidTerminalError;
use ExecKernel\Exception\MermaidSyntaxError;
use ExecKernel\Exception\MissingRootError;
use ExecKernel\Exception\UnknownNodeError;
use ExecKernel\Exception\TimeDslException;
use ExecKernel\Exception\VersionCompatibilityException;
use ExecKernel\Infrastructure\Importer\TimeDslParser;
use ExecKernel\Infrastructure\Exporter\MermaidExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslParser;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Mermaid\MermaidDocument;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

final class MermaidImporter
{
    private const DEPRECATION_WARNING_CODE = 'EK-WARN-033';

    /** @var array<string, int> */
    private array $lastIdMap = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $warnings = [];

    private readonly CompatibilityMatrix $compatibilityMatrix;

    public function __construct(
        private readonly string $engineVersion,
        private readonly bool $generateDsl = false,
        private readonly TimeDslParser $timeDslParser = new TimeDslParser(),
        /**
         * @var string[]|null
         */
        private readonly ?array $allowedCustomHandlers = null,
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
        ?CompatibilityMatrixLoaderInterface $compatibilityMatrixLoader = null,
        ?CompatibilityMatrix $compatibilityMatrix = null,
        private readonly ?string $schemaVersion = null,
        private readonly ?string $sdkVersion = null,
    )
    {
        $loader = $compatibilityMatrixLoader ?? new CompatibilityMatrixLoader();
        $this->compatibilityMatrix = $compatibilityMatrix ?? new CompatibilityMatrix($loader);
    }

    /**
     * @return array<string, mixed>
     */
    public function import(string $diagram): array
    {
        $this->warnings = [];
        $this->lastIdMap = [];
        $lines = preg_split('/\r?\n/', $diagram) ?: [];

        $rich = MermaidDocument::extract($lines);
        if ($rich !== null) {
            return $this->importRich($rich);
        }

        [$headerIndex, $orientation] = $this->locateHeader($lines, $diagram);

        $flowCode = null;
        $langs = [];
        $rootKey = null;
        $terminalKeys = [];
        $nodeMetaEntries = [];
        $terminalOutputs = [];
        $edgeConditions = [];
        $graphVersion = null;
        $dslVersion = null;
        $nodes = [];
        $nodeOrder = [];
        $edges = [];
        $timeBlocks = [];

        $lineCount = count($lines);
        for ($i = $headerIndex + 1; $i < $lineCount; $i++) {
            $rawLine = $lines[$i];
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '%%')) {
                $commentBody = ltrim(substr($line, 2));
                if ($this->timeDslParser->isBlockStart($commentBody)) {
                    [$blockLines, $i] = $this->extractTimeBlock($lines, $i, true);
                    $timeBlocks = array_merge($timeBlocks, $this->timeDslParser->compile($blockLines));
                    continue;
                }

                $this->parseHeaderComment(
                    $line,
                    $flowCode,
                    $langs,
                    $rootKey,
                    $terminalKeys,
                    $nodeMetaEntries,
                    $terminalOutputs,
                    $edgeConditions,
                    $graphVersion,
                    $dslVersion,
                );
                continue;
            }

            if ($this->timeDslParser->isBlockStart($line)) {
                [$blockLines, $i] = $this->extractTimeBlock($lines, $i, false);
                $timeBlocks = array_merge($timeBlocks, $this->timeDslParser->compile($blockLines));
                continue;
            }

            if (str_contains($line, '-->')) {
                $edge = $this->parseEdgeLine($line, $i + 1);
                $this->registerNode($nodes, $nodeOrder, $edge['from']);
                $this->registerNode($nodes, $nodeOrder, $edge['to']);
                $edges[] = $edge;
                continue;
            }

            $node = $this->parseNodeToken($line, $i + 1);
            $this->registerNode($nodes, $nodeOrder, $node);
        }

        if ($langs === []) {
            throw new MermaidSyntaxError([
                'reason' => 'missing_languages',
            ]);
        }

        $rootKey = $this->resolveRoot($rootKey, $nodeOrder, $diagram);
        $this->applyTerminalFlags($nodes, $terminalKeys, $terminalOutputs);

        $primaryLang = $langs[0];
        $this->lastIdMap = $this->buildIdMap($nodeOrder);

        $this->assertStrictVersions($graphVersion, $dslVersion, $this->schemaVersion, $flowCode ?? 'mermaid_flow');
        $this->warnDeprecatedModelVersion($dslVersion, $flowCode ?? 'mermaid_flow');
        $this->warnDeprecatedSchemaVersion($this->schemaVersion, $flowCode ?? 'mermaid_flow');

        $nodesPayload = [];
        foreach ($nodeOrder as $nodeKey) {
            $node = $nodes[$nodeKey];
            $nodesPayload[] = [
                'id' => $this->lastIdMap[$nodeKey],
                'is_terminal' => $node['is_terminal'] ?? false,
            ];
        }

        $metadata = $this->buildMetadata($nodes, $nodeOrder, $nodeMetaEntries, $primaryLang);

        $edgesPayload = [];
        $labelsPayload = [];
        $edgeId = 1;
        $edgeKeyMap = [];
        foreach ($edges as $edge) {
            $fromKey = $edge['from']['key'];
            $toKey = $edge['to']['key'];
            if (!array_key_exists($fromKey, $this->lastIdMap) || !array_key_exists($toKey, $this->lastIdMap)) {
                throw new UnknownNodeError([
                    'edge' => $edge,
                ]);
            }

            $edgesPayload[] = [
                'id' => $edgeId,
                'from' => $this->lastIdMap[$fromKey],
                'to' => $this->lastIdMap[$toKey],
            ];

            $edgeKeyMap[$this->edgeKey($fromKey, $toKey, $edgeId)] = $edgeId;

            $label = $edge['label'];
            if ($label !== null && $label !== '') {
                $labelsPayload[] = [
                    'edge_id' => $edgeId,
                    'lang' => $primaryLang,
                    'text' => $label,
                ];
            }

            $edgeId++;
        }

        $conditionsPayload = $this->buildConditions($edgeConditions, $edgeKeyMap, $primaryLang, $timeBlocks);

        $outputsPayload = $this->buildOutputs($terminalOutputs);

        $result = [
            'graph_id' => 1,
            'graph_code' => $flowCode ?? 'mermaid_flow',
            'orientation' => $orientation,
            'nodes' => $nodesPayload,
            'edges' => $edgesPayload,
            'labels' => $labelsPayload,
            'metadata' => $metadata,
            'outputs' => $outputsPayload,
            'conditions' => $conditionsPayload,
            'graph_version' => $graphVersion,
            'dsl_version' => $dslVersion,
            'engine_version' => $this->engineVersion,
            'schema_version' => $this->schemaVersion,
            'sdk_version' => $this->sdkVersion,
            'default_lang' => $primaryLang,
            'allowed_langs' => $langs,
            'mermaid_id_map' => $this->lastIdMap,
            'root' => $rootKey,
            'root_node_id' => $this->lastIdMap[$rootKey],
            'warnings' => $this->warnings,
        ];

        $result = $this->canonicalizePayload($result);
        $this->validatePayload($result);

        if ($this->generateDsl) {
            $graph = (new ArrayGraphLoader(
                payload: $result,
                allowedCustomHandlers: $this->allowedCustomHandlers,
                engineVersion: $this->engineVersion,
                compatibilityMode: $this->compatibilityMode,
            ))->load($result['graph_code']);
            $result['dsl'] = (new FlowDslExporter())->export($graph);
        }

        return $result;
    }

    /**
     * @param array{dsl:string,lang:?string,projection:string,orientation:string} $document
     * @return array<string,mixed>
     */
    private function importRich(array $document): array
    {
        $payload = (new FlowDslParser($this->timeDslParser))->parse($document['dsl']);
        $code = $payload['graph_code'];
        if ($this->schemaVersion !== null && $this->schemaVersion !== $payload['schema_version']) {
            throw new MermaidSyntaxError(['reason' => 'rich_schema_version_mismatch']);
        }
        $this->assertStrictVersions($payload['graph_version'], $payload['dsl_version'], $payload['schema_version'], $code);
        $this->warnDeprecatedModelVersion($payload['dsl_version'], $code);
        $this->warnDeprecatedSchemaVersion($payload['schema_version'], $code);

        $graph = (new ArrayGraphLoader(
            payload: $payload,
            allowedCustomHandlers: $this->allowedCustomHandlers,
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
        ))->load($code);
        $expected = (new MermaidExporter())->export($graph, lang: $document['lang'], orientation: $document['orientation']);
        if (MermaidDocument::normalizedProjection($expected) !== $document['projection']) {
            throw new MermaidSyntaxError(['reason' => 'rich_projection_mismatch']);
        }

        foreach ($graph->nodesById as $id => $node) {
            $this->lastIdMap[MermaidExporter::nodeKey($id)] = $id;
        }
        $payload['orientation'] = $document['orientation'];
        $payload['engine_version'] = $this->engineVersion;
        $payload['sdk_version'] = $this->sdkVersion;
        $payload['mermaid_id_map'] = $this->lastIdMap;
        $payload['root'] = MermaidExporter::nodeKey($graph->rootNodeId);
        $payload['warnings'] = $this->warnings;
        if ($this->generateDsl) {
            $payload['dsl'] = (new FlowDslExporter())->export($graph);
        }

        return $payload;
    }

    /**
     * @return array<string, int>
     */
    public function lastIdMap(): array
    {
        return $this->lastIdMap;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param string[] $lines
     * @return array{0: int, 1: string}
     */
    private function locateHeader(array $lines, string $diagram): array
    {
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '%%')) {
                continue;
            }
            if (preg_match('/^flowchart\s+(TD|LR)\b/', $trimmed, $matches) !== 1) {
                throw new MermaidSyntaxError([
                    'line' => $index + 1,
                    'content' => $trimmed,
                ]);
            }

            return [$index, $matches[1]];
        }

        throw new MermaidSyntaxError([
            'diagram' => $diagram,
        ]);
    }

    private function resolveRoot(?string $rootKey, array $nodeOrder, string $diagram): string
    {
        if ($rootKey !== null) {
            if (!in_array($rootKey, $nodeOrder, true)) {
                throw new MissingRootError([
                    'node' => $rootKey,
                ]);
            }

            return $rootKey;
        }

        throw new MissingRootError(['reason' => 'missing_explicit_root']);
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param string[] $terminalKeys
     * @param array<int, array{node: string}> $terminalOutputs
     */
    private function applyTerminalFlags(array &$nodes, array $terminalKeys, array $terminalOutputs): void
    {
        foreach ($terminalOutputs as $terminalOutput) {
            $nodeKey = $terminalOutput['node'];
            if (!array_key_exists($nodeKey, $nodes)) {
                throw new InvalidTerminalError([
                    'node' => $nodeKey,
                ]);
            }
            $nodes[$nodeKey]['is_terminal'] = true;
        }

        foreach ($terminalKeys as $terminalKey) {
            if (!array_key_exists($terminalKey, $nodes)) {
                throw new InvalidTerminalError([
                    'node' => $terminalKey,
                ]);
            }
            $nodes[$terminalKey]['is_terminal'] = true;
        }
    }

    /**
     * @param array<string, mixed> $nodes
     * @param string[] $nodeOrder
     * @param array<string, mixed> $node
     */
    private function registerNode(array &$nodes, array &$nodeOrder, array $node): void
    {
        $key = $node['key'];
        if (!array_key_exists($key, $nodes)) {
            $nodes[$key] = [
                'text' => $node['text'],
                'is_terminal' => $node['is_terminal'],
            ];
            $nodeOrder[] = $key;
            return;
        }

        if ($nodes[$key]['text'] === null && $node['text'] !== null) {
            $nodes[$key]['text'] = $node['text'];
        }

        if ($node['is_terminal'] === true) {
            $nodes[$key]['is_terminal'] = true;
        }
    }

    /**
     * @param string[] $nodeOrder
     * @return array<string, int>
     */
    private function buildIdMap(array $nodeOrder): array
    {
        $idMap = [];
        $id = 1;
        foreach ($nodeOrder as $nodeKey) {
            $idMap[$nodeKey] = $id++;
        }

        return $idMap;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param string[] $nodeOrder
     * @param array<int, array{node: string, lang: ?string, title: ?string, subtitle: ?string, description: ?string}> $nodeMetaEntries
     * @return array<int, array<string, mixed>>
     */
    private function buildMetadata(array $nodes, array $nodeOrder, array $nodeMetaEntries, string $primaryLang): array
    {
        $metadataByNode = [];
        foreach ($nodeOrder as $nodeKey) {
            $node = $nodes[$nodeKey];
            $title = $node['text'] ?? $nodeKey;
            $metadataByNode[$nodeKey][$primaryLang] = [
                'title' => $title,
                'subtitle' => null,
                'description' => null,
            ];
        }

        foreach ($nodeMetaEntries as $entry) {
            $nodeKey = $entry['node'];
            if (!array_key_exists($nodeKey, $nodes)) {
                throw new UnknownNodeError([
                    'node' => $nodeKey,
                    'source' => 'node_meta',
                ]);
            }

            $lang = $entry['lang'] ?? $primaryLang;
            $baseTitle = $nodes[$nodeKey]['text'] ?? $nodeKey;
            $current = $metadataByNode[$nodeKey][$lang] ?? [
                'title' => $baseTitle,
                'subtitle' => null,
                'description' => null,
            ];

            $metadataByNode[$nodeKey][$lang] = [
                'title' => $entry['title'] ?? $current['title'] ?? $baseTitle,
                'subtitle' => $entry['subtitle'] ?? $current['subtitle'],
                'description' => $entry['description'] ?? $current['description'],
            ];
        }

        $metadata = [];
        $metadataId = 1;
        foreach ($nodeOrder as $nodeKey) {
            $entries = $metadataByNode[$nodeKey] ?? [];
            foreach ($entries as $lang => $entry) {
                $metadata[] = [
                    'id' => $metadataId++,
                    'node_id' => $this->lastIdMap[$nodeKey],
                    'lang' => $lang,
                    'title' => $entry['title'],
                    'subtitle' => $entry['subtitle'],
                    'description' => $entry['description'],
                ];
            }
        }

        return $metadata;
    }

    /**
     * @param array<int, array{node: string, type: ?string, lang: ?string, value: ?string, url: ?string, label: ?string, open_behavior: ?string}> $terminalOutputs
     * @return array<int, array<string, mixed>>
     */
    private function buildOutputs(array $terminalOutputs): array
    {
        $outputsPayload = [];
        foreach ($terminalOutputs as $terminalOutput) {
            $nodeKey = $terminalOutput['node'];
            if (!array_key_exists($nodeKey, $this->lastIdMap)) {
                throw new InvalidTerminalError([
                    'node' => $nodeKey,
                ]);
            }

            $type = $terminalOutput['type'];
            if (!is_string($type) || $type === '') {
                continue;
            }

            $entry = [
                'node_id' => $this->lastIdMap[$nodeKey],
                'type' => $type,
            ];

            $value = $terminalOutput['value'];
            $url = $terminalOutput['url'];
            if (is_string($url) && $url !== '') {
                $entry['url'] = $url;
            }

            if (is_string($value) && $value !== '') {
                if (in_array($type, ['url', 'redirect'], true) && !array_key_exists('url', $entry)) {
                    $entry['url'] = $value;
                } else {
                    $entry['content'] = $value;
                }
            }

            if (is_string($terminalOutput['label'])) {
                $entry['label'] = $terminalOutput['label'];
            }

            if (is_string($terminalOutput['open_behavior'])) {
                $entry['open_behavior'] = $terminalOutput['open_behavior'];
            }

            if (is_string($terminalOutput['lang'])) {
                $entry['lang'] = $terminalOutput['lang'];
            }

            $outputsPayload[] = $entry;
        }

        return $outputsPayload;
    }

    /**
     * @param array<int, array{from: string, to: string, raw: string}> $edgeConditions
     * @param array<string, int> $edgeKeyMap
     * @return array<int, array<string, mixed>>
     */
    private function buildConditions(array $edgeConditions, array $edgeKeyMap, string $primaryLang, array $timeBlocks): array
    {
        $conditions = [];
        $edgeIds = array_values($edgeKeyMap);

        foreach ($edgeConditions as $condition) {
            $key = $this->edgeKey($condition['from'], $condition['to'], null);
            $edgeId = null;
            foreach ($edgeKeyMap as $edgeKey => $id) {
                if (str_starts_with($edgeKey, $key)) {
                    $edgeId = $id;
                    break;
                }
            }

            if ($edgeId === null) {
                throw new UnknownNodeError([
                    'edge' => $condition,
                ]);
            }

            $parsedRules = $this->parseConditionExpression($condition['raw']);

            foreach ($parsedRules as $parsed) {
                $normalized = $this->normalizeCondition($parsed, $primaryLang, $edgeId);

                $conditions[] = [
                    'edge_id' => $edgeId,
                    'rule' => $normalized['rule'],
                    'params' => $normalized['params'],
                ];
            }
        }

        foreach ($timeBlocks as $block) {
            $edgeId = $block['edge_id'] ?? null;
            if (!is_int($edgeId) || !in_array($edgeId, $edgeIds, true)) {
                throw new UnknownNodeError([
                    'edge' => $edgeId,
                    'reason' => 'time_dsl_edge_not_found',
                ]);
            }

            $rules = $block['rules'] ?? [];
            foreach ($rules as $parsedRule) {
                $normalized = $this->normalizeCondition($parsedRule, $primaryLang, $edgeId);
                $conditions[] = [
                    'edge_id' => $edgeId,
                    'rule' => $normalized['rule'],
                    'params' => $normalized['params'],
                ];
            }
        }

        return $conditions;
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array{rule: string, params: array<string, mixed>}
     */
    private function normalizeCondition(array $parsed, string $primaryLang, int $edgeId): array
    {
        $type = $parsed['type'] ?? '';

        if ($type === 'context_value') {
            $field = $parsed['field'] ?? null;
            $operator = $parsed['operator'] ?? null;

            if (!is_string($field) || $field === '' || !is_string($operator) || $operator === '') {
                throw new UnknownNodeError([
                    'edge' => $edgeId,
                    'reason' => 'invalid_context_condition',
                ]);
            }

            return [
                'rule' => 'context_value',
                'params' => [
                    'key' => $field,
                    'op' => $operator,
                    'value' => $parsed['value'] ?? null,
                ],
            ];
        }

        if ($type === 'visited_node') {
            $nodeKey = $parsed['node'] ?? null;
            if (!is_string($nodeKey) || $nodeKey === '' || !array_key_exists($nodeKey, $this->lastIdMap)) {
                throw new UnknownNodeError([
                    'edge' => $edgeId,
                    'reason' => 'invalid_visited_node_condition',
                    'node' => $nodeKey,
                ]);
            }

            return [
                'rule' => 'visited_node',
                'params' => [
                    'node_id' => $this->lastIdMap[$nodeKey],
                ],
            ];
        }

        if (in_array($type, ['time_window', 'absolute'], true)) {
            unset($parsed['type']);

            return [
                'rule' => $type,
                'params' => $parsed,
            ];
        }

        if ($type === 'cron') {
            $expression = $parsed['expression'] ?? null;
            if (!is_string($expression) || $expression === '') {
                throw new UnknownNodeError([
                    'edge' => $edgeId,
                    'reason' => 'invalid_cron_condition',
                ]);
            }

            return [
                'rule' => 'cron',
                'params' => [
                    'expression' => $expression,
                ],
            ];
        }

        return [
            'rule' => 'custom_rule',
            'params' => [
                'value' => $parsed['value'] ?? $parsed['raw'] ?? ($parsed['type'] ?? ''),
                'lang' => $primaryLang,
            ],
        ];
    }

    /**
     * @param string[] $lines
     * @return array{0: string[], 1: int}
     */
    private function extractTimeBlock(array $lines, int $startIndex, bool $isComment): array
    {
        $blockLines = [];
        $lineCount = count($lines);
        $inComment = false;
        $inQuote = false;

        for ($j = $startIndex; $j < $lineCount; $j++) {
            $current = trim($lines[$j]);
            if ($isComment && $current !== '' && !str_starts_with($current, '%%')) {
                throw TimeDslException::fromReason('missing_block_closure');
            }
            $content = $isComment ? ltrim(substr($current, 2)) : $current;
            $blockLines[] = $content;
            // Ignore braces in DSL comments and quoted cron expressions.
            // The compiler still validates the whole closing line, including
            // any trailing text after the delimiter.
            for ($k = 0, $length = strlen($content); $k < $length; ++$k) {
                $pair = substr($content, $k, 2);
                if ($inComment) {
                    if ($pair === '*/') {
                        $inComment = false;
                        ++$k;
                    }
                    continue;
                }
                if ($content[$k] === '"') {
                    $inQuote = !$inQuote;
                    continue;
                }
                if ($inQuote) {
                    continue;
                }
                if ($pair === '//') {
                    break;
                }
                if ($pair === '/*') {
                    $inComment = true;
                    ++$k;
                    continue;
                }
                if ($content[$k] === '}') {
                    return [$blockLines, $j];
                }
            }
        }

        throw TimeDslException::fromReason('unterminated_time_block');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseConditionExpression(string $expression): array
    {
        $timeRules = $this->timeDslParser->compileInline($expression);
        if ($timeRules !== null) {
            return $timeRules;
        }

        if (preg_match('/^context_value\s+(\w+)\s*(==|!=|>=|<=|>|<|in|not_in)\s+"?(.+?)"?$/', $expression, $matches) === 1) {
            return [[
                'type' => 'context_value',
                'field' => $matches[1],
                'operator' => $matches[2],
                'value' => $matches[3],
            ]];
        }

        if (preg_match('/^visited_node\s+(\w+)$/', $expression, $matches) === 1) {
            return [[
                'type' => 'visited_node',
                'operator' => '==',
                'node' => $matches[1],
            ]];
        }

        return [[
            'type' => 'custom',
            'operator' => '==',
            'value' => $expression,
        ]];
    }

    /**
     * @return array{from: array<string, mixed>, to: array<string, mixed>, label: ?string}
     */
    private function parseEdgeLine(string $line, int $lineNumber): array
    {
        if (preg_match('/^(.+?)\s*-->\s*\|\s*(.+?)\s*\|\s*(.+)$/', $line, $matches) === 1) {
            $from = $this->parseNodeToken(trim($matches[1]), $lineNumber);
            $to = $this->parseNodeToken(trim($matches[3]), $lineNumber);

            return [
                'from' => $from,
                'to' => $to,
                'label' => trim($matches[2]),
            ];
        }

        if (preg_match('/^(.+?)\s*-->\s*(.+)$/', $line, $matches) === 1) {
            $from = $this->parseNodeToken(trim($matches[1]), $lineNumber);
            $to = $this->parseNodeToken(trim($matches[2]), $lineNumber);

            return [
                'from' => $from,
                'to' => $to,
                'label' => null,
            ];
        }

        throw new MermaidSyntaxError([
            'line' => $lineNumber,
            'content' => $line,
        ]);
    }

    /**
     * @return array{key: string, text: ?string, is_terminal: bool}
     */
    private function parseNodeToken(string $token, int $lineNumber): array
    {
        $trimmed = trim($token);

        if (preg_match('/^([A-Za-z0-9_]+)\s*\(\((.*)\)\)\s*$/', $trimmed, $matches) === 1) {
            return [
                'key' => $matches[1],
                'text' => $this->normalizeNodeText($matches[2]),
                'is_terminal' => true,
            ];
        }

        if (preg_match('/^([A-Za-z0-9_]+)\s*\[(.*)\]\s*$/', $trimmed, $matches) === 1) {
            return [
                'key' => $matches[1],
                'text' => $this->normalizeNodeText($matches[2]),
                'is_terminal' => false,
            ];
        }

        if (preg_match('/^([A-Za-z0-9_]+)\s*\((.*)\)\s*$/', $trimmed, $matches) === 1) {
            return [
                'key' => $matches[1],
                'text' => $this->normalizeNodeText($matches[2]),
                'is_terminal' => false,
            ];
        }

        if (preg_match('/^([A-Za-z0-9_]+)$/', $trimmed, $matches) === 1) {
            return [
                'key' => $matches[1],
                'text' => null,
                'is_terminal' => false,
            ];
        }

        throw new MermaidSyntaxError([
            'line' => $lineNumber,
            'content' => $token,
        ]);
    }

    private function normalizeNodeText(string $text): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        return $trimmed;
    }

    /**
     * @param string[] $langs
     * @param string[] $terminalKeys
     * @param array<int, array{node: string, lang: ?string, title: ?string, subtitle: ?string, description: ?string}> $nodeMetaEntries
     * @param array<int, array{node: string, type: ?string, lang: ?string, value: ?string, label: ?string, open_behavior: ?string}> $terminalOutputs
     * @param array<int, array{from: string, to: string, raw: string}> $edgeConditions
     */
    private function parseHeaderComment(
        string $line,
        ?string &$flowCode,
        array &$langs,
        ?string &$rootKey,
        array &$terminalKeys,
        array &$nodeMetaEntries,
        array &$terminalOutputs,
        array &$edgeConditions,
        ?string &$graphVersion,
        ?string &$dslVersion,
    ): void {
        if (preg_match('/^%%\s*(\w+)\s*:\s*(.+)$/', $line, $matches) !== 1) {
            return;
        }

        $key = strtolower($matches[1]);
        $value = trim($matches[2]);

        if ($key === 'flow') {
            $flowCode = $value;
            return;
        }

        if ($key === 'lang') {
            $parts = array_filter(array_map('trim', explode(',', $value)), static fn (string $lang): bool => $lang !== '');
            $langs = array_values($parts);
            return;
        }

        if ($key === 'root') {
            if ($rootKey !== null) {
                throw new MermaidSyntaxError(['reason' => 'multiple_roots']);
            }
            $rootKey = $value;
            return;
        }

        if ($key === 'terminal') {
            $parts = array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '');
            $terminalKeys = array_values(array_unique(array_merge($terminalKeys, $parts)));
            return;
        }

        if ($key === 'graph_version') {
            $graphVersion = $value;
            return;
        }

        if ($key === 'dsl_version') {
            $dslVersion = $value;
            return;
        }

        if ($key === 'node_meta') {
            if (preg_match('/^([A-Za-z0-9_]+)\s*(.*)$/', $value, $matches) !== 1) {
                return;
            }

            $nodeKey = $matches[1];
            $attributes = $this->parseKeyValueAttributes($matches[2]);

            $nodeMetaEntries[] = [
                'node' => $nodeKey,
                'lang' => $attributes['lang'] ?? null,
                'title' => $attributes['title'] ?? null,
                'subtitle' => $attributes['subtitle'] ?? null,
                'description' => $attributes['description'] ?? null,
            ];
            return;
        }

        if ($key === 'terminal_output') {
            if (preg_match('/^([A-Za-z0-9_]+)\s*(.*)$/', $value, $matches) !== 1) {
                return;
            }

            $nodeKey = $matches[1];
            $attributes = $this->parseKeyValueAttributes($matches[2]);

            $terminalOutputs[] = [
                'node' => $nodeKey,
                'type' => $attributes['type'] ?? null,
                'lang' => $attributes['lang'] ?? null,
                'value' => $attributes['value'] ?? null,
                'url' => $attributes['url'] ?? null,
                'label' => $attributes['label'] ?? null,
                'open_behavior' => $attributes['open_behavior'] ?? null,
            ];
            return;
        }

        if ($key === 'edge_cond') {
            if (preg_match('/^([A-Za-z0-9_]+)\s*->\s*([A-Za-z0-9_]+)\s*when\s*(.+)$/', $value, $matches) !== 1) {
                return;
            }

            $edgeConditions[] = [
                'from' => $matches[1],
                'to' => $matches[2],
                'raw' => trim($matches[3]),
            ];
        }
    }

    /**
     * @return array<string, string>
     */
    private function parseKeyValueAttributes(string $input): array
    {
        $attributes = [];
        $pattern = '/(\w+)=("([^"\\\\]*(?:\\\\.[^"\\\\]*)*)"|\'([^\']*)\'|([^\s]+))/';

        if (preg_match_all($pattern, $input, $matches, PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $key = strtolower($match[1]);
                $rawDouble = $match[3] ?? '';
                $rawSingle = $match[4] ?? '';
                $rawBare = $match[5] ?? '';
                $value = $rawDouble !== '' ? $rawDouble : ($rawSingle !== '' ? $rawSingle : $rawBare);
                $attributes[$key] = stripcslashes($value);
            }
        }

        return $attributes;
    }

    private function validatePayload(array $payload): void
    {
        $rawData = new RawGraphData(
            rootNodeId: $payload['root_node_id'] ?? null,
            graphCode: (string) ($payload['graph_code'] ?? ''),
            nodes: $payload['nodes'] ?? [],
            edges: $payload['edges'] ?? [],
            labels: $payload['labels'] ?? [],
            metadata: $payload['metadata'] ?? [],
            outputs: $payload['outputs'] ?? [],
            conditions: $payload['conditions'] ?? [],
            graphVersion: $payload['graph_version'] ?? null,
            dslVersion: $payload['dsl_version'] ?? null,
            defaultLang: $payload['default_lang'] ?? null,
            allowedLangs: $payload['allowed_langs'] ?? [],
            schemaVersion: $payload['schema_version'] ?? null,
        );

        GraphValidationPipeline::default(
            engineVersion: $this->engineVersion,
            compatibilityMode: $this->compatibilityMode,
            strict: false,
            allowedCustomHandlers: $this->allowedCustomHandlers,
        )->validate($rawData);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function canonicalizePayload(array $payload): array
    {
        $payload['graph_code'] = $payload['graph_code'] ?? $payload['graphCode'] ?? $payload['flow_code'] ?? null;
        $payload['graph_id'] = $payload['graph_id'] ?? $payload['graphId'] ?? null;
        $payload['default_lang'] = $payload['default_lang'] ?? $payload['defaultLang'] ?? null;
        $payload['allowed_langs'] = $payload['allowed_langs'] ?? $payload['allowedLangs'] ?? [];

        $payload['nodes'] = $this->canonicalizeNodes($payload['nodes'] ?? []);
        $payload['edges'] = $this->canonicalizeEdges($payload['edges'] ?? []);
        $payload['labels'] = $this->canonicalizeLabels($payload['labels'] ?? []);
        $payload['metadata'] = $this->canonicalizeMetadata($payload['metadata'] ?? []);
        $payload['outputs'] = $this->canonicalizeOutputs($payload['outputs'] ?? []);
        $payload['conditions'] = $this->canonicalizeConditions($payload['conditions'] ?? []);

        return $payload;
    }

    /**
     * @param array<int, mixed> $nodes
     * @return array<int, mixed>
     */
    private function canonicalizeNodes(array $nodes): array
    {
        $normalized = [];

        foreach ($nodes as $node) {
            if (!is_array($node)) {
                $normalized[] = $node;
                continue;
            }

            $node['id'] = $node['id'] ?? $node['node_id'] ?? $node['nodeId'] ?? null;
            $node['is_terminal'] = $node['is_terminal'] ?? $node['isTerminal'] ?? $node['terminal'] ?? false;

            $normalized[] = $node;
        }

        return $normalized;
    }

    /**
     * @param array<int, mixed> $edges
     * @return array<int, mixed>
     */
    private function canonicalizeEdges(array $edges): array
    {
        $normalized = [];

        foreach ($edges as $edge) {
            if (!is_array($edge)) {
                $normalized[] = $edge;
                continue;
            }

            $edge['id'] = $edge['id'] ?? $edge['edge_id'] ?? $edge['edgeId'] ?? null;
            $edge['from'] = $edge['from'] ?? $edge['from_node'] ?? $edge['fromNode'] ?? null;
            $edge['to'] = $edge['to'] ?? $edge['to_node'] ?? $edge['toNode'] ?? null;

            $normalized[] = $edge;
        }

        return $normalized;
    }

    /**
     * @param array<int, mixed> $labels
     * @return array<int, mixed>
     */
    private function canonicalizeLabels(array $labels): array
    {
        $normalized = [];

        foreach ($labels as $label) {
            if (!is_array($label)) {
                $normalized[] = $label;
                continue;
            }

            $label['edge_id'] = $label['edge_id'] ?? $label['edgeId'] ?? null;

            $normalized[] = $label;
        }

        return $normalized;
    }

    /**
     * @param array<int, mixed> $metadata
     * @return array<int, mixed>
     */
    private function canonicalizeMetadata(array $metadata): array
    {
        $normalized = [];

        foreach ($metadata as $entry) {
            if (!is_array($entry)) {
                $normalized[] = $entry;
                continue;
            }

            $entry['id'] = $entry['id'] ?? $entry['metadata_id'] ?? $entry['metadataId'] ?? null;
            $entry['node_id'] = $entry['node_id'] ?? $entry['nodeId'] ?? null;

            $normalized[] = $entry;
        }

        return $normalized;
    }

    /**
     * @param array<int, mixed> $outputs
     * @return array<int, mixed>
     */
    private function canonicalizeOutputs(array $outputs): array
    {
        $normalized = [];

        foreach ($outputs as $output) {
            if (!is_array($output)) {
                $normalized[] = $output;
                continue;
            }

            $output['node_id'] = $output['node_id'] ?? $output['nodeId'] ?? null;
            $output['open_behavior'] = $output['open_behavior'] ?? $output['openBehavior'] ?? null;

            $normalized[] = $output;
        }

        return $normalized;
    }

    /**
     * @param array<int, mixed> $conditions
     * @return array<int, mixed>
     */
    private function canonicalizeConditions(array $conditions): array
    {
        $normalized = [];

        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                $normalized[] = $condition;
                continue;
            }

            $condition['edge_id'] = $condition['edge_id'] ?? $condition['edgeId'] ?? null;
            if (!array_key_exists('params', $condition)) {
                $condition['params'] = [];
            }

            $normalized[] = $condition;
        }

        return $normalized;
    }

    private function edgeKey(string $from, string $to, ?int $edgeId): string
    {
        $suffix = $edgeId === null ? '' : ':' . $edgeId;

        return $from . '->' . $to . $suffix;
    }

    private function warnDeprecatedModelVersion(?string $dslVersion, string $graphCode): void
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
                    'source' => 'mermaid_import',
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

    private function warnDeprecatedSchemaVersion(?string $schemaVersion, string $graphCode): void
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
                    'source' => 'mermaid_import',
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
    ): void {
        if (!$this->compatibilityMode->isStrict()) {
            return;
        }

        $context = [
            'graph_code' => $graphCode,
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
