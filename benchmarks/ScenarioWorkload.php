<?php

declare(strict_types=1);

namespace ExecKernel\Benchmarks;

use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\NullStopwatch;
use ExecKernel\Domain\Engine\MonotonicStopwatch;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Observability\PrometheusMetricsAdapter;
use ExecKernel\SessionStore\FilesystemSessionStore;
use ExecKernel\Tests\Fixtures\Benchmarks\GraphFixtures;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory;

/** Shared verified workload for PHPBench and per-operation measurement. */
final class ScenarioWorkload
{
    public const TIMESTAMP=1700000000;
    public const SCENARIOS=['S1','S2','S3','S4','S5'];

    private readonly Graph $graph;
    private readonly ExecKernel $engine;
    private ?FilesystemSessionStore $store=null;
    private ?string $directory=null;
    private array $path=[];
    private array $nodes=[];
    private int $terminal;
    private int $sequence=0;

    public function __construct(private readonly string $scenario,private readonly string $mode='plain',string $budgetClock='null_explicit')
    {
        $this->graph=match($scenario) {
            'S1'=>GraphFixtures::smallGraph(),
            'S2','S5'=>GraphFixtures::mediumGraph(),
            'S3'=>GraphFixtures::largeGraph(),
            'S4'=>GraphFixtures::heavyRulesGraph(),
            default=>throw new \InvalidArgumentException('Unknown benchmark scenario.'),
        };
        if (!in_array($mode,['plain','prometheus'],true)) { throw new \InvalidArgumentException('Unknown benchmark mode.'); }
        $collector=$mode==='prometheus'?new PrometheusMetricsAdapter(new CollectorRegistry(new InMemory(),false)):null;
        // The measurement clock is external; choose and identify the
        // independent runtime budget clock explicitly.
        $stopwatch=match($budgetClock) {
            'null_explicit'=>new NullStopwatch(),
            'monotonic'=>new MonotonicStopwatch(),
            default=>throw new \InvalidArgumentException('Unknown budget clock.'),
        };
        $this->engine=(new ExecKernelFactory())->build(
            timeProvider:FixedTimeProvider::fromTimestamp(self::TIMESTAMP),
            stopwatch:$stopwatch,metricsCollector:$collector,
        );
        $node=$this->graph->rootNodeId;$visited=[];$this->nodes=[$node];
        while (!$this->graph->nodesById[$node]->isTerminal) {
            if (isset($visited[$node])) { throw new \LogicException('Scenario path contains a cycle.'); }
            $visited[$node]=true;
            $edge=$this->graph->edgesFrom[$node][0]??null;
            if ($edge===null||$edge->fromNode!==$node) { throw new \LogicException('Scenario path is invalid.'); }
            $this->path[]=$edge->id;
            $node=$edge->toNode;
            $this->nodes[]=$node;
        }
        $this->terminal=$node;
        if ($this->path===[]) { throw new \LogicException('Scenario has no transitions.'); }
        if ($scenario==='S5') {
            $directory=sys_get_temp_dir().'/execkernel-benchmark-'.bin2hex(random_bytes(16));
            if (!mkdir($directory,0700)) { throw new \RuntimeException('Unable to create isolated benchmark storage.'); }
            $this->directory=$directory;
            $this->store=new FilesystemSessionStore($directory);
        }
    }

    public function description():array
    {
        $counts=array_map(fn($conditions)=>count($conditions),$this->graph->conditionsByEdge);
        $selectedConditions=0;
        foreach ($this->path as $edgeId) { $selectedConditions+=count($this->graph->conditionsByEdge[$edgeId]??[]); }
        return [
            'graph_code'=>$this->graph->graphCode,'nodes'=>count($this->graph->nodesById),
            'edges'=>count($this->graph->edgesById),'path'=>$this->path,'terminal'=>$this->terminal,
            'conditions_on_path'=>$selectedConditions,'max_conditions_per_edge'=>$counts===[]?0:max($counts),
            'storage'=>$this->store===null?'none':'local_filesystem_save_load',
        ];
    }

    /** Per-operation ns samples. Only verified successful sessions count. */
    public function run(bool $sample=true):array
    {
        $sid='benchmark-'.(++$this->sequence);
        $sessionStart=hrtime(true);
        $transitionNs=[];
        try {
            $at=hrtime(true);
            $result=$this->engine->start($this->graph,'es',new Context(),sessionId:$sid,
                timestamp:self::TIMESTAMP,deferEvents:$this->store!==null);
            $state=$this->publishAndRestore($result,$sid);
            $startNs=hrtime(true)-$at;
            if ($state->currentNodeId!==$this->graph->rootNodeId||($result->payload['type']??null)!=='node') {
                throw new \LogicException('Scenario did not start at the expected root.');
            }
            foreach ($this->path as $i=>$edgeId) {
                $edge=$this->graph->edgesById[$edgeId];
                if ($state->currentNodeId!==$edge->fromNode) { throw new \LogicException('Scenario path lost its source node.'); }
                $previous=$state;
                $at=hrtime(true);
                $result=$this->engine->choose($this->graph,$state,$edgeId,'es',sessionId:$sid,
                    timestamp:self::TIMESTAMP+$i+1,deferEvents:$this->store!==null);
                $state=$this->publishAndRestore($result,$sid);
                $elapsed=hrtime(true)-$at;
                if ($sample) { $transitionNs[]=$elapsed; }
                $expectedType=$this->graph->nodesById[$edge->toNode]->isTerminal?'terminal':'node';
                if ($state->currentNodeId!==$edge->toNode||$previous->currentNodeId!==$edge->fromNode
                    ||($result->payload['type']??null)!==$expectedType) {
                    throw new \LogicException('Scenario transition returned an unexpected state or payload.');
                }
            }
            $history=$state->history->toArray();
            if ($state->currentNodeId!==$this->terminal||$history['edges']!==$this->path
                ||$history['nodes']!==$this->nodes) {
                throw new \LogicException('Scenario lost terminal or history integrity.');
            }
            return ['start_ns'=>$startNs,'transition_ns'=>$transitionNs,'transitions'=>count($this->path),
                'session_ns'=>hrtime(true)-$sessionStart];
        } finally {
            $this->store?->delete($sid);
        }
    }

    private function publishAndRestore(EngineResult $result,string $sid):SessionState
    {
        if ($this->store===null) { return $result->state; }
        $saved=$this->store->save($sid,$result->state);
        if (!$saved->persisted) { throw new \LogicException('Benchmark storage did not confirm save.'); }
        if (!$result->eventBatch?->publish()) { throw new \LogicException('Benchmark did not publish persisted result.'); }
        $restored=$this->store->load($sid);
        if ($restored===null||$restored->toArray()!==$result->state->toArray()) {
            throw new \LogicException('Benchmark storage roundtrip mismatch.');
        }
        return $restored;
    }

    public function close():void
    {
        if ($this->directory===null) { return; }
        // Only the exclusively-created private benchmark directory.
        if (!rmdir($this->directory)) { throw new \RuntimeException('Benchmark directory not empty after cleanup.'); }
        $this->directory=null;
    }

    public function __destruct()
    {
        if ($this->directory!==null) { @rmdir($this->directory); }
    }
}
