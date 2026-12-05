<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/validators/benchmark_compare.php';

final class BenchmarkBaselineTest extends TestCase
{
    public function testComparatorAcceptsReportWithinBaseline(): void
    {
        require_once __DIR__.'/fixtures/measurement.php';
        $baseline=\ExecKernel\Benchmarks\MeasurementReport::reference(benchmarkMeasurementFixture());
        $report=benchmarkMeasurementFixture(1);
        $baselinePath = $this->writeTempJson($baseline);
        $reportPath = $this->writeTempJson($report);

        $comparator = BenchmarkBaselineComparator::fromFile($baselinePath);
        $result = $comparator->compareFile($reportPath);

        self::assertSame([], $result['missing']);
        self::assertSame([], $result['regressions']);
    }

    public function testComparatorFlagsRegression(): void
    {
        require_once __DIR__.'/fixtures/measurement.php';
        $baseline=\ExecKernel\Benchmarks\MeasurementReport::reference(benchmarkMeasurementFixture());
        $report=benchmarkMeasurementFixture(2);
        $baselinePath = $this->writeTempJson($baseline);
        $reportPath = $this->writeTempJson($report);

        $comparator = BenchmarkBaselineComparator::fromFile($baselinePath);
        $result = $comparator->compareFile($reportPath);

        self::assertCount(0, $result['missing']);
        self::assertCount(13, $result['regressions']);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeTempJson(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'baseline_');
        if ($path === false) {
            throw new RuntimeException('Unable to create temp file.');
        }

        $written = file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
        if ($written === false) {
            throw new RuntimeException('Unable to write temp file.');
        }

        return $path;
    }
}
