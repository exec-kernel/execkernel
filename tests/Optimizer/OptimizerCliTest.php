<?php

declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;
use ExecKernel\Optimizer\OptimizerReport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../Fixtures/Benchmarks/GraphFixtures.php';

final class OptimizerCliTest extends TestCase
{
    public function testOptimizeStrictReturnsErrorExitCode(): void
    {
        $graph = GraphFixtures::graphWithConditions();
        $payload = $this->graphToPayload($graph);
        $payload['conditions'][] = [
            'edge_id' => 1,
            'rule' => 'time_window',
            'params' => [
                'start_date' => '2026-12-01',
                'end_date' => '2026-01-01',
            ],
        ];

        $graphPath = $this->writeJsonFixture($payload);

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s optimize --graph=%s --mode=strict',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($graphPath),
        ));

        @unlink($graphPath);

        $decoded = json_decode($output, true);

        self::assertSame(1, $exitCode, $output);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('summary', $decoded);
        self::assertGreaterThan(0, $decoded['summary']['errors'] ?? 0);
        self::assertTrue($this->reportHasCode($decoded, OptimizerReport::CODE_SEM_TIME_RULE_INVERTED));
    }

    public function testOptimizePermissiveAllowsErrors(): void
    {
        $graph = GraphFixtures::graphWithConditions();
        $payload = $this->graphToPayload($graph);
        $payload['conditions'][] = [
            'edge_id' => 1,
            'rule' => 'time_window',
            'params' => [
                'start_date' => '2026-12-01',
                'end_date' => '2026-01-01',
            ],
        ];

        $graphPath = $this->writeJsonFixture($payload);

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s optimize --graph=%s --mode=permissive',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($graphPath),
        ));

        @unlink($graphPath);

        $decoded = json_decode($output, true);

        self::assertSame(0, $exitCode, $output);
        self::assertIsArray($decoded);
        self::assertTrue($this->reportHasCode($decoded, OptimizerReport::CODE_SEM_TIME_RULE_INVERTED));
    }

    public function testOptimizePermissiveReturnsFatalExitCode(): void
    {
        $graph = GraphFixtures::graphWithConditions();
        $payload = $this->graphToPayload($graph);
        $payload['conditions'] = [
            [
                'edge_id' => 1,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'age',
                    'operator' => '==',
                    'value' => 18,
                ],
            ],
            [
                'edge_id' => 1,
                'rule' => 'context_value',
                'params' => [
                    'key' => 'age',
                    'operator' => '==',
                    'value' => 21,
                ],
            ],
        ];

        $graphPath = $this->writeJsonFixture($payload);

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s optimize --graph=%s --mode=permissive',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($graphPath),
        ));

        @unlink($graphPath);

        $decoded = json_decode($output, true);

        self::assertSame(2, $exitCode, $output);
        self::assertIsArray($decoded);
        self::assertTrue($this->reportHasCode($decoded, OptimizerReport::CODE_SEM_CONTRADICTORY_RULES));
    }

    public function testOptimizeReportsExplicitBoundsAndRejectsBadOptions(): void
    {
        $graphPath=$this->writeJsonFixture($this->graphToPayload(GraphFixtures::graphWithConditions()));
        $prefix=sprintf('%s %s optimize --graph=%s',escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__.'/../../bin/execkernel'),escapeshellarg($graphPath));
        try {
            [$code,$output]=$this->runCommand($prefix.' --max-paths=1 --max-work=1');
            $report=json_decode($output,true);
            self::assertSame(0,$code,$output);
            self::assertSame('structural_edge_unique_paths',$report['simulation']['analysis_kind']);
            self::assertSame('max_work',$report['simulation']['stop_reason']);
            self::assertSame(1,$report['simulation']['work']);
            self::assertFalse($report['simulation']['complete']);
            foreach (['--max-paths=0','--max-work=1000001','--max-work','--max-warnings=9999999999999999999999','--max-wrok=1'] as $arg) {
                [$code,$output]=$this->runCommand($prefix.' '.$arg);
                self::assertNotSame(0,$code,$output);
                self::assertNull(json_decode($output,true));
            }
        } finally {@unlink($graphPath);}
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeJsonFixture(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'execkernel_optimizer_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temporary fixture file.');
        }

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runCommand(string $command): array
    {
        $output = [];
        $exitCode = 0;
        exec($command . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    /**
     * @return array<string, mixed>
     */
    private function graphToPayload(Graph $graph): array
    {
        $nodes = [];
        foreach ($graph->nodesById as $node) {
            $nodes[] = [
                'id' => $node->id,
                'is_terminal' => $node->isTerminal,
            ];
        }

        $edges = [];
        foreach ($graph->edgesById as $edge) {
            $edges[] = [
                'id' => $edge->id,
                'from' => $edge->fromNode,
                'to' => $edge->toNode,
            ];
        }

        $labels = [];
        foreach ($graph->labelsByEdge as $edgeId => $labelSet) {
            foreach ($labelSet as $label) {
                $labels[] = [
                    'edge_id' => $edgeId,
                    'lang' => $label->lang,
                    'text' => $label->text,
                ];
            }
        }

        $metadata = [];
        foreach ($graph->metadataByNode as $nodeMetadata) {
            foreach ($nodeMetadata as $entry) {
                $metadata[] = [
                    'id' => $entry->id,
                    'node_id' => $entry->nodeId,
                    'lang' => $entry->lang,
                    'title' => $entry->title,
                    'subtitle' => $entry->subtitle,
                    'description' => $entry->description,
                    'extras' => $entry->extras,
                ];
            }
        }

        $outputs = [];
        foreach ($graph->outputsByNode as $nodeId => $nodeOutputs) {
            foreach ($nodeOutputs as $output) {
                $outputs[] = [
                    'node_id' => $nodeId,
                    'type' => $output->type,
                    'url' => $output->url,
                    'label' => $output->label,
                    'open_behavior' => $output->openBehavior,
                    'lang' => $output->lang,
                    'content' => $output->content,
                ];
            }
        }

        $conditions = [];
        foreach ($graph->conditionsByEdge as $edgeId => $edgeConditions) {
            foreach ($edgeConditions as $condition) {
                $conditionPayload = $condition->toArray();
                $conditionPayload['edge_id'] = $edgeId;
                $conditions[] = $conditionPayload;
            }
        }

        return [
            'graph_id' => $graph->graphId,
            'graph_code' => $graph->graphCode,
            'root_node_id' => $graph->rootNodeId,
            'nodes' => $nodes,
            'edges' => $edges,
            'labels' => $labels,
            'metadata' => $metadata,
            'outputs' => $outputs,
            'conditions' => $conditions,
            'default_lang' => $graph->defaultLang,
            'allowed_langs' => $graph->allowedLangs,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function reportHasCode(array $report, string $code): bool
    {
        foreach (['structure', 'semantic', 'dynamic'] as $section) {
            foreach ($report[$section] ?? [] as $finding) {
                if (($finding['code'] ?? null) === $code) {
                    return true;
                }
            }
        }

        return false;
    }
}
