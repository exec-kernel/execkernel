<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BenchmarkCliTest extends TestCase
{
    public function testBenchmarkCompareReturnsSuccessMessage(): void
    {
        require_once __DIR__.'/fixtures/measurement.php';
        $baseline=\ExecKernel\Benchmarks\MeasurementReport::reference(benchmarkMeasurementFixture());
        $report=benchmarkMeasurementFixture(1);
        $baselinePath = $this->writeTempJson($baseline);
        $reportPath = $this->writeTempJson($report);

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s bench --compare --baseline=%s --report=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($baselinePath),
            escapeshellarg($reportPath),
        ));

        @unlink($baselinePath);
        @unlink($reportPath);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('All benchmark scenarios are within baseline.', $output);
    }

    public function testBenchmarkCompareReportsRegression(): void
    {
        require_once __DIR__.'/fixtures/measurement.php';
        $baseline=\ExecKernel\Benchmarks\MeasurementReport::reference(benchmarkMeasurementFixture());
        $report=benchmarkMeasurementFixture(2);
        $baselinePath = $this->writeTempJson($baseline);
        $reportPath = $this->writeTempJson($report);

        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s bench --compare --baseline=%s --report=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($baselinePath),
            escapeshellarg($reportPath),
        ));

        @unlink($baselinePath);
        @unlink($reportPath);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('Scenario S1 latency', $output);
    }

    public function testBenchmarkReportWithLocustAndMetrics(): void
    {
        $locustPath = __DIR__ . '/fixtures/locust_summary.json';
        $metricsPath = __DIR__ . '/fixtures/metrics_kpis.json';
        $outputPath = tempnam(sys_get_temp_dir(), 'benchmark_report_');

        if ($outputPath === false) {
            throw new RuntimeException('Unable to create temp file.');
        }

        unlink($outputPath); // output artifacts must not already exist
        [$exitCode, $output] = $this->runCommand(sprintf(
            '%s %s bench --report --locust=%s --metrics=%s --output=%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../../bin/execkernel'),
            escapeshellarg($locustPath),
            escapeshellarg($metricsPath),
            escapeshellarg($outputPath),
        ));

        $reportContents = file_get_contents($outputPath);
        @unlink($outputPath);

        if ($reportContents === false) {
            throw new RuntimeException('Unable to read report output.');
        }

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('| ConditionEvaluator p95 (ms) | 1.50 |', $reportContents);
        self::assertStringContainsString('| Loader latency p95 (ms) | 3.20 |', $reportContents);
        self::assertStringContainsString('| CPU usage (%) | 75.40 |', $reportContents);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeTempJson(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'benchmark_cli_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temp file.');
        }

        $written = file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
        if ($written === false) {
            throw new RuntimeException('Unable to write temp file.');
        }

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
}
