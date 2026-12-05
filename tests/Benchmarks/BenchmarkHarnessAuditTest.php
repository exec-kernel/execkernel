<?php

declare(strict_types=1);

require_once __DIR__.'/../../benchmarks/bootstrap.php';
require_once __DIR__.'/../../benchmarks/MeasurementReport.php';
require_once __DIR__.'/fixtures/measurement.php';
require_once __DIR__.'/../../tools/validators/benchmark_compare.php';
require_once __DIR__.'/../../tools/benchmarks/performance_report.php';

use ExecKernel\Application\Api\Controllers\ExecKernelController;
use ExecKernel\Benchmarks\MeasurementReport;
use ExecKernel\Benchmarks\ScenarioWorkload;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\SessionStore\FilesystemSessionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BenchmarkHarnessAuditTest extends TestCase
{
    public static function scenarios():iterable
    {
        yield ['S1',9,0,0,'none'];
        yield ['S2',99,0,0,'none'];
        yield ['S3',499,0,0,'none'];
        yield ['S4',9,80,32,'none'];
        yield ['S5',99,0,0,'local_filesystem_save_load'];
    }

    #[DataProvider('scenarios')]
    public function testScenarioReallyCompletesAndPreservesHistory(string $scenario,int $steps,int $conditions,int $max,string $storage):void
    {
        $workload=new ScenarioWorkload($scenario);
        try {
            $description=$workload->description();
            self::assertCount($steps,$description['path']);
            self::assertSame($conditions,$description['conditions_on_path']);
            self::assertSame($max,$description['max_conditions_per_edge']);
            self::assertSame($storage,$description['storage']);
            $run=$workload->run();
            self::assertSame($steps,$run['transitions']);
            self::assertCount($steps,$run['transition_ns']);
            self::assertGreaterThan(0,$run['start_ns']);
            self::assertGreaterThanOrEqual($run['start_ns']+array_sum($run['transition_ns']),$run['session_ns']);
        } finally { $workload->close(); }
    }

    public function testMeasurementRecomputesRealPercentilesAndThroughput():void
    {
        $report=benchmarkMeasurementFixture();
        $report['scenarios']['S1']['latency_ms']=['p50'=>999,'p95'=>0]; // not trusted
        $row=MeasurementReport::summarize($report)['S1'];
        self::assertSame(['p50'=>2.0,'p95'=>4.0,'p99'=>4.0,'max'=>4.0],$row['latency_ms']);
        self::assertSame(4,$row['completed_transitions']);
        self::assertSame(2,$row['completed_sessions']);
        self::assertEqualsWithDelta(4/0.03,$row['throughput']['transitions_per_second'],1e-9);
        self::assertEqualsWithDelta(2/0.03,$row['throughput']['sessions_per_second'],1e-9);
        self::assertSame(1_000_000,$row['memory_bytes']['used_peak']);
        $reference=MeasurementReport::reference($report);
        self::assertSame('reference',$reference['kind']);
        self::assertSame([],MeasurementReport::compare($reference,$report)['regressions']);
        self::assertStringContainsString('not PHPBench averages',MeasurementReport::markdown($report));
    }

    public static function invalidMeasurements():iterable
    {
        yield 'wrong units'=>['units'];
        yield 'invalid budget clock'=>['clock'];
        yield 'negative sample'=>['negative'];
        yield 'string sample'=>['string'];
        yield 'missing sample'=>['short'];
        yield 'failed run'=>['errors'];
        yield 'wrong wall'=>['wall'];
        yield 'wrong memory'=>['memory'];
        yield 'invalid path'=>['path'];
        yield 'zero completed sessions'=>['completed'];
        yield 'incomplete repetitions'=>['repetitions'];
        yield 'invalid revision'=>['revision'];
        yield 'wrong storage'=>['storage'];
    }

    #[DataProvider('invalidMeasurements')]
    public function testIncompleteOrInconsistentEvidenceCannotPass(string $fault):void
    {
        $report=benchmarkMeasurementFixture();
        $run=&$report['scenarios']['S1']['runs'][0];
        switch ($fault) {
            case 'clock': $report['environment']['budget_clock']='wall_time';break;
            case 'units': $report['units']['samples']='ms';break;
            case 'negative': $run['transition_ns'][0]=-1;break;
            case 'string': $run['transition_ns'][0]='1';break;
            case 'short': array_pop($run['transition_ns']);break;
            case 'errors': $run['errors']=1;break;
            case 'wall': $run['elapsed_ns']=1;break;
            case 'memory': $run['memory_allocated_peak_bytes']=1;break;
            case 'path': $report['scenarios']['S1']['workload']['path']=[0,0];break;
            case 'completed': $run['completed_sessions']=0;break;
            case 'repetitions': $report['protocol']['repetitions']=2;break;
            case 'revision': $report['source_revision']='unknown';break;
            case 'storage': $report['scenarios']['S1']['workload']['storage']='local_filesystem_save_load';break;
        }
        $this->expectException(InvalidArgumentException::class);
        MeasurementReport::reference($report);
    }

    public static function incompatibleEvidence():iterable
    {
        yield ['php_version','8.3.35'];
        yield ['environment_id','different-host'];
        yield ['mode','prometheus'];
        yield ['budget_clock','monotonic'];
        yield ['harness_sha256',str_repeat('d',64)];
    }

    #[DataProvider('incompatibleEvidence')]
    public function testDifferentEnvironmentCannotBeCompared(string $key,string $value):void
    {
        $report=benchmarkMeasurementFixture();$reference=MeasurementReport::reference($report);
        $report['environment'][$key]=$value;
        $this->expectException(InvalidArgumentException::class);
        MeasurementReport::compare($reference,$report);
    }

    public function testBudgetedMeasurementRetainsSeparateClockIdentity():void
    {
        $measurement=benchmarkMeasurementFixture();
        $measurement['environment']['budget_clock']='monotonic';
        $reference=MeasurementReport::reference($measurement);
        self::assertSame('monotonic',$reference['environment']['budget_clock']);
        self::assertStringContainsString('monotonic runtime budget clock enabled',MeasurementReport::markdown($measurement));
        self::assertSame([],MeasurementReport::compare($reference,$measurement)['regressions']);
    }

    public function testHistoricalTargetsAndRawPhpbenchReportsCannotPassAsMeasuredReference():void
    {
        try {
            new BenchmarkBaselineComparator(json_decode(file_get_contents(__DIR__.'/../../benchmarks/baselines.json'),true,512,JSON_THROW_ON_ERROR));
            self::fail('Historical targets passed as a measured reference.');
        } catch (InvalidArgumentException $e) { self::assertStringContainsString('measured reference',$e->getMessage()); }
        $this->expectException(InvalidArgumentException::class);
        PerformanceReportGenerator::parsePhpBench(['benchmarks'=>[['variants'=>[['mean'=>10,'ops'=>50000]]]]]);
    }

    public function testGeneratedHttpPlanIsCurrentAndPersistedControllerWalksAreReal():void
    {
        $path=__DIR__.'/../../benchmarks/load/scenarios.json';
        $generated=[];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../benchmarks/load/plan.php'),$generated,$rc);
        self::assertSame(0,$rc);
        $plan=json_decode(implode("\n",$generated),true,512,JSON_THROW_ON_ERROR);
        self::assertSame(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR),$plan);
        $dir=sys_get_temp_dir().'/execkernel-load-test-'.bin2hex(random_bytes(12));
        $store=new FilesystemSessionStore($dir);
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(ScenarioWorkload::TIMESTAMP));
        $controller=new ExecKernelController($engine,dirname(__DIR__,2),$store);
        $ids=[];
        try {
            // All first-step stateless paths and full S4/S5 persisted paths.
            foreach ($plan['scenarios'] as $scenario=>$description) {
                $sid='stateless-'.$scenario;$ids[]=$sid;
                $step=$description['steps'][0];
                $response=$controller->handleNext(['scenario'=>$scenario,'session'=>$sid,'edge'=>$step['edge_id'],
                    'lang'=>'es','persist'=>false,'timestamp'=>$step['timestamp']]);
                self::assertSame(200,$response['status'],json_encode($response));
                self::assertSame($step['to'],$response['body']['session']['current_node']);
                self::assertNull($store->load($sid));
            }
            foreach (['S4','S5'] as $scenario) {
                $sid='persisted-'.$scenario;$ids[]=$sid;
                $description=$plan['scenarios'][$scenario];$history=[];
                foreach ($description['steps'] as $step) {
                    $history[]=$step['edge_id'];
                    $response=$controller->handleNext(['scenario'=>$scenario,'session'=>$sid,'edge'=>$step['edge_id'],
                        'lang'=>'es','persist'=>true,'timestamp'=>$step['timestamp']]);
                    self::assertSame(200,$response['status'],json_encode($response));
                    self::assertSame($description['graph_code'],$response['body']['session']['graph_code']);
                    self::assertSame($step['to'],$response['body']['session']['current_node']);
                    self::assertSame($history,$response['body']['session']['history']['edges']);
                    self::assertSame($step['type'],$response['body']['payload']['type']);
                }
                self::assertSame('terminal',$response['body']['payload']['type']);
                self::assertSame($response['body']['session'],$store->load($sid)?->toArray());
            }
        } finally {
            foreach ($ids as $id) { $store->delete($id); }
            rmdir($dir);
        }
    }
}
