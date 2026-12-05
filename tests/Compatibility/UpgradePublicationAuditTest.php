<?php
declare(strict_types=1);

use ExecKernel\Domain\Migration\{MigrationPlan,MigrationSnapshot};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Versioning\Pipeline\{UpgradeExportRequest,UpgradeGraphExport,VersionSet,PublishedGraphReference,RuntimeDryRunInterface};
use ExecKernel\Infrastructure\Migration\{MigrationValidator,MigrationApplier};
use ExecKernel\Infrastructure\Versioning\Pipeline\{SnapshotExportStage,CompatibilityCheckStage,MigrationPlanStage,MigrationValidationStage,RollbackPlanStage,MigrationDryRunStage,NullRuntimeDryRun,PublishStage,PublishedGraphRepositoryInterface,UpgradePipelineRunner};
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ExecKernel\Infrastructure\Versioning\Pipeline\ConfirmedPublishedGraphRepositoryInterface;
use ExecKernel\Infrastructure\Versioning\Pipeline\EngineRuntimeDryRun;

final class UpgradePublicationAuditTest extends TestCase
{
    private function snapshot():array {
        return ['graph_code'=>'publish-audit','graph_version'=>'1.0.0','engine_version'=>'1.0.0','dsl_version'=>'1.0','schema_version'=>'1.0',
            'root_node_id'=>-3,'default_lang'=>'es','allowed_langs'=>['es'],'nodes'=>[['id'=>-3,'is_terminal'=>false],['id'=>9,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-3,'to'=>9]],'labels'=>[['edge_id'=>0,'lang'=>'es','text'=>'Continue']],
            'metadata'=>[['node_id'=>-3,'lang'=>'es','title'=>'Original'],['node_id'=>9,'lang'=>'es','title'=>'End']],
            'outputs'=>[['node_id'=>9,'type'=>'content','label'=>'Done','content'=>'Done']],
            'conditions'=>[],'active_nodes'=>[],'active_edges'=>[],'applied_migrations'=>[]];
    }
    private function export(?array $snapshot=null):UpgradeGraphExport {
        return new UpgradeGraphExport('publish-audit',$snapshot??$this->snapshot(),new VersionSet('1.0.0','1.0.0','1.0','1.0'));
    }
    private function plan(array $actions=[]):MigrationPlan {
        return new MigrationPlan('1.0.1-mig.001',null,null,$actions?:[['type'=>'RENAME_NODE','nodeId'=>-3,'lang'=>'es','title'=>'Changed']]);
    }
    private function rejected(callable $fn):void {
        $rejected=false;
        try{$fn();}
        catch(InvalidArgumentException|RuntimeException|\ExecKernel\Exception\ExecKernelException){$rejected=true;}
        self::assertTrue($rejected,'Unsafe publication accepted');
    }
    public function testPublishWithoutRepositoryFails():void{
        $this->rejected(fn()=> (new PublishStage())->publish($this->export()));
    }
    public function testReferenceOnlyRepositoryCannotConfirmPublication():void{
        $repo=new class implements PublishedGraphRepositoryInterface{
            public int $calls=0;
            public function publish(UpgradeGraphExport $e,?MigrationPlan $p=null):PublishedGraphReference{
                ++$this->calls;return new PublishedGraphReference($e->graphCode,$e->versions->graphVersion);
            }
        };
        $this->rejected(fn()=> (new PublishStage($repo))->publish($this->export()));
        self::assertSame(0,$repo->calls);
    }
    public function testDefaultDryRunMustExecuteNotJustValidate():void{
        $s=$this->snapshot();
        $s['conditions']=[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'required','operator'=>'==','value'=>1]]];
        $this->rejected(fn()=> (new MigrationDryRunStage())->dryRun($this->export($s)));
        $this->rejected(fn()=> (new MigrationDryRunStage(runtimeDryRun:new NullRuntimeDryRun()))->dryRun($this->export()));
    }
    public function testExportDetachesReferences():void{
        $title='Original';$s=$this->snapshot();$s['metadata'][0]['title']=&$title;
        $e=$this->export($s);$title='Changed';
        self::assertSame('Original',$e->graphSnapshot['metadata'][0]['title']);
    }
    public function testMismatchingVersionEnvelopeRejectedByDryRun():void{
        $s=$this->snapshot();$s['graph_version']='1.1.0';
        $this->rejected(fn()=> (new MigrationDryRunStage())->dryRun($this->export($s)));
    }
    public function testNonRuntimeOperationalMetadataCannotBeCertified():void{
        $s=$this->snapshot();$s['disabled_edges']=[0];
        $this->rejected(fn()=> (new MigrationDryRunStage())->dryRun($this->export($s)));
    }
    public function testDryRunAndPublishMustUseSameMigratedArtifact():void{
        $s=$this->snapshot();$seen=[];
        $dry=new class($seen) implements RuntimeDryRunInterface{
            public ?UpgradeGraphExport $seen=null;
            public function __construct(array $unused){}
            public function dryRun(UpgradeGraphExport $e,?MigrationPlan $p=null):void{$this->seen=$e;}
        };
        $repo=new class implements \ExecKernel\Infrastructure\Versioning\Pipeline\ConfirmedPublishedGraphRepositoryInterface{
            public ?UpgradeGraphExport $seen=null;
            public function publish(UpgradeGraphExport $e,?MigrationPlan $p=null):PublishedGraphReference{
                $this->seen=$e;return new PublishedGraphReference($e->graphCode,$e->versions->graphVersion,$e->snapshotHash());
            }
            public function readPublished(string $code,string $version):?UpgradeGraphExport{return $this->seen;}
        };
        $check=new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        $runner=new UpgradePipelineRunner(new SnapshotExportStage($s),$check,
            new MigrationPlanStage(migrationContents:json_encode(['version'=>'1.0.1-mig.001','actions'=>$this->plan()->actions],JSON_THROW_ON_ERROR),migrationFormat:'json'),
            new MigrationValidationStage($check,new MigrationValidator(),CompatibilityMode::LOOSE),new RollbackPlanStage(),
            new MigrationDryRunStage(runtimeDryRun:$dry),new PublishStage($repo));
        $runner->run(new UpgradeExportRequest('publish-audit','1.0.0','1.0.1'));
        self::assertNotNull($dry->seen);self::assertNotNull($repo->seen);
        self::assertSame($dry->seen->graphSnapshot,$repo->seen->graphSnapshot);
        self::assertSame('Changed',$repo->seen->graphSnapshot['metadata'][0]['title']);
    }

    private function runner(
        array $snapshot,MigrationPlan $plan,AuditPublicationRepository $repo,
        ?RuntimeDryRunInterface $hook=null,?EngineRuntimeDryRun $smoke=null
    ):UpgradePipelineRunner {
        $check=new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        return new UpgradePipelineRunner(new SnapshotExportStage($snapshot),$check,
            new MigrationPlanStage(migrationContents:json_encode([
                'version'=>$plan->version,'actions'=>$plan->actions,'source_snapshot_hash'=>$plan->sourceSnapshotHash,
            ],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),migrationFormat:'json'),
            new MigrationValidationStage($check,new MigrationValidator(),CompatibilityMode::LOOSE),
            new RollbackPlanStage(),new MigrationDryRunStage(runtimeDryRun:$hook,smoke:$smoke),new PublishStage($repo));
    }

    public static function invalidTargets():iterable {
        foreach([null,'1.0.0','0.9.0','2.0.0',"1.1.0\n",'1.0.99999999999999999999'] as $target)yield [$target];
    }
    #[DataProvider('invalidTargets')]
    public function testInvalidTargetNeverCallsPublisher(?string $target):void{
        $repo=new AuditPublicationRepository();
        $this->rejected(fn()=> $this->runner($this->snapshot(),$this->plan(),$repo)->run(
            new UpgradeExportRequest('publish-audit','1.0.0',$target)));
        self::assertSame(0,$repo->writes);
    }

    public static function prePublishFailures():iterable{
        yield 'export'=>['export'];yield 'compatibility'=>['compatibility'];yield 'migration'=>['migration'];
        yield 'rollback'=>['rollback'];yield 'dry-run'=>['dryrun'];yield 'hook'=>['hook'];yield 'metadata'=>['metadata'];
    }
    #[DataProvider('prePublishFailures')]
    public function testStageFailureNeverPublishes(string $fault):void{
        $s=$this->snapshot();$p=$this->plan();$repo=new AuditPublicationRepository();$hook=null;
        if($fault==='export')$s['graph_code']='other';
        if($fault==='compatibility')$s['dsl_version']='2.4';
        if($fault==='migration')$p=$this->plan([['type'=>'REMAP_EDGE_TARGET','edgeId'=>0,'newTo'=>123]]);
        if($fault==='rollback')$p=$this->plan([['type'=>'REMOVE_EDGE','edgeId'=>0],['type'=>'REMOVE_NODE','nodeId'=>9],
            ['type'=>'SET_NODE_TERMINAL','nodeId'=>-3,'is_terminal'=>true]]);
        if($fault==='dryrun')$s['conditions']=[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'need','operator'=>'==','value'=>1.0]]];
        if($fault==='hook')$hook=new class implements RuntimeDryRunInterface{
            public function dryRun(UpgradeGraphExport $export,?MigrationPlan $plan=null):void{throw new RuntimeException('synthetic hook failure');}
        };
        if($fault==='metadata')$p=$this->plan([['type'=>'DISABLE_EDGE','edgeId'=>0]]);
        $before=$s;$r=$this->runner($s,$p,$repo,$hook);
        $this->rejected(fn()=> $r->run(new UpgradeExportRequest('publish-audit','1.0.0','1.0.1')));
        self::assertSame(0,$repo->writes);
        self::assertSame($before,$s);
    }

    public static function receiptFailures():iterable{
        foreach(['wrong-code','wrong-version','wrong-hash','missing','drift','throw-after-write'] as $fault)yield [$fault];
    }
    #[DataProvider('receiptFailures')]
    public function testInvalidReceiptOrReadbackCannotAcknowledgePublication(string $fault):void{
        $repo=new AuditPublicationRepository($fault);
        $this->rejected(fn()=> $this->runner($this->snapshot(),$this->plan(),$repo)->run(
            new UpgradeExportRequest('publish-audit','1.0.0','1.0.1')));
        // No retry or automatic deletion even if the outcome is uncertain.
        self::assertSame(1,$repo->writes);
        if($fault!=='missing')self::assertNotNull($repo->stored);
    }

    public function testContextualSmokeAndCompensationBoundToPublishedArtifact():void{
        $s=$this->snapshot();
        $s['conditions']=[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1]]];
        $p=$this->plan([['type'=>'PATCH_RULE','edgeId'=>0,'rule'=>['rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1.0]]]]);
        $repo=new AuditPublicationRepository();
        $r=$this->runner($s,$p,$repo,smoke:new EngineRuntimeDryRun(context:new \ExecKernel\Domain\Session\Context(['v'=>1.0])));
        $result=$r->run(new UpgradeExportRequest('publish-audit','1.0.0','1.0.1'));
        self::assertSame('1.0.1',$result->published->graphVersion);
        self::assertSame($repo->stored->snapshotHash(),$result->published->snapshotHash);
        self::assertSame($result->published->snapshotHash,$result->rollbackPlan->sourceSnapshotHash);
        self::assertSame(1.0,$repo->stored->graphSnapshot['conditions'][0]['params']['value']);
        $comp=(new MigrationApplier())->apply($result->rollbackPlan,$repo->stored->graphSnapshot,CompatibilityMode::LOOSE);
        self::assertSame(1,$comp['conditions'][0]['params']['value']);
        self::assertSame(['1.0.1-mig.001','1.0.1-mig.002'],$comp['applied_migrations']);
        $hash=$repo->stored->snapshotHash();
        $this->rejected(fn()=> $r->run(new UpgradeExportRequest('publish-audit','1.0.0','1.0.1')));
        self::assertSame(1,$repo->writes);self::assertSame($hash,$repo->stored->snapshotHash());
    }

    public function testProviderPreservesDeclaredOrderAndSnapshotStageDetachesConfiguration():void{
        $s=$this->snapshot();$s['nodes'][]=['id'=>0,'is_terminal'=>true];
        $s['edges']=[['id'=>5,'from'=>-3,'to'=>9],['id'=>-1,'from'=>-3,'to'=>0]];
        $raw=new \ExecKernel\Infrastructure\Validation\RawGraphData('publish-audit',-3,$s['nodes'],$s['edges'],[],[],[],[],
            '1.0.0','1.0','es',['es'],'1.0',[],[]);
        $provider=new \ExecKernel\Infrastructure\Versioning\Pipeline\InMemoryGraphSnapshotProvider(['publish-audit'=>$raw]);
        $snapshot=$provider->snapshot('publish-audit','1.0.0');
        self::assertSame($s['nodes'],$snapshot['nodes']);
        self::assertSame($s['edges'],$snapshot['edges']);
        $title='Original';$s['metadata'][0]['title']=&$title;
        $stage=new SnapshotExportStage($s);
        $title='Mutated';
        self::assertSame('Original',$stage->export(new UpgradeExportRequest('publish-audit'))->graphSnapshot['metadata'][0]['title']);
    }

}


final class AuditPublicationRepository implements ConfirmedPublishedGraphRepositoryInterface {
    public int $writes=0;public ?UpgradeGraphExport $stored=null;
    public function __construct(private string $fault='none'){}
    public function publish(UpgradeGraphExport $export,?MigrationPlan $plan=null):PublishedGraphReference{
        if($this->stored!==null)throw new RuntimeException('existing revision');
        ++$this->writes;
        if($this->fault!=='missing')$this->stored=$export;
        if($this->fault==='drift'){
            $snapshot=$export->graphSnapshot;$snapshot['metadata'][0]['title']='Other';
            $this->stored=new UpgradeGraphExport($export->graphCode,$snapshot,$export->versions);
        }
        if($this->fault==='throw-after-write')throw new RuntimeException('synthetic acknowledgement lost');
        return new PublishedGraphReference($this->fault==='wrong-code'?'other':$export->graphCode,
            $this->fault==='wrong-version'?'9.0.0':$export->versions->graphVersion,
            $this->fault==='wrong-hash'?str_repeat('0',64):$export->snapshotHash());
    }
    public function readPublished(string $graphCode,string $graphVersion):?UpgradeGraphExport{return $this->stored;}
}
