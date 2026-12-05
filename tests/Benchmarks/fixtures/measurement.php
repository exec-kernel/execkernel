<?php
declare(strict_types=1);
use ExecKernel\Benchmarks\MeasurementReport;

function benchmarkMeasurementFixture(int $factor=1):array
{
    return [
        'schema'=>MeasurementReport::SCHEMA,'kind'=>'measurement','units'=>MeasurementReport::UNITS,
        'source_revision'=>str_repeat('a',40),'environment'=>[
            'php_version'=>'8.2.34','cpu'=>'test','architecture'=>'x86_64','environment_id'=>'test',
            'composer_lock_sha256'=>str_repeat('b',64),'harness_sha256'=>str_repeat('c',64),
            'mode'=>'plain','budget_clock'=>'null_explicit',
        ],
        'protocol'=>['sessions_per_run'=>2,'repetitions'=>1,'warmup_sessions'=>1,'latency_scope'=>'verified_start_choose_save_load'],
        'scenarios'=>['S1'=>[
            'workload'=>['graph_code'=>'fixture','nodes'=>3,'edges'=>2,'path'=>[0,-7],'terminal'=>9,
                'conditions_on_path'=>0,'max_conditions_per_edge'=>0,'storage'=>'none'],
            'runs'=>[['completed_sessions'=>2,'errors'=>0,'elapsed_ns'=>30_000_000*$factor,
                'memory_peak_bytes'=>1_000_000*$factor,'memory_allocated_peak_bytes'=>2_000_000*$factor,
                'start_ns'=>[1_000_000*$factor,2_000_000*$factor],
                'transition_ns'=>[1_000_000*$factor,2_000_000*$factor,3_000_000*$factor,4_000_000*$factor],
                'session_ns'=>[8_000_000*$factor,10_000_000*$factor],
            ]],
        ]],
    ];
}
