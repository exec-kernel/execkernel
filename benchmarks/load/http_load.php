<?php
declare(strict_types=1);

/* Bounded closed-loop HTTP workload; server and clients share isolated container. */
if (getenv('EXECKERNEL_BENCH_ACK')!=='isolated') throw new RuntimeException('Explicit isolated audit required');
$directory=getenv('EXECKERNEL_BENCH_DIR');
if (!is_string($directory) || !is_dir($directory) || !str_starts_with($directory,'/tmp/execkernel-http.')) {
    throw new RuntimeException('Require private scratch directory');
}
require_once __DIR__.'/../bootstrap.php';
use ExecKernel\SessionStore\FilesystemSessionStore;

function ensure(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function waitFor(string $file): void {
    $deadline=hrtime(true)+10_000_000_000;
    do {
        clearstatcache(true,$file);
        if (is_file($file)) return;
        usleep(1000);
    } while (hrtime(true)<$deadline);
    throw new RuntimeException('Barrier timeout');
}
function jsonOut(array $data): void { echo json_encode($data,JSON_THROW_ON_ERROR).PHP_EOL; }
function number(string $text,int $max): int {
    ensure((bool)preg_match('/^[1-9][0-9]*$/D',$text) && (int)$text<=$max,'Invalid count');
    return (int)$text;
}
$plan=json_decode(file_get_contents(__DIR__.'/scenarios.json'),true,512,JSON_THROW_ON_ERROR);
ensure($plan['schema']==='execkernel.load-plan.v1','Invalid plan');
$worker=($argv[1]??'')==='worker';
$args=array_slice($argv,$worker?2:1);
ensure(count($args)===($worker?4:4),'Usage: scenario mode workers iterations (worker: scenario mode id iterations)');
[$scenario,$mode,$count,$iterations]=$args;
ensure(isset($plan['scenarios'][$scenario]) && in_array($mode,['root_step','persisted_path'],true),'Invalid scenario/mode');
ensure($scenario!=='S5'||$mode==='persisted_path','S5 requires persistence');
$graph=$plan['scenarios'][$scenario];
$steps=$mode==='root_step'?array_slice($graph['steps'],0,1):$graph['steps'];
$iterations=number($iterations,100);
if ($worker) {
    $id=number($count,32);
    touch($directory.'/ready-'.$id);
    waitFor($directory.'/go');
    $samples=[];$pids=[];$errors=[];$completed=[];$verified=0;$attempted=0;
    for ($iteration=1;$iteration<=$iterations;++$iteration) {
        $sid="audit-$id-$iteration";$history=[];$nodes=[$steps[0]['from']];$ok=true;
        foreach ($steps as $step) {
            $history[]=$step['edge_id'];$nodes[]=$step['to'];
            $payload=json_encode(['scenario'=>$scenario,'session'=>$sid,'edge'=>$step['edge_id'],
                'lang'=>'es','persist'=>$mode==='persisted_path','timestamp'=>$step['timestamp']],JSON_THROW_ON_ERROR);
            $context=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nConnection: close\r\n",
                'content'=>$payload,'timeout'=>5,'ignore_errors'=>true,'follow_location'=>0]]);
            $http_response_header=[];
            $start=hrtime(true);
            $raw=@file_get_contents('http://127.0.0.1:18080/execkernel/next',false,$context);
            $samples[]=hrtime(true)-$start;++$attempted;
            $status=$http_response_header[0]??'';
            foreach ($http_response_header as $header) if (preg_match('/^X-EK-Audit-Worker:\s*(\d+)$/i',$header,$m)) $pids[$m[1]]=true;
            $body=is_string($raw)?json_decode($raw,true):null;
            $session=$body['session']??[];
            if (!preg_match('/^HTTP\/[0-9.]+ 200\b/',$status)
                || ($session['graph_code']??null)!==$graph['graph_code']
                || ($session['current_node']??null)!==$step['to']
                || ($session['history']['edges']??null)!==$history
                || ($session['history']['nodes']??null)!==$nodes
                || ($body['payload']['type']??null)!==$step['type']) {
                $code=$body['error']['ek_code']??$body['ek_code']??($raw===false?'TRANSPORT':'RESPONSE_MISMATCH');
                $errors[]=['sid'=>$sid,'edge'=>$step['edge_id'],'status'=>$status,'code'=>$code];$ok=false;break;
            }
            ++$verified;
        }
        if ($ok) $completed[]=$sid;
    }
    jsonOut(['worker'=>$id,'samples_ns'=>$samples,'server_pids'=>array_map('intval',array_keys($pids)),
        'errors'=>$errors,'completed'=>$completed,'attempted'=>$attempted,'verified'=>$verified]);
    exit;
}
$workers=number($count,32);
ensure(count($steps)*$workers*$iterations<=20000,'Request cap exceeded');
ensure(!is_file($directory.'/go'),'Fresh directory required');
function cgroup(string $file): ?string {
    $p='/sys/fs/cgroup/'.$file;
    return is_readable($p)?trim(file_get_contents($p)):null;
}
$before=['cpu.stat'=>cgroup('cpu.stat'),'memory.current'=>cgroup('memory.current')];
$children=[];
try {
    for ($i=1;$i<=$workers;++$i) {
        $process=proc_open([PHP_BINARY,__FILE__,'worker',$scenario,$mode,(string)$i,(string)$iterations],
            [0=>['file','/dev/null','r'],1=>['file',$directory.'/out-'.$i,'w'],2=>['file',$directory.'/err-'.$i,'w']],$pipes);
        ensure(is_resource($process),'Worker start failed');$children[$i]=$process;
    }
    foreach(array_keys($children) as $id) waitFor($directory.'/ready-'.$id);
    $start=hrtime(true);touch($directory.'/go');
    $data=[];
    foreach($children as $id=>$process) {
        $status=proc_close($process);unset($children[$id]);
        ensure($status===0,'Worker failed: '.file_get_contents($directory.'/err-'.$id));
        $data[]=json_decode(file_get_contents($directory.'/out-'.$id),true,512,JSON_THROW_ON_ERROR);
    }
    $elapsed=hrtime(true)-$start;
    $after=['cpu.stat'=>cgroup('cpu.stat'),'memory.current'=>cgroup('memory.current'),'memory.peak'=>cgroup('memory.peak')];
    $samples=[];$errors=[];$pids=[];$completed=[];$attempted=0;$verified=0;
    foreach($data as $row) {
        array_push($samples,...$row['samples_ns']);array_push($errors,...$row['errors']);
        array_push($pids,...$row['server_pids']);array_push($completed,...$row['completed']);
        $attempted+=$row['attempted'];$verified+=$row['verified'];
    }
    $pids=array_values(array_unique($pids));sort($samples,SORT_NUMERIC);
    $percentiles=[];
    foreach([50,90,95,99,100] as $p) $percentiles['p'.$p]=count($samples)?$samples[(int)ceil(count($samples)*$p/100)-1]/1e6:null;
    $stored=0;
    if ($mode==='persisted_path') {
        $store=new FilesystemSessionStore($directory.'/states');
        $last=end($steps);$expectedHistory=array_column($steps,'edge_id');
        foreach($completed as $sid) {
            $state=$store->load($sid);
            ensure($state!==null && $state->graphCode===$graph['graph_code']
                && $state->currentNodeId===$last['to'] && $state->history()->edges()===$expectedHistory,'Final store mismatch: '.$sid);
            ++$stored;
        }
    } else {
        ensure(glob($directory.'/states/*.json')===[],'Stateless request persisted state');
    }
    $expected=$workers*$iterations*count($steps);
    jsonOut(['schema'=>'execkernel.http-audit.v1','php'=>PHP_VERSION,'scenario'=>$scenario,'mode'=>$mode,
        'workers'=>$workers,'iterations_per_worker'=>$iterations,'expected_requests'=>$expected,
        'attempted_requests'=>$attempted,'verified_transitions'=>$verified,'completed_paths'=>count($completed),
        'complete_persisted_sessions'=>$mode==='persisted_path'?count($completed):0,'verified_final_store'=>$stored,
        'elapsed_ns'=>$elapsed,'requests_per_s'=>$attempted/($elapsed/1e9),
        'verified_transitions_per_s'=>$verified/($elapsed/1e9),
        'complete_persisted_sessions_per_s'=>$mode==='persisted_path'?count($completed)/($elapsed/1e9):0,
        'latency_ms'=>$percentiles,'server_pids'=>$pids,'errors'=>$errors,
        'cgroup_before'=>$before,'cgroup_after'=>$after,'samples_ns'=>$samples]);
    exit(count($errors)===0 && $attempted===$expected && $verified===$expected && count($completed)===$workers*$iterations?0:1);
} finally {
    foreach($children as $process) { proc_terminate($process);proc_close($process); }
}
