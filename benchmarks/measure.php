<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';
require __DIR__.'/MeasurementReport.php';

use ExecKernel\Benchmarks\MeasurementReport;
use ExecKernel\Benchmarks\ScenarioWorkload;

function optionInt(array $options,string $name,int $default,int $min,int $max):int
{
    $value=$options[$name]??(string)$default;
    if (!is_string($value)||preg_match('/^[1-9][0-9]*$/D',$value)!==1) { throw new InvalidArgumentException('Invalid --'.$name); }
    $parsed=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    if ($parsed===false) { throw new InvalidArgumentException('Out of range --'.$name); }
    return $parsed;
}
try {
    $options=getopt('',['scenario:','sessions:','repetitions:','warmup:','mode:','budget-clock:','source-revision:','environment-id:'], $index);
    if ($index!==count($argv)) { throw new InvalidArgumentException('Unexpected benchmark argument.'); }
    $n=optionInt($options,'sessions',20,1,1000);
    $repetitions=optionInt($options,'repetitions',5,1,20);
    $warmup=optionInt($options,'warmup',3,1,100);
    $mode=$options['mode']??'plain';
    $budgetClock=$options['budget-clock']??'null_explicit';
    $revision=$options['source-revision']??'';
    $environmentId=$options['environment-id']??'';
    $scenario=$options['scenario']??'';
    if (!is_string($scenario)||!in_array($scenario,ScenarioWorkload::SCENARIOS,true)
        ||!is_string($mode)||!in_array($mode,['plain','prometheus'],true)
        ||!is_string($budgetClock)||!in_array($budgetClock,['null_explicit','monotonic'],true)
        ||!is_string($revision)||preg_match('/^[0-9a-f]{40}$/D',$revision)!==1
        ||!is_string($environmentId)||$environmentId==='') {
        throw new InvalidArgumentException('Required: --scenario=S1..S5 --source-revision=<git sha> --environment-id=<environment identity>.');
    }
    $root=dirname(__DIR__);
    $hashes=[];
    foreach (['benchmarks/ScenarioWorkload.php','benchmarks/MeasurementReport.php','benchmarks/measure.php','tests/Fixtures/Benchmarks/GraphFixtures.php'] as $file) {
        $hashes[$file]=hash_file('sha256',$root.'/'.$file);
    }
    $cpu=php_uname('m');
    $cpuinfo=@file_get_contents('/proc/cpuinfo');
    if (is_string($cpuinfo)&&preg_match('/^model name\s*:\s*(.+)$/m',$cpuinfo,$match)===1) { $cpu=trim($match[1]); }
    $environment=[
        'environment_id'=>$environmentId,'php_version'=>PHP_VERSION,'architecture'=>php_uname('m'),'cpu'=>$cpu,
        'kernel'=>php_uname('r'),'memory_limit'=>(string)ini_get('memory_limit'),
        'opcache_cli'=>(string)ini_get('opcache.enable_cli'),'jit'=>(string)ini_get('opcache.jit'),
        'cpu_quota'=>trim((string)@file_get_contents('/sys/fs/cgroup/cpu.max')),
        'memory_quota'=>trim((string)@file_get_contents('/sys/fs/cgroup/memory.max')),
        'composer_lock_sha256'=>hash_file('sha256',$root.'/composer.lock'),
        'harness_sha256'=>hash('sha256',json_encode($hashes,JSON_THROW_ON_ERROR)),
        'mode'=>$mode,'budget_clock'=>$budgetClock,
    ];
    $workload=new ScenarioWorkload($scenario,$mode,$budgetClock);
    $desc=$workload->description();
    if ($n*$repetitions*count($desc['path'])>500000) { throw new InvalidArgumentException('Too many transition samples.'); }
    try {
        for ($i=0;$i<$warmup;++$i) { $workload->run(false); }
        $runs=[];
        for ($rep=0;$rep<$repetitions;++$rep) {
            $startNs=[];$transitionNs=[];$sessionNs=[];
            memory_reset_peak_usage();
            $at=hrtime(true);
            for ($i=0;$i<$n;++$i) {
                $result=$workload->run();
                $startNs[]=$result['start_ns'];$sessionNs[]=$result['session_ns'];
                foreach ($result['transition_ns'] as $sample) { $transitionNs[]=$sample; }
            }
            $runs[]=['completed_sessions'=>$n,'errors'=>0,'elapsed_ns'=>hrtime(true)-$at,
                'memory_peak_bytes'=>memory_get_peak_usage(false),'memory_allocated_peak_bytes'=>memory_get_peak_usage(true),
                'start_ns'=>$startNs,'transition_ns'=>$transitionNs,'session_ns'=>$sessionNs];
        }
    } finally { $workload->close(); }
    $report=['schema'=>MeasurementReport::SCHEMA,'kind'=>'measurement','units'=>MeasurementReport::UNITS,
        'source_revision'=>$revision,'environment'=>$environment,'protocol'=>[
            'sessions_per_run'=>$n,'repetitions'=>$repetitions,'warmup_sessions'=>$warmup,'latency_scope'=>'verified_start_choose_save_load',
        ],'scenarios'=>[$scenario=>['workload'=>$desc,'runs'=>$runs]]];
    MeasurementReport::summarize($report);
    echo json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),PHP_EOL;
} catch (Throwable $failure) {
    fwrite(STDERR,$failure::class.': '.$failure->getMessage().PHP_EOL);
    exit(2);
}
