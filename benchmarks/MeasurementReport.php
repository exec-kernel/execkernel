<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks;

/** Canonical measured samples, independent of PHPBench iteration averages. */
final class MeasurementReport
{
    public const SCHEMA='execkernel.performance.v2';
    private const SCENARIOS=['S1','S2','S3','S4','S5'];
    private const MAX_SAMPLES=500000;
    public const UNITS=['samples'=>'ns','latency'=>'ms','throughput'=>'completed_transitions_or_sessions/s','memory'=>'bytes'];

    private static function require(bool $condition,string $message):void
    {
        if (!$condition) { throw new \InvalidArgumentException($message); }
    }

    private static function integer(mixed $value,int $min,int $max,string $field):int
    {
        self::require(is_int($value)&&$value>=$min&&$value<=$max,'Invalid '.$field);
        return $value;
    }

    public static function finite(mixed $value,string $field):float
    {
        self::require((is_int($value)||is_float($value))&&is_finite((float)$value)&&$value>=0,'Invalid '.$field);
        return (float)$value;
    }

    private static function identity(array $report,string $kind):void
    {
        self::require(($report['schema']??null)===self::SCHEMA&&($report['kind']??null)===$kind,'Unsupported benchmark evidence format.');
        self::require(($report['units']??null)===self::UNITS,'Benchmark units are missing or incompatible.');
        $env=$report['environment']??null;
        self::require(is_array($env)&&$env!==[],'Missing benchmark environment.');
        foreach (['php_version','cpu','architecture','environment_id','composer_lock_sha256','harness_sha256','mode','budget_clock'] as $key) {
            self::require(is_string($env[$key]??null)&&$env[$key]!=='','Missing environment field '.$key);
        }
        foreach (['composer_lock_sha256','harness_sha256'] as $key) {
            self::require(preg_match('/^[0-9a-f]{64}$/D',$env[$key])===1,'Invalid provenance hash '.$key);
        }
        self::require(in_array($env['mode'],['plain','prometheus'],true)&&in_array($env['budget_clock'],['null_explicit','monotonic'],true),'Unknown workload mode.');
        self::require(is_string($report['source_revision']??null)&&preg_match('/^[0-9a-f]{40}$/D',$report['source_revision'])===1,'Missing source revision.');
        self::require(is_array($report['protocol']??null),'Missing measurement protocol.');
        self::integer($report['protocol']['sessions_per_run']??null,1,1000,'sessions per run');
        self::integer($report['protocol']['repetitions']??null,1,20,'repetitions');
        self::integer($report['protocol']['warmup_sessions']??null,1,100,'warmup sessions');
        self::require(($report['protocol']['latency_scope']??null)==='verified_start_choose_save_load','Unsupported latency scope.');
        self::require(is_array($report['scenarios']??null)&&$report['scenarios']!==[],'Missing scenarios.');
        foreach ($report['scenarios'] as $key=>$scenario) {
            self::require(in_array($key,self::SCENARIOS,true)&&is_array($scenario),'Invalid benchmark scenario.');
        }
    }

    private static function description(mixed $description):array
    {
        self::require(is_array($description),'Missing workload description.');
        self::require(is_string($description['graph_code']??null)&&$description['graph_code']!=='','Missing graph identity.');
        $nodes=self::integer($description['nodes']??null,2,10000,'graph nodes');
        self::integer($description['edges']??null,1,100000,'graph edges');
        self::integer($description['max_conditions_per_edge']??null,0,32,'max conditions per edge');
        $path=$description['path']??null;
        self::require(is_array($path)&&array_is_list($path)&&count($path)>0&&count($path)<$nodes,'Invalid workload path.');
        foreach ($path as $edge) { self::require(is_int($edge),'Invalid workload edge.'); }
        self::require(count(array_unique($path))===count($path)&&is_int($description['terminal']??null),'Invalid workload terminal/path.');
        self::integer($description['conditions_on_path']??null,0,count($path)*32,'path predicates');
        self::require(in_array($description['storage']??null,['none','local_filesystem_save_load'],true),'Invalid workload storage.');
        return $description;
    }

    private static function samples(mixed $values,int $expected,string $field):array
    {
        self::require(is_array($values)&&array_is_list($values)&&count($values)===$expected,'Invalid sample count for '.$field);
        foreach ($values as $value) { self::integer($value,0,PHP_INT_MAX,$field); }
        return $values;
    }

    public static function percentiles(array $ns):array
    {
        self::require($ns!==[],'Cannot compute percentiles without samples.');
        sort($ns,SORT_NUMERIC);
        $count=count($ns);
        $out=[];
        foreach ([50,95,99] as $p) { $out['p'.$p]=$ns[(int)ceil($count*$p/100)-1]/1e6; }
        $out['max']=$ns[$count-1]/1e6;
        return $out;
    }

    /** Recompute all summaries from raw samples; never trust supplied percentiles. */
    public static function summarize(array $report):array
    {
        self::identity($report,'measurement');
        $n=$report['protocol']['sessions_per_run'];$repetitions=$report['protocol']['repetitions'];
        $summaries=[];
        foreach ($report['scenarios'] as $name=>$scenario) {
            $desc=self::description($scenario['workload']??null);
            self::require(($name==='S5')===($desc['storage']==='local_filesystem_save_load'),'Storage scenario mismatch.');
            $steps=count($desc['path']);
            self::require($n*$steps*$repetitions<=self::MAX_SAMPLES,'Measurement sample capacity exceeded.');
            $runs=$scenario['runs']??null;
            self::require(is_array($runs)&&array_is_list($runs)&&count($runs)===$repetitions,'Incomplete repetitions.');
            $transitions=[];$starts=[];$sessions=[];$elapsed=0;$peaks=[];$allocated=[];
            foreach ($runs as $run) {
                self::require(is_array($run)&&($run['completed_sessions']??null)===$n&&($run['errors']??null)===0,'Failed or incomplete benchmark run.');
                $a=self::samples($run['start_ns']??null,$n,'start_ns');
                $b=self::samples($run['transition_ns']??null,$n*$steps,'transition_ns');
                $c=self::samples($run['session_ns']??null,$n,'session_ns');
                $wall=self::integer($run['elapsed_ns']??null,1,PHP_INT_MAX,'wall elapsed_ns');
                self::require(array_sum($a)+array_sum($b)<=array_sum($c)&&array_sum($c)<=$wall,'Inconsistent measured durations.');
                $elapsed+=$wall;
                $transitions=array_merge($transitions,$b);
                $starts=array_merge($starts,$a);
                $sessions=array_merge($sessions,$c);
                $peaks[]=self::integer($run['memory_peak_bytes']??null,1,PHP_INT_MAX,'memory peak');
                $allocated[]=self::integer($run['memory_allocated_peak_bytes']??null,1,PHP_INT_MAX,'allocator peak');
                self::require(end($allocated)>=end($peaks),'Allocator peak smaller than used peak.');
            }
            $summaries[$name]=[
                'workload'=>$desc,'completed_sessions'=>count($sessions),'completed_transitions'=>count($transitions),
                'start_latency_ms'=>self::percentiles($starts),
                'latency_ms'=>self::percentiles($transitions),
                'session_latency_ms'=>self::percentiles($sessions),
                'throughput'=>['transitions_per_second'=>count($transitions)*1e9/$elapsed,'sessions_per_second'=>count($sessions)*1e9/$elapsed],
                'memory_bytes'=>['used_peak'=>max($peaks),'allocated_peak'=>max($allocated)],
            ];
        }
        return $summaries;
    }

    public static function reference(array $report):array
    {
        $scenarios=self::summarize($report);
        return [
            'schema'=>self::SCHEMA,'kind'=>'reference','units'=>self::UNITS,
            'environment'=>$report['environment'],'protocol'=>$report['protocol'],
            'source_revision'=>$report['source_revision'],
            'evidence_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR)),
            'tolerances'=>['latency_increase_pct'=>20,'throughput_decrease_pct'=>10,'memory_increase_pct'=>20],
            'scenarios'=>$scenarios,
        ];
    }

    public static function compare(array $reference,array $report):array
    {
        self::identity($reference,'reference');
        self::require(is_string($reference['evidence_sha256']??null)&&preg_match('/^[0-9a-f]{64}$/D',$reference['evidence_sha256'])===1,'Missing reference evidence digest.');
        $actual=self::summarize($report);
        self::require($reference['environment']===$report['environment'],'Incomparable benchmark environment/mode/harness.');
        self::require($reference['protocol']===$report['protocol'],'Incomparable benchmark protocol.');
        $tol=[];
        foreach (['latency_increase_pct','throughput_decrease_pct','memory_increase_pct'] as $key) {
            $tol[$key]=self::finite($reference['tolerances'][$key]??null,$key);
            self::require($tol[$key]<100,'Invalid tolerance '.$key);
        }
        $missing=[];$regressions=[];
        foreach ($reference['scenarios'] as $name=>$expected) {
            $desc=self::description($expected['workload']??null);
            if (!isset($actual[$name])) { $missing[]='Missing measured scenario '.$name;continue; }
            $row=$actual[$name];
            self::require($row['workload']===$desc,'Incomparable workload '.$name);
            foreach (['start_latency_ms','latency_ms','session_latency_ms'] as $family) {
                $previous=-1.0;
                foreach (['p50','p95','p99','max'] as $p) {
                    $v=self::finite($expected[$family][$p]??null,$name.' '.$family.' '.$p);
                    self::require($v>=$previous,'Inconsistent reference percentiles.');
                    $previous=$v;
                    // Max is retained for inspection, not a stable regression gate.
                    if ($p!=='max'&&$row[$family][$p]>$v*(1+$tol['latency_increase_pct']/100)) {
                        $regressions[]="Scenario $name $family $p regression.";
                    }
                }
            }
            foreach (['transitions_per_second','sessions_per_second'] as $key) {
                $v=self::finite($expected['throughput'][$key]??null,$name.' '.$key);
                self::require($v>0,'Reference throughput must be positive.');
                if ($row['throughput'][$key]<$v*(1-$tol['throughput_decrease_pct']/100)) {
                    $regressions[]="Scenario $name throughput $key regression.";
                }
            }
            foreach (['used_peak','allocated_peak'] as $key) {
                $v=self::finite($expected['memory_bytes'][$key]??null,$name.' '.$key);
                self::require($v>0,'Reference memory must be positive.');
                if ($row['memory_bytes'][$key]>$v*(1+$tol['memory_increase_pct']/100)) {
                    $regressions[]="Scenario $name memory $key regression.";
                }
            }
        }
        foreach (array_diff(array_keys($actual),array_keys($reference['scenarios'])) as $name) {
            $missing[]='No measured reference for '.$name;
        }
        return ['regressions'=>$regressions,'missing'=>$missing,'metrics'=>$actual];
    }

    public static function markdown(array $report):string
    {
        $rows=self::summarize($report);
        $env=$report['environment'];$protocol=$report['protocol'];
        $text="# ExecKernel — Measured benchmark\n\n";
        $clock=$env['budget_clock']==='monotonic'?'monotonic runtime budget clock enabled':'budget clock disabled explicitly';
        $text.="Scope: sequential verified workload; PHP ".$env['php_version']."; mode ".$env['mode']."; ".$clock.".\n\n";
        $text.="Samples: ".$protocol['repetitions']." runs × ".$protocol['sessions_per_run']." sessions per scenario. Not a concurrent-load or production SLO certificate.\n\n";
        $text.="| Scenario | Transitions | p50 ms | p95 ms | p99 ms | Transitions/s | Sessions/s | Peak used MiB | Peak allocated MiB |\n|---|---:|---:|---:|---:|---:|---:|---:|---:|\n";
        foreach ($rows as $name=>$row) {
            $text.=sprintf("| %s | %d | %.4f | %.4f | %.4f | %.1f | %.1f | %.2f | %.2f |\n",
                $name,$row['completed_transitions'],$row['latency_ms']['p50'],$row['latency_ms']['p95'],$row['latency_ms']['p99'],
                $row['throughput']['transitions_per_second'],$row['throughput']['sessions_per_second'],
                $row['memory_bytes']['used_peak']/1048576,$row['memory_bytes']['allocated_peak']/1048576);
        }
        return $text."\nS5 includes local filesystem save/load and publication. Peak memory includes the warmed graph/runtime; no remote backend or fsync guarantee. Throughput includes validation and cleanup; percentiles are nearest-rank actual choose samples, not PHPBench averages. Start/session percentiles are retained in the JSON evidence.\n";
    }
}
