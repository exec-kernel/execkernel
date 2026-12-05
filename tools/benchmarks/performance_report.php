<?php

declare(strict_types=1);

require_once __DIR__ . '/../../benchmarks/MeasurementReport.php';

final class PerformanceReportGenerator
{
    private const DEFAULT_TEMPLATE = __DIR__ . '/../../benchmarks/report_template.md';
    private const BASELINE_PATH = __DIR__ . '/../../benchmarks/baselines.json';
    private const TTNN_P95_MAX_MS = 20.0;
    private const TTNN_P99_MAX_MS = 35.0;
    private const TTNN_MAX_MS = 50.0;
    private const THROUGHPUT_MIN_OPS_PER_SEC = 50000.0;
    private const MEMORY_MAX_MB = 200.0;
    private const DEFAULT_SCENARIOS = ['S1', 'S2', 'S3', 'S4', 'S5'];

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function parsePhpBench(array $payload): array
    {
        if (($payload['kind']??null)!=='historical_transition_summary'
            || ($payload['units']??null)!==['latency'=>'ms','throughput'=>'transitions/s','memory'=>'bytes']
            || !isset($payload['benchmarks']) || !is_array($payload['benchmarks'])) {
            throw new InvalidArgumentException('Use measured evidence for regression checks; historical summaries require explicit units and transition scope.');
        }

        $scenarios = [];

        foreach ($payload['benchmarks'] as $benchmark) {
            if (!is_array($benchmark)) {
                continue;
            }

            $scenarioNames = self::extractScenarioNames($benchmark);
            if ($scenarioNames === []) {
                continue;
            }

            $variants = $benchmark['variants'] ?? [];
            if (!is_array($variants)) {
                continue;
            }

            foreach ($scenarioNames as $scenarioName) {
                foreach ($variants as $variant) {
                    if (!is_array($variant)) {
                        continue;
                    }

                    $variantMetrics = self::extractPhpBenchVariantMetrics($variant);
                    if ($variantMetrics === []) {
                        continue;
                    }

                    $scenarios[$scenarioName] = self::mergeScenarioMetrics(
                        $scenarios[$scenarioName] ?? [],
                        $variantMetrics,
                    );
                }
            }
        }

        return [
            'scenarios' => $scenarios,
            'evidence_kind'=>'historical_summary_not_measured_reference',
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function parseK6(array $payload): array
    {
        if (!isset($payload['metrics']) || !is_array($payload['metrics'])) {
            return [];
        }

        $metrics = $payload['metrics'];
        $latencyValues = null;

        if (isset($metrics['http_req_duration']['values']) && is_array($metrics['http_req_duration']['values'])) {
            $latencyValues = $metrics['http_req_duration']['values'];
        }

        $latency = self::extractK6Latency($latencyValues);
        $throughput = self::extractK6Rate($metrics, ['http_reqs', 'iterations']);
        $errorRate = self::extractK6Rate($metrics, ['http_req_failed']);
        $vus = self::extractK6Value($metrics, ['vus', 'vus_max']);

        $output = [];

        if ($latency !== []) {
            $output['latency_ms'] = $latency;
        }

        if ($throughput !== null) {
            $output['throughput'] = [
                'requests_per_second' => $throughput,
            ];
        }

        if ($errorRate !== null) {
            $output['error_rate'] = $errorRate;
        }

        if ($vus !== null) {
            $output['vus'] = $vus;
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function parseLocust(array $payload): array
    {
        if (!isset($payload['stats']) || !is_array($payload['stats'])) {
            return [];
        }

        $aggregate = self::locateLocustAggregate($payload['stats']);
        if ($aggregate === null) {
            return [];
        }

        $latency = [];

        if (isset($aggregate['median_response_time'])) {
            $latency['p50'] = (float) $aggregate['median_response_time'];
        }

        if (isset($aggregate['avg_response_time'])) {
            $latency['avg'] = (float) $aggregate['avg_response_time'];
        }

        if (isset($aggregate['max_response_time'])) {
            $latency['max'] = (float) $aggregate['max_response_time'];
        }

        $throughput = null;
        if (isset($aggregate['total_rps'])) {
            $throughput = (float) $aggregate['total_rps'];
        } elseif (isset($aggregate['current_rps'])) {
            $throughput = (float) $aggregate['current_rps'];
        }

        $output = [];

        if ($latency !== []) {
            $output['latency_ms'] = $latency;
        }

        if ($throughput !== null) {
            $output['throughput'] = [
                'requests_per_second' => $throughput,
            ];
        }

        if (isset($aggregate['num_failures'], $aggregate['num_requests']) && $aggregate['num_requests'] > 0) {
            $output['error_rate'] = (float) $aggregate['num_failures'] / (float) $aggregate['num_requests'];
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, float>
     */
    public static function parseMetrics(array $payload): array
    {
        $metrics = $payload['kpis'] ?? $payload;

        if (!is_array($metrics)) {
            return [];
        }

        $output = [];

        foreach (['condition_eval_latency_ms', 'loader_latency_ms', 'cpu_usage_pct'] as $key) {
            if (isset($metrics[$key]) && is_numeric($metrics[$key])) {
                $output[$key] = (float) $metrics[$key];
            }
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $sources
     * @return array<string, mixed>
     */
    public static function buildReport(array $sources): array
    {
        $ttnn = self::selectLatency($sources);
        $throughput = self::selectThroughput($sources);
        $memory = self::selectMemory($sources);

        $kpis = [
            'ttnn_ms' => $ttnn,
            'throughput_ops_per_sec' => $throughput,
            'condition_eval_latency_ms' => self::selectSupplementalKpi($sources, 'condition_eval_latency_ms'),
            'loader_latency_ms' => self::selectSupplementalKpi($sources, 'loader_latency_ms'),
            'cpu_usage_pct' => self::selectSupplementalKpi($sources, 'cpu_usage_pct'),
            'memory_mb' => $memory,
            'error_rate' => self::selectErrorRate($sources),
        ];

        $summary = [
            'ttnn_ms' => [
                'p95' => $ttnn['p95'] ?? null,
                'p99' => $ttnn['p99'] ?? null,
                'max' => $ttnn['max'] ?? null,
            ],
            'throughput_ops_per_sec' => $throughput,
        ];

        $evaluation = self::evaluateKpis($summary, $kpis, $sources);
        $summary['status'] = $evaluation['status'];

        $scenarioSummaries = self::buildScenarioSummaries($sources);

        return [
            'generated_at' => date('c'),
            'evidence_kind'=>'diagnostic_import_not_comparable_reference',
            'summary' => $summary,
            'kpis' => $kpis,
            'scenario_summaries' => $scenarioSummaries,
            'charts' => [
                'latency_percentiles' => $ttnn,
                'throughput_ops_per_sec' => $throughput,
            ],
            'analysis' => $evaluation['analysis'],
            'recommendations' => $evaluation['recommendations'],
            'sources' => $sources,
        ];
    }

    public static function renderMarkdown(string $template, array $report): string
    {
        $replacements = [
            '{{generated_at}}' => $report['generated_at'] ?? '',
            '{{summary}}' => self::renderSummary($report['summary'] ?? []),
            '{{kpis}}' => self::renderKpis($report['kpis'] ?? []),
            '{{scenario_latency_table}}' => self::renderScenarioLatencyTable($report['scenario_summaries'] ?? []),
            '{{scenario_throughput_table}}' => self::renderScenarioThroughputTable($report['scenario_summaries'] ?? []),
            '{{scenario_memory_table}}' => self::renderScenarioMemoryTable($report['scenario_summaries'] ?? []),
            '{{scenario_status_table}}' => self::renderScenarioStatusTable($report['scenario_summaries'] ?? []),
            '{{charts}}' => self::renderCharts($report['charts'] ?? []),
            '{{causal_analysis}}' => self::renderList($report['analysis'] ?? [], 'N/D'),
            '{{recommendations}}' => self::renderList($report['recommendations'] ?? [], 'N/D'),
            '{{sources}}' => self::renderSources($report['sources'] ?? []),
        ];

        return strtr($template, $replacements);
    }

    public static function defaultTemplatePath(): string
    {
        return self::DEFAULT_TEMPLATE;
    }

    /**
     * @param array<int, mixed> $stats
     * @return array<string, mixed>|null
     */
    private static function locateLocustAggregate(array $stats): ?array
    {
        foreach ($stats as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            if (isset($entry['name']) && in_array($entry['name'], ['Aggregated', 'Total'], true)) {
                return $entry;
            }
        }

        foreach ($stats as $entry) {
            if (is_array($entry)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $benchmark
     * @return array<int, string>
     */
    private static function extractScenarioNames(array $benchmark): array
    {
        $scenarios = [];

        if (isset($benchmark['groups']) && is_array($benchmark['groups'])) {
            foreach ($benchmark['groups'] as $group) {
                if (is_string($group)) {
                    $scenarios[] = $group;
                }
            }
        }

        foreach (['subject', 'benchmark', 'name'] as $field) {
            if ($scenarios !== []) {
                break;
            }

            if (isset($benchmark[$field]) && is_string($benchmark[$field])) {
                $scenarios[] = $benchmark[$field];
            }
        }

        return array_values(array_unique($scenarios));
    }

    /**
     * @param array<string, mixed> $variant
     * @return array<string, mixed>
     */
    private static function extractPhpBenchVariantMetrics(array $variant): array
    {
        $percentiles = $variant['percentiles'] ?? null;

        if (!is_array($percentiles) && isset($variant['stats']['percentiles']) && is_array($variant['stats']['percentiles'])) {
            $percentiles = $variant['stats']['percentiles'];
        }

        $latency = array_filter([
            'p50' => self::percentileValue($percentiles, '50'),
            'p95' => self::percentileValue($percentiles, '95'),
            'p99' => self::percentileValue($percentiles, '99'),
        ], static fn (?float $value): bool => $value !== null);

        $ops = $variant['ops'] ?? $variant['ops_per_sec'] ?? $variant['throughput'] ?? null;
        $memPeak = $variant['mem_peak'] ?? $variant['memPeak'] ?? $variant['memory_peak'] ?? null;

        $metrics = [];

        if ($latency !== []) {
            $metrics['latency_ms'] = $latency;
        }

        if ($ops !== null) {
            $metrics['throughput'] = [
                'nodes_per_second' => \ExecKernel\Benchmarks\MeasurementReport::finite($ops,'historical throughput'),
            ];
        }

        if ($memPeak !== null) {
            $metrics['memory_mb'] = [
                'peak' => self::normalizeMemoryToMb(\ExecKernel\Benchmarks\MeasurementReport::finite($memPeak,'historical memory bytes')),
            ];
        }

        return $metrics;
    }

    /**
     * @param array<string, float>|null $percentiles
     */
    private static function percentileValue(?array $percentiles, string $key): ?float
    {
        if ($percentiles === null) {
            return null;
        }

        if (array_key_exists($key, $percentiles)) {
            return \ExecKernel\Benchmarks\MeasurementReport::finite($percentiles[$key],'historical percentile');
        }

        if (array_key_exists((int) $key, $percentiles)) {
            return \ExecKernel\Benchmarks\MeasurementReport::finite($percentiles[(int) $key],'historical percentile');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private static function mergeScenarioMetrics(array $current, array $incoming): array
    {
        if (isset($incoming['latency_ms'])) {
            $current['latency_ms'] = $current['latency_ms'] ?? [];
            foreach ($incoming['latency_ms'] as $percentile => $value) {
                if (!isset($current['latency_ms'][$percentile])) {
                    $current['latency_ms'][$percentile] = $value;
                    continue;
                }

                $current['latency_ms'][$percentile] = max($current['latency_ms'][$percentile], $value);
            }
        }

        if (isset($incoming['throughput']['nodes_per_second'])) {
            $current['throughput'] = $current['throughput'] ?? [];
            $incomingValue = (float) $incoming['throughput']['nodes_per_second'];
            if (!isset($current['throughput']['nodes_per_second'])) {
                $current['throughput']['nodes_per_second'] = $incomingValue;
            } else {
                $current['throughput']['nodes_per_second'] = min(
                    (float) $current['throughput']['nodes_per_second'],
                    $incomingValue,
                );
            }
        }

        if (isset($incoming['memory_mb']['peak'])) {
            $current['memory_mb'] = $current['memory_mb'] ?? [];
            $incomingValue = (float) $incoming['memory_mb']['peak'];
            if (!isset($current['memory_mb']['peak'])) {
                $current['memory_mb']['peak'] = $incomingValue;
            } else {
                $current['memory_mb']['peak'] = max(
                    (float) $current['memory_mb']['peak'],
                    $incomingValue,
                );
            }
        }

        return $current;
    }

    private static function normalizeMemoryToMb(float $value):float
    {
        return \ExecKernel\Benchmarks\MeasurementReport::finite($value,'historical memory bytes')/1048576;
    }

    /**
     * @param array<string, float>|null $values
     * @return array<string, float>
     */
    private static function extractK6Latency(?array $values): array
    {
        if ($values === null) {
            return [];
        }

        $latency = [];
        $mapping = [
            'p(50)' => 'p50',
            'p(95)' => 'p95',
            'p(99)' => 'p99',
            'max' => 'max',
        ];

        foreach ($mapping as $source => $target) {
            if (isset($values[$source])) {
                $latency[$target] = (float) $values[$source];
            }
        }

        return $latency;
    }

    /**
     * @param array<string, mixed> $metrics
     * @param array<int, string> $keys
     */
    private static function extractK6Rate(array $metrics, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($metrics[$key]['values']) && is_array($metrics[$key]['values'])) {
                $values = $metrics[$key]['values'];
                if (isset($values['rate'])) {
                    return (float) $values['rate'];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $metrics
     * @param array<int, string> $keys
     */
    private static function extractK6Value(array $metrics, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (isset($metrics[$key]['values']) && is_array($metrics[$key]['values'])) {
                $values = $metrics[$key]['values'];
                if (isset($values['value'])) {
                    return (float) $values['value'];
                }
                if (isset($values['max'])) {
                    return (float) $values['max'];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $sources
     * @return array<string, float>
     */
    private static function selectLatency(array $sources): array
    {
        foreach (['k6', 'locust'] as $source) {
            if (isset($sources[$source]['latency_ms']) && is_array($sources[$source]['latency_ms'])) {
                return $sources[$source]['latency_ms'];
            }
        }

        if (isset($sources['phpbench']['scenarios']) && is_array($sources['phpbench']['scenarios'])) {
            $scenarios = $sources['phpbench']['scenarios'];
            $scenario = $scenarios['S1'] ?? reset($scenarios);
            if (is_array($scenario) && isset($scenario['latency_ms']) && is_array($scenario['latency_ms'])) {
                return $scenario['latency_ms'];
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $sources
     */
    private static function selectThroughput(array $sources): ?float
    {
        if (isset($sources['k6']['throughput']['requests_per_second'])) {
            return (float) $sources['k6']['throughput']['requests_per_second'];
        }

        if (isset($sources['locust']['throughput']['requests_per_second'])) {
            return (float) $sources['locust']['throughput']['requests_per_second'];
        }

        if (isset($sources['phpbench']['scenarios']) && is_array($sources['phpbench']['scenarios'])) {
            $scenarios = $sources['phpbench']['scenarios'];
            $scenario = $scenarios['S1'] ?? reset($scenarios);
            if (is_array($scenario) && isset($scenario['throughput']['nodes_per_second'])) {
                return (float) $scenario['throughput']['nodes_per_second'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $sources
     */
    private static function selectMemory(array $sources): ?float
    {
        if (isset($sources['phpbench']['scenarios']) && is_array($sources['phpbench']['scenarios'])) {
            $scenarios = $sources['phpbench']['scenarios'];
            $scenario = $scenarios['S1'] ?? reset($scenarios);
            if (is_array($scenario) && isset($scenario['memory_mb']['peak'])) {
                return (float) $scenario['memory_mb']['peak'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $sources
     */
    private static function selectErrorRate(array $sources): ?float
    {
        if (isset($sources['k6']['error_rate'])) {
            return (float) $sources['k6']['error_rate'];
        }

        if (isset($sources['locust']['error_rate'])) {
            return (float) $sources['locust']['error_rate'];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $sources
     * @return array<string, array<string, mixed>>
     */
    private static function buildScenarioSummaries(array $sources): array
    {
        $scenarioData = self::selectPhpBenchScenarios($sources);
        $baseline = self::loadBaselines();
        $names = self::orderedScenarioNames($scenarioData);
        $summaries = [];

        foreach ($names as $scenarioName) {
            $metrics = $scenarioData[$scenarioName] ?? null;
            if (!is_array($metrics)) {
                $summaries[$scenarioName] = [
                    'latency_ms' => [],
                    'throughput_ops_per_sec' => null,
                    'memory_mb' => null,
                    'status' => 'NEEDS_DATA',
                    'analysis' => ['No hay datos para el escenario.'],
                    'recommendations' => ['Ejecutar benchmarks para completar el escenario.'],
                ];
                continue;
            }

            $summary = [
                'ttnn_ms' => $metrics['latency_ms'] ?? [],
                'throughput_ops_per_sec' => $metrics['throughput']['nodes_per_second'] ?? null,
                'memory_mb' => $metrics['memory_mb']['peak'] ?? null,
            ];

            $evaluation = self::evaluateScenarioKpis($scenarioName, $summary, $metrics, $baseline);

            $summaries[$scenarioName] = [
                'latency_ms' => $summary['ttnn_ms'],
                'throughput_ops_per_sec' => $summary['throughput_ops_per_sec'],
                'memory_mb' => $summary['memory_mb'],
                'status' => $evaluation['status'],
                'analysis' => $evaluation['analysis'],
                'recommendations' => $evaluation['recommendations'],
            ];
        }

        return $summaries;
    }

    /**
     * @param array<string, array<string, mixed>> $scenarioData
     * @return array<int, string>
     */
    private static function orderedScenarioNames(array $scenarioData): array
    {
        $names = array_keys($scenarioData);
        $ordered = self::DEFAULT_SCENARIOS;

        foreach ($names as $name) {
            if (!in_array($name, $ordered, true)) {
                $ordered[] = $name;
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $sources
     */
    private static function selectSupplementalKpi(array $sources, string $key): ?float
    {
        if (isset($sources['metrics'][$key]) && is_numeric($sources['metrics'][$key])) {
            return (float) $sources['metrics'][$key];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $kpis
     * @param array<string, mixed> $sources
     * @return array{status: string, analysis: array<int, string>, recommendations: array<int, string>}
     */
    private static function evaluateKpis(array $summary, array $kpis, array $sources): array
    {
        $issues = [];
        $analysis = [];
        $recommendations = [];
        $missing = [];

        $ttnn = $summary['ttnn_ms'] ?? [];
        $p95 = isset($ttnn['p95']) ? (float) $ttnn['p95'] : null;
        $p99 = isset($ttnn['p99']) ? (float) $ttnn['p99'] : null;
        $max = isset($ttnn['max']) ? (float) $ttnn['max'] : null;

        self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $p95, self::TTNN_P95_MAX_MS, 'TTNN p95');
        self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $p99, self::TTNN_P99_MAX_MS, 'TTNN p99');
        self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $max, self::TTNN_MAX_MS, 'TTNN max');

        $throughput = $summary['throughput_ops_per_sec'] ?? null;
        if ($throughput === null) {
            $missing[] = 'Throughput';
            $analysis[] = 'Throughput no disponible para evaluación.';
        } elseif ($throughput < self::THROUGHPUT_MIN_OPS_PER_SEC) {
            $issues[] = sprintf(
                'Throughput %.2f ops/s por debajo del mínimo %.0f ops/s.',
                $throughput,
                self::THROUGHPUT_MIN_OPS_PER_SEC,
            );
            $analysis[] = end($issues);
            $recommendations[] = 'Optimizar hot paths y revisar reglas/payloads para recuperar throughput.';
        }

        $memory = $kpis['memory_mb'] ?? null;
        if ($memory === null) {
            $missing[] = 'Memoria';
            $analysis[] = 'Memoria pico no disponible para evaluación.';
        } elseif ($memory > self::MEMORY_MAX_MB) {
            $issues[] = sprintf(
                'Memoria pico %.2f MB por encima del máximo %.0f MB.',
                $memory,
                self::MEMORY_MAX_MB,
            );
            $analysis[] = end($issues);
            $recommendations[] = 'Reducir payloads o revisar asignaciones para bajar el uso de memoria.';
        }

        $baselineEvaluation = self::evaluateBaselines($sources);
        $analysis = array_merge($analysis, $baselineEvaluation['analysis']);
        $recommendations = array_merge($recommendations, $baselineEvaluation['recommendations']);
        $issues = array_merge($issues, $baselineEvaluation['issues']);

        $status = 'PASS';
        if ($issues !== []) {
            $status = 'FAIL';
        } elseif ($missing !== []) {
            $status = 'NEEDS_DATA';
        }

        if ($issues === [] && $missing === []) {
            $analysis[] = 'Todos los KPIs cumplen los umbrales definidos.';
            $recommendations[] = 'Mantener la instrumentación y repetir benchmarks en hardware comparable.';
        }

        return [
            'status' => $status,
            'analysis' => array_values(array_unique($analysis)),
            'recommendations' => array_values(array_unique($recommendations)),
        ];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $baseline
     * @return array{status: string, analysis: array<int, string>, recommendations: array<int, string>}
     */
    private static function evaluateScenarioKpis(string $scenarioName, array $summary, array $metrics, array $baseline): array
    {
        $issues = [];
        $analysis = [];
        $recommendations = [];
        $missing = [];

        $ttnn = $summary['ttnn_ms'] ?? [];
        $p95 = isset($ttnn['p95']) ? (float) $ttnn['p95'] : null;
        $p99 = isset($ttnn['p99']) ? (float) $ttnn['p99'] : null;
        $max = isset($ttnn['max']) ? (float) $ttnn['max'] : null;

        self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $p95, self::TTNN_P95_MAX_MS, sprintf('TTNN p95 (%s)', $scenarioName));
        self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $p99, self::TTNN_P99_MAX_MS, sprintf('TTNN p99 (%s)', $scenarioName));
        if ($max !== null) {
            self::checkMaxThreshold($analysis, $issues, $missing, $recommendations, $max, self::TTNN_MAX_MS, sprintf('TTNN max (%s)', $scenarioName));
        }

        $throughput = $summary['throughput_ops_per_sec'] ?? null;
        if ($throughput === null) {
            $missing[] = 'Throughput';
            $analysis[] = sprintf('Throughput no disponible para %s.', $scenarioName);
        } elseif ($throughput < self::THROUGHPUT_MIN_OPS_PER_SEC) {
            $issues[] = sprintf(
                'Throughput %.2f ops/s del escenario %s por debajo del mínimo %.0f ops/s.',
                $throughput,
                $scenarioName,
                self::THROUGHPUT_MIN_OPS_PER_SEC,
            );
            $analysis[] = end($issues);
            $recommendations[] = sprintf(
                'Optimizar reglas y payloads del escenario %s para recuperar throughput.',
                $scenarioName,
            );
        }

        $memory = $summary['memory_mb'] ?? null;
        if ($memory === null) {
            $missing[] = 'Memoria';
            $analysis[] = sprintf('Memoria pico no disponible para %s.', $scenarioName);
        } elseif ($memory > self::MEMORY_MAX_MB) {
            $issues[] = sprintf(
                'Memoria pico %.2f MB del escenario %s por encima del máximo %.0f MB.',
                $memory,
                $scenarioName,
                self::MEMORY_MAX_MB,
            );
            $analysis[] = end($issues);
            $recommendations[] = sprintf(
                'Reducir consumo de memoria del escenario %s para cumplir el límite.',
                $scenarioName,
            );
        }

        $baselineEvaluation = self::evaluateBaselineScenario($scenarioName, $metrics, $baseline);
        $analysis = array_merge($analysis, $baselineEvaluation['analysis']);
        $recommendations = array_merge($recommendations, $baselineEvaluation['recommendations']);
        $issues = array_merge($issues, $baselineEvaluation['issues']);

        $status = 'PASS';
        if ($issues !== []) {
            $status = 'FAIL';
        } elseif ($missing !== []) {
            $status = 'NEEDS_DATA';
        }

        if ($issues === [] && $missing === []) {
            $analysis[] = sprintf('El escenario %s cumple los KPIs definidos.', $scenarioName);
            $recommendations[] = sprintf('Mantener la ejecución del escenario %s en el plan de benchmarks.', $scenarioName);
        }

        return [
            'status' => $status,
            'analysis' => array_values(array_unique($analysis)),
            'recommendations' => array_values(array_unique($recommendations)),
        ];
    }

    /**
     * @param array<int, string> $analysis
     * @param array<int, string> $issues
     * @param array<int, string> $missing
     * @param array<int, string> $recommendations
     */
    private static function checkMaxThreshold(
        array &$analysis,
        array &$issues,
        array &$missing,
        array &$recommendations,
        ?float $value,
        float $threshold,
        string $label,
    ): void {
        if ($value === null) {
            $missing[] = $label;
            $analysis[] = sprintf('%s no disponible para evaluación.', $label);
            return;
        }

        if ($value > $threshold) {
            $issues[] = sprintf('%s %.2f ms supera el umbral %.0f ms.', $label, $value, $threshold);
            $analysis[] = end($issues);
            $recommendations[] = sprintf('Revisar reglas y navegación para reducir %s.', $label);
        }
    }

    /**
     * @param array<string, mixed> $sources
     * @return array{analysis: array<int, string>, recommendations: array<int, string>, issues: array<int, string>}
     */
    private static function evaluateBaselines(array $sources): array
    {
        $analysis = [];
        $recommendations = [];
        $issues = [];

        $baseline = self::loadBaselines();
        if ($baseline === []) {
            return ['analysis' => $analysis, 'recommendations' => $recommendations, 'issues' => $issues];
        }

        $scenarios = self::selectPhpBenchScenarios($sources);
        if ($scenarios === []) {
            return ['analysis' => $analysis, 'recommendations' => $recommendations, 'issues' => $issues];
        }

        foreach ($scenarios as $scenarioName => $metrics) {
            if (!is_array($metrics)) {
                continue;
            }

            $evaluation = self::evaluateBaselineScenario($scenarioName, $metrics, $baseline);
            $analysis = array_merge($analysis, $evaluation['analysis']);
            $recommendations = array_merge($recommendations, $evaluation['recommendations']);
            $issues = array_merge($issues, $evaluation['issues']);
        }

        return ['analysis' => $analysis, 'recommendations' => $recommendations, 'issues' => $issues];
    }

    /**
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $baseline
     * @return array{analysis: array<int, string>, recommendations: array<int, string>, issues: array<int, string>}
     */
    private static function evaluateBaselineScenario(string $scenarioName, array $metrics, array $baseline): array
    {
        $analysis = [];
        $recommendations = [];
        $issues = [];

        $baselineScenario = $baseline['scenarios'][$scenarioName] ?? null;
        if (!is_array($baselineScenario)) {
            return ['analysis' => $analysis, 'recommendations' => $recommendations, 'issues' => $issues];
        }

        $latency = $metrics['latency_ms'] ?? [];
        $baselineLatency = $baselineScenario['latency_ms'] ?? [];
        foreach (['p50', 'p95', 'p99'] as $percentile) {
            if (isset($latency[$percentile], $baselineLatency[$percentile])) {
                $current = (float) $latency[$percentile];
                $limit = (float) $baselineLatency[$percentile];
                if ($current > $limit) {
                    $issues[] = sprintf(
                        'Latencia %s del escenario %s (%.2f ms) supera el baseline %.2f ms.',
                        $percentile,
                        $scenarioName,
                        $current,
                        $limit,
                    );
                    $analysis[] = end($issues);
                    $recommendations[] = sprintf(
                        'Comparar el escenario %s con su baseline y aislar la regresión de latencia.',
                        $scenarioName,
                    );
                }
            }
        }

        if (isset($metrics['throughput']['nodes_per_second'], $baselineScenario['throughput']['nodes_per_second'])) {
            $current = (float) $metrics['throughput']['nodes_per_second'];
            $baselineValue = (float) $baselineScenario['throughput']['nodes_per_second'];
            $tolerance = isset($baseline['throughput_degradation_pct']) ? (float) $baseline['throughput_degradation_pct'] : 0.0;
            $minimum = $baselineValue * (1 - ($tolerance / 100));
            if ($current < $minimum) {
                $issues[] = sprintf(
                    'Throughput del escenario %s (%.2f ops/s) por debajo del baseline %.2f ops/s (tolerancia %.1f%%).',
                    $scenarioName,
                    $current,
                    $baselineValue,
                    $tolerance,
                );
                $analysis[] = end($issues);
                $recommendations[] = sprintf(
                    'Revisar el benchmark %s para recuperar throughput frente al baseline.',
                    $scenarioName,
                );
            }
        }

        if (isset($metrics['memory_mb']['peak'], $baselineScenario['memory_mb']['peak'])) {
            $current = (float) $metrics['memory_mb']['peak'];
            $limit = (float) $baselineScenario['memory_mb']['peak'];
            if ($current > $limit) {
                $issues[] = sprintf(
                    'Memoria pico del escenario %s (%.2f MB) supera el baseline %.2f MB.',
                    $scenarioName,
                    $current,
                    $limit,
                );
                $analysis[] = end($issues);
                $recommendations[] = sprintf(
                    'Reducir consumo de memoria en el escenario %s o actualizar baseline si el cambio es esperado.',
                    $scenarioName,
                );
            }
        }

        return ['analysis' => $analysis, 'recommendations' => $recommendations, 'issues' => $issues];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadBaselines(): array
    {
        if (!is_file(self::BASELINE_PATH)) {
            return [];
        }

        $contents = file_get_contents(self::BASELINE_PATH);
        if ($contents === false) {
            return [];
        }

        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            return [];
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $sources
     * @return array<string, array<string, mixed>>
     */
    private static function selectPhpBenchScenarios(array $sources): array
    {
        if (!isset($sources['phpbench']['scenarios']) || !is_array($sources['phpbench']['scenarios'])) {
            return [];
        }

        $scenarios = [];
        foreach ($sources['phpbench']['scenarios'] as $name => $metrics) {
            if (!is_string($name) || !is_array($metrics)) {
                continue;
            }

            $scenarios[$name] = $metrics;
        }

        return $scenarios;
    }

    /**
     * @param array<string, mixed> $summary
     */
    private static function renderSummary(array $summary): string
    {
        $lines = [];
        $ttnn = $summary['ttnn_ms'] ?? [];

        $lines[] = sprintf('- TTNN p95: %s ms', self::formatValue($ttnn['p95'] ?? null));
        $lines[] = sprintf('- TTNN p99: %s ms', self::formatValue($ttnn['p99'] ?? null));
        $lines[] = sprintf('- TTNN max: %s ms', self::formatValue($ttnn['max'] ?? null));
        $lines[] = sprintf(
            '- Throughput: %s ops/s',
            self::formatValue($summary['throughput_ops_per_sec'] ?? null),
        );
        $lines[] = sprintf('- Resultado: %s', $summary['status'] ?? 'TBD');

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $kpis
     */
    private static function renderKpis(array $kpis): string
    {
        $rows = [
            ['KPI', 'Valor'],
            ['---', '---'],
        ];

        $ttnn = $kpis['ttnn_ms'] ?? [];

        $rows[] = ['TTNN p50 (ms)', self::formatValue($ttnn['p50'] ?? null)];
        $rows[] = ['TTNN p95 (ms)', self::formatValue($ttnn['p95'] ?? null)];
        $rows[] = ['TTNN p99 (ms)', self::formatValue($ttnn['p99'] ?? null)];
        $rows[] = ['Throughput (ops/s)', self::formatValue($kpis['throughput_ops_per_sec'] ?? null)];
        $rows[] = ['ConditionEvaluator p95 (ms)', self::formatValue($kpis['condition_eval_latency_ms'] ?? null)];
        $rows[] = ['Loader latency p95 (ms)', self::formatValue($kpis['loader_latency_ms'] ?? null)];
        $rows[] = ['CPU usage (%)', self::formatValue($kpis['cpu_usage_pct'] ?? null)];
        $rows[] = ['Memory peak (MB)', self::formatValue($kpis['memory_mb'] ?? null)];
        $rows[] = ['Error rate', self::formatValue($kpis['error_rate'] ?? null)];

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = sprintf('| %s | %s |', $row[0], $row[1]);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $charts
     */
    private static function renderCharts(array $charts): string
    {
        if ($charts === []) {
            return 'N/D';
        }

        $lines = [];

        if (isset($charts['latency_percentiles']) && is_array($charts['latency_percentiles'])) {
            $latency = $charts['latency_percentiles'];
            $lines[] = sprintf(
                '- Percentiles de latencia (ms): p50=%s, p95=%s, p99=%s, max=%s',
                self::formatValue($latency['p50'] ?? null),
                self::formatValue($latency['p95'] ?? null),
                self::formatValue($latency['p99'] ?? null),
                self::formatValue($latency['max'] ?? null),
            );
        }

        if (isset($charts['throughput_ops_per_sec'])) {
            $lines[] = sprintf(
                '- Throughput promedio (ops/s): %s',
                self::formatValue($charts['throughput_ops_per_sec']),
            );
        }

        return $lines === [] ? 'N/D' : implode("\n", $lines);
    }

    /**
     * @param array<string, array<string, mixed>> $scenarios
     */
    private static function renderScenarioLatencyTable(array $scenarios): string
    {
        $rows = [
            ['Escenario', 'p50 (ms)', 'p95 (ms)', 'p99 (ms)', 'max (ms)'],
            ['---', '---', '---', '---', '---'],
        ];

        foreach (self::orderedScenarioNames($scenarios) as $scenarioName) {
            $latency = $scenarios[$scenarioName]['latency_ms'] ?? [];
            $rows[] = [
                $scenarioName,
                self::formatValue($latency['p50'] ?? null),
                self::formatValue($latency['p95'] ?? null),
                self::formatValue($latency['p99'] ?? null),
                self::formatValue($latency['max'] ?? null),
            ];
        }

        return self::renderTable($rows);
    }

    /**
     * @param array<string, array<string, mixed>> $scenarios
     */
    private static function renderScenarioThroughputTable(array $scenarios): string
    {
        $rows = [
            ['Escenario', 'Ops/s'],
            ['---', '---'],
        ];

        foreach (self::orderedScenarioNames($scenarios) as $scenarioName) {
            $throughput = $scenarios[$scenarioName]['throughput_ops_per_sec'] ?? null;
            $rows[] = [
                $scenarioName,
                self::formatValue(is_numeric($throughput) ? (float) $throughput : null),
            ];
        }

        return self::renderTable($rows);
    }

    /**
     * @param array<string, array<string, mixed>> $scenarios
     */
    private static function renderScenarioMemoryTable(array $scenarios): string
    {
        $rows = [
            ['Escenario', 'Memoria pico (MB)'],
            ['---', '---'],
        ];

        foreach (self::orderedScenarioNames($scenarios) as $scenarioName) {
            $memory = $scenarios[$scenarioName]['memory_mb'] ?? null;
            $rows[] = [
                $scenarioName,
                self::formatValue(is_numeric($memory) ? (float) $memory : null),
            ];
        }

        return self::renderTable($rows);
    }

    /**
     * @param array<string, array<string, mixed>> $scenarios
     */
    private static function renderScenarioStatusTable(array $scenarios): string
    {
        $rows = [
            ['Escenario', 'Estado'],
            ['---', '---'],
        ];

        foreach (self::orderedScenarioNames($scenarios) as $scenarioName) {
            $status = $scenarios[$scenarioName]['status'] ?? 'NEEDS_DATA';
            $rows[] = [
                $scenarioName,
                is_string($status) ? $status : 'NEEDS_DATA',
            ];
        }

        return self::renderTable($rows);
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private static function renderTable(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = sprintf('| %s |', implode(' | ', $row));
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<int, string> $items
     */
    private static function renderList(array $items, string $emptyLabel): string
    {
        if ($items === []) {
            return $emptyLabel;
        }

        $lines = [];
        foreach ($items as $item) {
            $lines[] = sprintf('- %s', $item);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $sources
     */
    private static function renderSources(array $sources): string
    {
        if ($sources === []) {
            return 'N/D';
        }

        $lines = [];
        foreach (array_keys($sources) as $source) {
            $lines[] = sprintf('- %s', $source);
        }

        return implode("\n", $lines);
    }

    private static function formatValue(?float $value): string
    {
        if ($value === null) {
            return 'N/D';
        }

        if (abs($value - round($value)) < 0.0001) {
            return (string) (int) round($value);
        }

        return number_format($value, 2, '.', '');
    }
}

if (PHP_SAPI === 'cli' && basename(__FILE__) === basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    $options = getopt('', ['template::', 'phpbench::', 'k6::', 'locust::', 'metrics::', 'output::', 'output-json::']);

    $templatePath = $options['template'] ?? PerformanceReportGenerator::defaultTemplatePath();
    $phpbenchPath = $options['phpbench'] ?? null;
    $k6Path = $options['k6'] ?? null;
    $locustPath = $options['locust'] ?? null;
    $metricsPath = $options['metrics'] ?? null;
    $outputMarkdown = $options['output'] ?? null;
    $outputJson = $options['output-json'] ?? null;

    if ($phpbenchPath === null && $k6Path === null && $locustPath === null && $metricsPath === null) {
        fwrite(STDERR, "Usage: php tools/benchmarks/performance_report.php --phpbench=path.json --k6=summary.json --locust=locust.json --metrics=kpis.json --output=report.md --output-json=report.json\n");
        exit(2);
    }

    if (!is_file($templatePath)) {
        fwrite(STDERR, sprintf("Template not found: %s\n", $templatePath));
        exit(2);
    }

    $sources = [];

    if ($phpbenchPath !== null) {
        $sources['phpbench'] = PerformanceReportGenerator::parsePhpBench(
            PerformanceReportGeneratorHelper::readJsonFile($phpbenchPath),
        );
    }

    if ($k6Path !== null) {
        $sources['k6'] = PerformanceReportGenerator::parseK6(
            PerformanceReportGeneratorHelper::readJsonFile($k6Path),
        );
    }

    if ($locustPath !== null) {
        $sources['locust'] = PerformanceReportGenerator::parseLocust(
            PerformanceReportGeneratorHelper::readJsonFile($locustPath),
        );
    }

    if ($metricsPath !== null) {
        $sources['metrics'] = PerformanceReportGenerator::parseMetrics(
            PerformanceReportGeneratorHelper::readJsonFile($metricsPath),
        );
    }

    $report = PerformanceReportGenerator::buildReport($sources);
    $template = file_get_contents($templatePath);

    if ($template === false) {
        fwrite(STDERR, sprintf("Unable to read template: %s\n", $templatePath));
        exit(2);
    }

    $markdown = PerformanceReportGenerator::renderMarkdown($template, $report);

    if ($outputMarkdown !== null) {
        $written = file_put_contents($outputMarkdown, $markdown);
        if ($written === false) {
            fwrite(STDERR, sprintf("Unable to write Markdown report: %s\n", $outputMarkdown));
            exit(2);
        }
    } else {
        fwrite(STDOUT, $markdown . "\n");
    }

    if ($outputJson !== null) {
        $encoded = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $written = file_put_contents($outputJson, $encoded);
        if ($written === false) {
            fwrite(STDERR, sprintf("Unable to write JSON report: %s\n", $outputJson));
            exit(2);
        }
    }
}

final class PerformanceReportGeneratorHelper
{
    /**
     * @return array<string, mixed>
     */
    public static function readJsonFile(string $path): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException(sprintf('File not found: %s', $path));
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read file: %s', $path));
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('JSON content invalid in %s', $path));
        }

        return $decoded;
    }
}
