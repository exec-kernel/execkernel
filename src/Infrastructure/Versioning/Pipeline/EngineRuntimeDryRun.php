<?php
declare(strict_types=1);

namespace ExecKernel\Infrastructure\Versioning\Pipeline;

use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Migration\MigrationPlan;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\RuntimeDryRunInterface;
use ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use InvalidArgumentException;

/** Bounded deterministic smoke using built-in rules, no stores or event sinks. */
final class EngineRuntimeDryRun implements RuntimeDryRunInterface
{
    public function __construct(
        private readonly CompatibilityMode $mode=CompatibilityMode::LOOSE,
        private readonly ?Context $context=null,
        private readonly int $timestamp=1700000000,
        private readonly int $maxSteps=64,
    ){
        if($maxSteps<1||$maxSteps>256)throw new InvalidArgumentException('Invalid dry-run limit.');
    }

    public function dryRun(UpgradeGraphExport $export,?MigrationPlan $plan=null):void
    {
        $export->assertRunnable($plan);
        $graph=(new ArrayGraphLoader($export->graphSnapshot,allowedCustomHandlers:[],
            engineVersion:$export->versions->engineVersion,compatibilityMode:$this->mode))->load($export->graphCode);
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp($this->timestamp));
        $result=$engine->start($graph,$graph->defaultLang,$this->context,timestamp:$this->timestamp,deferEvents:true);
        $result->eventBatch?->discard();
        for($steps=0;;++$steps){
            $state=$result->state;
            $state->assertGraphRevision($graph);
            if($graph->nodesById[$state->currentNodeId]->isTerminal)return;
            if($steps===$this->maxSteps)throw new InvalidArgumentException('Dry run did not reach a terminal node within the limit.');
            $edgeId=null;
            foreach($result->payload['edges']??[] as $edge){
                if(($edge['availability']??null)==='available'&&is_int($edge['id']??null)){
                    $edgeId=$edge['id'];break;
                }
            }
            if($edgeId===null)throw new InvalidArgumentException('Dry run has no available transition for the test context.');
            $result=$engine->choose($graph,$state,$edgeId,$graph->defaultLang,timestamp:$this->timestamp,deferEvents:true);
            $result->eventBatch?->discard();
        }
    }
}
