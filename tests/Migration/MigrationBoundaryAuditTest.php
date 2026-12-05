<?php
declare(strict_types=1);

use ExecKernel\Domain\Migration\{MigrationAction,MigrationPlan};
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Migration\{MigrationPlanParser,MigrationApplier,MigrationValidator,RollbackPlanBuilder,MigrationCliAdapter};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationBoundaryAuditTest extends TestCase
{
    private const MODE=CompatibilityMode::LOOSE;
    private function snapshot():array{
        return ['graph_code'=>'migration-audit','graph_version'=>'1.0.0','engine_version'=>'1.0.0','dsl_version'=>'1.0','schema_version'=>'1.0',
            'root_node_id'=>-3,'default_lang'=>'es','nodes'=>[['id'=>-3,'is_terminal'=>false],['id'=>0,'is_terminal'=>true],['id'=>9,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-3,'to'=>0],['id'=>-7,'from'=>-3,'to'=>9]],'labels'=>[],
            'metadata'=>[['node_id'=>-3,'lang'=>'es','title'=>'Original','subtitle'=>null,'description'=>null]],
            'outputs'=>[],'conditions'=>[],'active_nodes'=>[],'active_edges'=>[],'applied_migrations'=>['1.0.0-mig.001']];
    }
    private function title(string $value='Changed'):array{return ['type'=>MigrationAction::SET_TITLE,'nodeId'=>-3,'lang'=>'es','value'=>$value];}
    private function plan(array $actions,string $version='1.0.0-mig.002'):MigrationPlan{return new MigrationPlan($version,null,null,$actions);}
    private function rejects(callable $call):void{
        try{$call();self::fail('Invalid migration accepted');}
        catch(InvalidArgumentException|\ExecKernel\Exception\ExecKernelException){self::assertTrue(true);}
    }
    public static function invalidPlans():iterable{
        $action='{"type":"SET_TITLE","nodeId":-3,"lang":"es","value":"New"}';
        yield 'duplicate version'=>['{"version":"1.0.0-mig.001","version":"1.0.0-mig.002","actions":['.$action.']}'];
        yield 'duplicate nested value'=>['{"version":"1.0.0-mig.002","actions":[{"type":"SET_TITLE","nodeId":-3,"lang":"es","value":"Old","\u0076alue":"New"}]}'];
        yield 'unknown action'=>['{"version":"1.0.0-mig.002","actions":[{"type":"UNKNOWN"}]}'];
        yield 'bad version'=>['{"version":"1.0.0-mig.002\n","actions":['.$action.']}'];
        yield 'counter overflow'=>['{"version":"1.0.0-mig.999999999999999999999999","actions":['.$action.']}'];
        yield 'base overflow'=>['{"version":"1.0.999999999999999999999999-mig.002","actions":['.$action.']}'];
        yield 'empty actions'=>['{"version":"1.0.0-mig.002","actions":[]}'];
        yield 'object action list'=>['{"version":"1.0.0-mig.002","actions":{"0":'.$action.'}}'];
    }
    #[DataProvider('invalidPlans')]
    public function testParserRejectsAmbiguousOrInvalidPlan(string $json):void{
        $this->rejects(fn()=>(new MigrationPlanParser())->parseString($json,'json'));
    }
    public function testPlanDetachesExternalReferences():void{
        $v='First';$actions=[['type'=>MigrationAction::SET_TITLE,'nodeId'=>-3,'lang'=>'es','value'=>&$v]];
        $p=$this->plan($actions);$v='Second';
        self::assertSame('First',$p->actions[0]['value']);
    }
    public function testVersionLedgerRejectsNumericAliasAndMalformedHistory():void{
        $s=$this->snapshot();$a=new MigrationApplier();
        $this->rejects(fn()=> $a->apply($this->plan([$this->title()],'1.0.0-mig.1'),$s,self::MODE));
        foreach(['bad',['1.0.0-mig.001',1],['1.0.0-mig.001','1.0.0-mig.01']] as $bad){
            $s['applied_migrations']=$bad;
            $this->rejects(fn()=> $a->apply($this->plan([$this->title()]),$s,self::MODE));
        }
    }
    public function testConflictingAliasesRejectWithoutMutatingSnapshot():void{
        $s=$this->snapshot();$before=$s;
        $a=new MigrationApplier();
        foreach([$this->title()+['title'=>'Other'],
            ['type'=>MigrationAction::SET_NODE_TERMINAL,'nodeId'=>0,'is_terminal'=>true,'isTerminal'=>false],
            ['type'=>MigrationAction::CREATE_FLOW_VERSION,'value'=>'1.1.0','version'=>'1.2.0']] as $action){
            $this->rejects(fn()=> $a->apply($this->plan([$action]),$s,self::MODE));
            self::assertSame($before,$s);
        }
    }
    public function testMalformedActiveOrGraphCollectionsAreNotSilentlyDiscarded():void{
        $s=$this->snapshot();$a=new MigrationApplier();
        foreach([['active_nodes'=>['-3']],['active_edges'=>[123]],['conditions'=>'invalid'],['metadata'=>null],['disabled_edges'=>[123]]] as $patch){
            $bad=array_replace($s,$patch);
            $this->rejects(fn()=> $a->apply($this->plan([$this->title()]),$bad,self::MODE));
        }
    }
    public function testPatchReplacesUniqueRuleInPlaceAndKeepsTypedOrder():void{
        $s=$this->snapshot();
        $s['conditions']=[
            ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1]],
            ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'flag','operator'=>'==','value'=>true]],
        ];
        $rule=['rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]];
        $a=new MigrationApplier();
        // Without a selector two existing rules of the same family are ambiguous.
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>MigrationAction::PATCH_RULE,'edgeId'=>0,'rule'=>$rule]]),$s,self::MODE));
        array_pop($s['conditions']);
        $s['conditions'][]=['edge_id'=>-7,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>false]];
        $next=$a->apply($this->plan([['type'=>MigrationAction::PATCH_RULE,'edgeId'=>0,'rule'=>$rule]]),$s,self::MODE);
        self::assertCount(2,$next['conditions']);
        self::assertSame(['edge_id'=>0]+$rule,$next['conditions'][0]);
        self::assertSame($s['conditions'][1],$next['conditions'][1]);
    }
    public function testPatchMissingRuleAndConflictingRuleAliasReject():void{
        $s=$this->snapshot();$a=new MigrationApplier();
        $rule=['rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1]];
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>MigrationAction::PATCH_RULE,'edgeId'=>0,'rule'=>$rule]]),$s,self::MODE));
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>MigrationAction::ADD_RULE,'edgeId'=>0,'rule'=>$rule+['type'=>'custom_rule']]]),$s,self::MODE));
    }
    public function testLooseDuplicateAddDoesNotRewriteExistingNodeOrEdge():void{
        $s=$this->snapshot();$a=new MigrationApplier();
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>MigrationAction::ADD_NODE,'nodeId'=>-3,'metadata'=>['title'=>['es'=>'Other']]]]),$s,self::MODE));
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>MigrationAction::ADD_EDGE,'edgeId'=>0,'from'=>-3,'to'=>9]]),$s,self::MODE));
        $r=$a->apply($this->plan([['type'=>MigrationAction::ADD_EDGE,'edgeId'=>0,'from'=>-3,'to'=>0]]),$s,self::MODE);
        self::assertSame($s['edges'],$r['edges']);
    }
    public function testSuccessfulApplyDoesNotMutateAliasedInput():void{
        $title='Original';$s=$this->snapshot();$s['metadata'][0]['title']=&$title;
        $r=(new MigrationApplier())->apply($this->plan([$this->title()]),$s,self::MODE);
        self::assertSame('Original',$title);self::assertSame('Original',$s['metadata'][0]['title']);
        self::assertSame('Changed',$r['metadata'][0]['title']);
    }
    public function testRollbackRejectsLossyOutputRemoval():void{
        $s=$this->snapshot();$s['outputs']=[['node_id'=>0,'type'=>'content','label'=>'fixture','content'=>'payload']];
        $p=$this->plan([['type'=>MigrationAction::REMOVE_EDGE,'edgeId'=>0],['type'=>MigrationAction::REMOVE_NODE,'nodeId'=>0]]);
        $a=new MigrationApplier();$changed=$a->apply($p,$s,self::MODE);
        self::assertSame([],$changed['outputs']);
        $this->rejects(fn()=> (new RollbackPlanBuilder())->build($p,$s,'1.0.0-mig.003'));
    }
    public function testRollbackOfDuplicateNoopCannotRemoveExistingEdge():void{
        $s=$this->snapshot();$p=$this->plan([['type'=>MigrationAction::ADD_EDGE,'edgeId'=>0,'from'=>-3,'to'=>0]]);
        $this->rejects(fn()=> (new RollbackPlanBuilder())->build($p,$s,'1.0.0-mig.003'));
    }
    public function testRollbackRejectsSameOrEarlierVersionAndWrongSource():void{
        $s=$this->snapshot();$p=$this->plan([$this->title()]);
        $b=new RollbackPlanBuilder();
        foreach(['1.0.0-mig.002','1.0.0-mig.001','1.0.0-mig.999999999999999999999999'] as $id)
            $this->rejects(fn()=> $b->build($p,$s,$id));
    }

    public function testBoundPlanRejectsAnotherSourceOrChangedType():void{
        $s=$this->snapshot();$s['conditions']=[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]]];
        $hash=\ExecKernel\Domain\Migration\MigrationSnapshot::hash($s);
        $p=new MigrationPlan('1.0.0-mig.002',null,null,[$this->title()],sourceSnapshotHash:$hash);
        $a=new MigrationApplier();$r=$a->apply($p,$s,self::MODE);
        self::assertSame('Changed',$r['metadata'][0]['title']);
        foreach([['graph_code'=>'another'],['graph_version'=>'1.1.0'],['conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1]]]]] as $patch)
            $this->rejects(fn()=> $a->apply($p,array_replace($s,$patch),self::MODE));
    }

    public function testVerifiedCompensationPreservesSourceAndRejectsDrift():void{
        $s=$this->snapshot();$s['conditions']=[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1]]];
        $p=$this->plan([['type'=>MigrationAction::PATCH_RULE,'edgeId'=>0,'rule'=>['rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1.0]]]]);
        $a=new MigrationApplier();$changed=$a->apply($p,$s,self::MODE);
        $rollback=(new RollbackPlanBuilder())->build($p,$s,'1.0.0-mig.003');
        self::assertSame(\ExecKernel\Domain\Migration\MigrationSnapshot::hash($changed),$rollback->sourceSnapshotHash);
        $restored=$a->apply($rollback,$changed,self::MODE);
        self::assertSame($s['conditions'],$restored['conditions']);
        self::assertSame(['1.0.0-mig.001','1.0.0-mig.002','1.0.0-mig.003'],$restored['applied_migrations']);
        $drift=$changed;$drift['metadata'][0]['title']='Changed later';
        $this->rejects(fn()=> $a->apply($rollback,$drift,self::MODE));
        self::assertSame(1.0,$changed['conditions'][0]['params']['value']);
    }

    public function testRuleVersionConflictAndStrictActiveRuleEditRejected():void{
        $s=$this->snapshot();
        $rule=['rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1],'version'=>'1.0.0'];
        $s['conditions']=[['edge_id'=>0]+$rule];
        $a=new MigrationApplier();
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>'ADD_RULE','edgeId'=>0,'rule'=>array_replace($rule,['version'=>'1.1.0'])]]),$s,self::MODE));
        $s['active_edges']=[0];
        $this->rejects(fn()=> $a->apply($this->plan([['type'=>'PATCH_RULE','edgeId'=>0,'rule'=>array_replace($rule,['params'=>['key'=>'v','operator'=>'==','value'=>2]])]]),$s,CompatibilityMode::STRICT));
    }

    public function testOutOfOrderLedgerAndRollbackCounterExhaustionReject():void{
        $s=$this->snapshot();$s['applied_migrations']=['1.0.0-mig.003','1.0.0-mig.002'];
        $this->rejects(fn()=> (new MigrationApplier())->apply($this->plan([$this->title()],'1.0.0-mig.004'),$s,self::MODE));
        $s=$this->snapshot();
        $e=new \ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport('migration-audit',$s,
            new \ExecKernel\Domain\Versioning\Pipeline\VersionSet('1.0.0','1.0.0','1.0','1.0'));
        $this->rejects(fn()=> (new \ExecKernel\Infrastructure\Versioning\Pipeline\RollbackPlanStage())->buildRollbackPlan(
            $e,$this->plan([$this->title()],'1.0.0-mig.'.PHP_INT_MAX)));
    }

    public function testDiffBindsExactSourceAndDoesNotSilentlyIgnoreUnsupportedChange():void{
        $s=$this->snapshot();$s['conditions']=[
            ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1]],
            ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
        ];
        $t=$s;$t['conditions']=array_reverse($s['conditions']);
        $before=tempnam(sys_get_temp_dir(),'ek-diff-');$after=tempnam(sys_get_temp_dir(),'ek-diff-');
        try{
            file_put_contents($before,json_encode($s,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            file_put_contents($after,json_encode($t,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            $adapter=new MigrationCliAdapter();
            $p=$adapter->diff($before,$after,'1.0.0-mig.002');
            self::assertSame(\ExecKernel\Domain\Migration\MigrationSnapshot::hash($s),$p->sourceSnapshotHash);
            self::assertSame(MigrationAction::UPDATE_EDGE_RULES,$p->actions[0]['type']);
            self::assertSame($t['conditions'],(new MigrationApplier())->apply($p,$s,self::MODE)['conditions']);
            $t['outputs']=[['node_id'=>0,'type'=>'content','label'=>'fixture','content'=>'new output']];
            file_put_contents($after,json_encode($t,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            $this->rejects(fn()=> $adapter->diff($before,$after,'1.0.0-mig.002'));
        }finally{unlink($before);unlink($after);}
    }

    public function testFemigJsonAndYamlPlansUseSameParserContract():void{
        $base=tempnam(sys_get_temp_dir(),'ek-plan-');$path=$base.'.femig';rename($base,$path);
        try{
            $json=json_encode(['version'=>'1.0.0-mig.002','actions'=>[$this->title()]],JSON_THROW_ON_ERROR);
            file_put_contents($path,$json);
            $e=new \ExecKernel\Domain\Versioning\Pipeline\UpgradeGraphExport('migration-audit',$this->snapshot(),
                new \ExecKernel\Domain\Versioning\Pipeline\VersionSet('1.0.0','1.0.0','1.0','1.0'));
            $stage=new \ExecKernel\Infrastructure\Versioning\Pipeline\MigrationPlanStage(migrationPath:$path);
            self::assertSame('1.0.0-mig.002',$stage->plan($e)->version);
            file_put_contents($path,"version: '1.0.0-mig.002'\nactions:\n  - type: SET_TITLE\n    nodeId: -3\n    lang: es\n    value: Changed\n");
            self::assertSame('Changed',$stage->plan($e)->actions[0]['value']);
        }finally{unlink($path);}
    }


    public function testCliValidateChecksActualCandidateWithoutWriting():void{
        $s=$this->snapshot();$s['active_nodes']=[0];
        $snapshot=tempnam(sys_get_temp_dir(),'ek-validate-');
        $plan=tempnam(sys_get_temp_dir(),'ek-validate-');
        try {
            $source=json_encode($s,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            file_put_contents($snapshot,$source);
            file_put_contents($plan,json_encode(['version'=>'1.0.0-mig.002','actions'=>[
                ['type'=>'REMOVE_EDGE','edgeId'=>0],['type'=>'REMOVE_NODE','nodeId'=>0],
            ]],JSON_THROW_ON_ERROR));
            $this->rejects(fn()=> (new MigrationCliAdapter())->validate($plan,$snapshot,self::MODE));
            self::assertSame($source,file_get_contents($snapshot));
        }finally{unlink($snapshot);unlink($plan);}
    }

}
