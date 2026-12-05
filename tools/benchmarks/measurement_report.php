<?php

declare(strict_types=1);

require_once __DIR__.'/../../benchmarks/MeasurementReport.php';

use ExecKernel\Benchmarks\MeasurementReport;

function readMeasurement(string $path):array
{
    $raw=file_get_contents($path);
    if ($raw===false) { throw new RuntimeException('Cannot read measurement.'); }
    $report=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($report)) { throw new InvalidArgumentException('Invalid measurement file.'); }
    return $report;
}

try {
    $action=$argv[1]??'';
    if ($action==='merge'&&count($argv)>2) {
        $merged=null;
        foreach (array_slice($argv,2) as $path) {
            $report=readMeasurement($path);
            MeasurementReport::summarize($report);
            if ($merged===null) { $merged=$report;continue; }
            foreach (['schema','kind','units','source_revision','environment','protocol'] as $key) {
                if ($merged[$key]!==$report[$key]) { throw new InvalidArgumentException('Incomparable measurement files: '.$key); }
            }
            if (array_intersect_key($merged['scenarios'],$report['scenarios'])!==[]) {
                throw new InvalidArgumentException('Duplicate measured scenario.');
            }
            $merged['scenarios']+=$report['scenarios'];
        }
        ksort($merged['scenarios']);
        MeasurementReport::summarize($merged);
        echo json_encode($merged,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),PHP_EOL;
    } elseif (in_array($action,['reference','markdown','summary'],true)&&count($argv)===3) {
        $report=readMeasurement($argv[2]);
        if ($action==='markdown') { echo MeasurementReport::markdown($report); }
        else {
            $data=$action==='reference'?MeasurementReport::reference($report):MeasurementReport::summarize($report);
            echo json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_PRESERVE_ZERO_FRACTION),PHP_EOL;
        }
    } else {
        throw new InvalidArgumentException('Usage: measurement_report.php merge <measurements...> | reference|markdown|summary <measurement.json>');
    }
} catch (Throwable $failure) {
    fwrite(STDERR,$failure::class.': '.$failure->getMessage().PHP_EOL);
    exit(2);
}
