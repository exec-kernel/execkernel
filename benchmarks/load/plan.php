<?php
declare(strict_types=1);
require_once __DIR__.'/../bootstrap.php';

use ExecKernel\Benchmarks\ScenarioWorkload;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;

$plans=[];
foreach (ScenarioWorkload::SCENARIOS as $scenario) {
    $graph=match($scenario) {
        'S1'=>GraphFixtures::smallGraph(),'S2','S5'=>GraphFixtures::mediumGraph(),
        'S3'=>GraphFixtures::largeGraph(),'S4'=>GraphFixtures::heavyRulesGraph(),
    };
    $workload=new ScenarioWorkload($scenario);
    try {
        $description=$workload->description();
        $steps=[];
        foreach ($description['path'] as $i=>$id) {
            $edge=$graph->edgesById[$id];
            $steps[]=['edge_id'=>$id,'from'=>$edge->fromNode,'to'=>$edge->toNode,
                'type'=>$graph->nodesById[$edge->toNode]->isTerminal?'terminal':'node',
                'timestamp'=>ScenarioWorkload::TIMESTAMP+$i+1];
        }
        $plans[$scenario]=['graph_code'=>$graph->graphCode,'steps'=>$steps];
    } finally { $workload->close(); }
}
echo json_encode(['schema'=>'execkernel.load-plan.v1','scenarios'=>$plans],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT),PHP_EOL;
