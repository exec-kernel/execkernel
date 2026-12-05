<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/benchmarks/performance_report.php';

final class PerformanceReportGeneratorTest extends TestCase
{
    public function testParsesPhpBenchReport(): void
    {
        $payload = $this->readFixture('phpbench_report.json');

        $metrics = PerformanceReportGenerator::parsePhpBench($payload);

        self::assertArrayHasKey('scenarios', $metrics);
        self::assertArrayHasKey('S1', $metrics['scenarios']);
        self::assertSame(4.2, $metrics['scenarios']['S1']['latency_ms']['p50']);
        self::assertSame(12.8, $metrics['scenarios']['S1']['latency_ms']['p95']);
        self::assertSame(18.5, $metrics['scenarios']['S1']['latency_ms']['p99']);
        self::assertSame(15000.0, $metrics['scenarios']['S1']['throughput']['nodes_per_second']);
        self::assertSame(32.0, $metrics['scenarios']['S1']['memory_mb']['peak']);
        self::assertSame(6.5, $metrics['scenarios']['S2']['latency_ms']['p50']);
        self::assertSame(18.0, $metrics['scenarios']['S2']['latency_ms']['p95']);
        self::assertSame(28.0, $metrics['scenarios']['S2']['latency_ms']['p99']);
        self::assertSame(60000.0, $metrics['scenarios']['S2']['throughput']['nodes_per_second']);
        self::assertSame(40.0, $metrics['scenarios']['S2']['memory_mb']['peak']);
    }

    public function testParsesK6Summary(): void
    {
        $payload = $this->readFixture('k6_summary.json');

        $metrics = PerformanceReportGenerator::parseK6($payload);

        self::assertSame(10.5, $metrics['latency_ms']['p50']);
        self::assertSame(25.1, $metrics['latency_ms']['p95']);
        self::assertSame(40.2, $metrics['latency_ms']['p99']);
        self::assertSame(55.0, $metrics['latency_ms']['max']);
        self::assertSame(5200.5, $metrics['throughput']['requests_per_second']);
        self::assertSame(0.01, $metrics['error_rate']);
        self::assertSame(200.0, $metrics['vus']);
    }

    public function testBuildReportPrefersK6Latency(): void
    {
        $phpbenchMetrics = PerformanceReportGenerator::parsePhpBench($this->readFixture('phpbench_report.json'));
        $k6Metrics = PerformanceReportGenerator::parseK6($this->readFixture('k6_summary.json'));

        $report = PerformanceReportGenerator::buildReport([
            'phpbench' => $phpbenchMetrics,
            'k6' => $k6Metrics,
        ]);

        self::assertSame(25.1, $report['summary']['ttnn_ms']['p95']);
        self::assertSame(40.2, $report['summary']['ttnn_ms']['p99']);
        self::assertSame(55.0, $report['summary']['ttnn_ms']['max']);
        self::assertSame(5200.5, $report['summary']['throughput_ops_per_sec']);
        self::assertSame(32.0, $report['kpis']['memory_mb']);
        self::assertSame('FAIL', $report['summary']['status']);
    }

    public function testParsesLocustSummary(): void
    {
        $payload = $this->readFixture('locust_summary.json');

        $metrics = PerformanceReportGenerator::parseLocust($payload);

        self::assertSame(12.5, $metrics['latency_ms']['p50']);
        self::assertSame(15.2, $metrics['latency_ms']['avg']);
        self::assertSame(40.0, $metrics['latency_ms']['max']);
        self::assertSame(350.0, $metrics['throughput']['requests_per_second']);
        self::assertSame(0.01, $metrics['error_rate']);
    }

    public function testBuildReportIncludesSupplementalKpis(): void
    {
        $metrics = PerformanceReportGenerator::parseMetrics($this->readFixture('metrics_kpis.json'));

        $report = PerformanceReportGenerator::buildReport([
            'metrics' => $metrics,
        ]);

        self::assertSame(1.5, $report['kpis']['condition_eval_latency_ms']);
        self::assertSame(3.2, $report['kpis']['loader_latency_ms']);
        self::assertSame(75.4, $report['kpis']['cpu_usage_pct']);
    }

    public function testBuildReportAddsRecommendationsOnDegradation(): void
    {
        $phpbenchMetrics = PerformanceReportGenerator::parsePhpBench($this->readFixture('phpbench_report.json'));
        $k6Metrics = PerformanceReportGenerator::parseK6($this->readFixture('k6_summary.json'));

        $report = PerformanceReportGenerator::buildReport([
            'phpbench' => $phpbenchMetrics,
            'k6' => $k6Metrics,
        ]);

        self::assertNotSame('TBD', $report['summary']['status']);
        self::assertNotEmpty($report['analysis']);
        self::assertNotEmpty($report['recommendations']);
    }

    public function testBuildReportIncludesScenarioSummaries(): void
    {
        $phpbenchMetrics = PerformanceReportGenerator::parsePhpBench($this->readFixture('phpbench_report.json'));

        $report = PerformanceReportGenerator::buildReport([
            'phpbench' => $phpbenchMetrics,
        ]);

        self::assertArrayHasKey('scenario_summaries', $report);
        self::assertSame('FAIL', $report['scenario_summaries']['S1']['status']);
        self::assertSame('PASS', $report['scenario_summaries']['S2']['status']);
        self::assertSame(28.0, $report['scenario_summaries']['S2']['latency_ms']['p99']);
        self::assertSame(60000.0, $report['scenario_summaries']['S2']['throughput_ops_per_sec']);
        self::assertSame(40.0, $report['scenario_summaries']['S2']['memory_mb']);
        self::assertSame('FAIL', $report['scenario_summaries']['S4']['status']);
    }

    public function testRendersMarkdownReport(): void
    {
        $phpbenchMetrics = PerformanceReportGenerator::parsePhpBench($this->readFixture('phpbench_report.json'));
        $k6Metrics = PerformanceReportGenerator::parseK6($this->readFixture('k6_summary.json'));

        $report = PerformanceReportGenerator::buildReport([
            'phpbench' => $phpbenchMetrics,
            'k6' => $k6Metrics,
        ]);

        $report['generated_at'] = '2024-01-01T00:00:00Z';
        $template = file_get_contents(PerformanceReportGenerator::defaultTemplatePath());

        if ($template === false) {
            throw new RuntimeException('Unable to read report template.');
        }

        $markdown = PerformanceReportGenerator::renderMarkdown($template, $report);

        self::assertStringContainsString('ExecKernel Performance Report', $markdown);
        self::assertStringContainsString('2024-01-01T00:00:00Z', $markdown);
        self::assertStringContainsString('- TTNN p95: 25.10 ms', $markdown);
        self::assertStringContainsString('| TTNN p99 (ms) | 40.20 |', $markdown);
        self::assertStringContainsString('| Throughput (ops/s) | 5200.50 |', $markdown);
        self::assertStringContainsString('| S1 | 4.20 | 12.80 | 18.50 | N/D |', $markdown);
        self::assertStringContainsString('| S2 | 60000 |', $markdown);
        self::assertStringContainsString('| S4 | FAIL |', $markdown);
        self::assertStringNotContainsString('{{summary}}', $markdown);
    }

    /**
     * @return array<string, mixed>
     */
    private function readFixture(string $name): array
    {
        $path = __DIR__ . '/fixtures/' . $name;
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read fixture: %s', $path));
        }

        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Fixture invalid: %s', $path));
        }

        return $decoded;
    }
}
