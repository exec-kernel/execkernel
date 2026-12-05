<?php

declare(strict_types=1);

require_once __DIR__.'/../../benchmarks/MeasurementReport.php';

use ExecKernel\Benchmarks\MeasurementReport;

/** Only measured references and verified sample reports are comparable. */
final class BenchmarkBaselineComparator
{
    public function __construct(private readonly array $baseline)
    {
        if (($baseline['schema']??null)!==MeasurementReport::SCHEMA||($baseline['kind']??null)!=='reference') {
            throw new InvalidArgumentException('Use a measured reference, not historical targets or PHPBench iteration averages.');
        }
    }

    public static function fromFile(string $baselinePath):self
    {
        return new self(self::readJsonFile($baselinePath));
    }

    public function compareFile(string $reportPath):array
    {
        return $this->compare(self::readJsonFile($reportPath));
    }

    public function compare(array $report):array
    {
        return MeasurementReport::compare($this->baseline,$report);
    }

    private static function readJsonFile(string $path):array
    {
        if (!is_file($path)||($contents=file_get_contents($path))===false) {
            throw new InvalidArgumentException('Unable to read benchmark evidence.');
        }
        $data=json_decode($contents,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data)) { throw new InvalidArgumentException('Invalid benchmark evidence.'); }
        return $data;
    }
}

if (PHP_SAPI==='cli'&&basename(__FILE__)===basename((string)($_SERVER['SCRIPT_FILENAME']??''))) {
    try {
        $options=getopt('',['baseline:','report:']);
        $baseline=$options['baseline']??$argv[1]??null;
        $report=$options['report']??$argv[2]??null;
        if (!is_string($baseline)||!is_string($report)) { throw new InvalidArgumentException('Usage: benchmark_compare.php --baseline=<reference.json> --report=<measurement.json>'); }
        $result=BenchmarkBaselineComparator::fromFile($baseline)->compareFile($report);
        foreach (array_merge($result['missing'],$result['regressions']) as $message) { fwrite(STDERR,$message.PHP_EOL); }
        if ($result['missing']!==[]) { exit(2); }
        if ($result['regressions']!==[]) { exit(1); }
        echo "All benchmark scenarios are within baseline.\n";
    } catch (Throwable $failure) {
        fwrite(STDERR,$failure->getMessage().PHP_EOL);
        exit(2);
    }
}
