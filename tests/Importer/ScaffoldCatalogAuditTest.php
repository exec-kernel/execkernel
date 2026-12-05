<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;

final class ScaffoldCatalogAuditTest extends TestCase
{
    private const CODE='wizard_onboarding_v1';
    private string $dir;
    private string $root;
    protected function setUp():void{
        $this->root=dirname(__DIR__,2);
        $this->dir=sys_get_temp_dir().'/ek-scaffold-audit-'.bin2hex(random_bytes(8));
        mkdir($this->dir,0700);
    }
    protected function tearDown():void{
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $item){
            if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());
        }
        rmdir($this->dir);
    }
    private function invoke(array $args,?string $root=null):array{
        $args=array_map(fn($a)=>str_replace('@dir',$this->dir,$a),$args);
        $p=proc_open([PHP_BINARY,($root??$this->root).'/bin/execkernel',...$args,'--json'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('CLI fixture unavailable');
        fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);
        return [$rc,json_decode($out,true),$out,$err];
    }
    private function rejects(array $args,?string $root=null):void{
        [$rc,$d,$out,$err]=$this->invoke($args,$root);
        self::assertNotSame(0,$rc,$out.$err);self::assertIsArray($d,$out.$err);
        self::assertFalse($d['ok']);self::assertNotEmpty($d['error']['ek_code']);self::assertSame('',$err);
    }
    private function initArgs(string $code='wizard_fixture_v1',string $version='v1',string $out='@dir/init'):array{
        return ['scaffold','init','--template='.$code,'--version='.$version,'--family=wizard','--output='.$out];
    }
    private function exportArgs(string $out='@dir/export',string $format='json'):array{
        return ['scaffold','export','--template='.self::CODE,'--version=v1','--format='.$format,'--output='.$out];
    }
    public static function invalidVersions():iterable{
        foreach(['v1.2.3.4','v01','v999999999999999999999999',"v1\n"] as $v)yield [$v];
    }
    #[DataProvider('invalidVersions')]
    public function testInvalidNamingRejectedBeforeCreatingDirectories(string $v):void{
        $this->rejects([...$this->initArgs('wizard_fixture_'.$v,$v),'--dry-run=false']);
        self::assertFileDoesNotExist($this->dir.'/init');
    }
    public function testDryRunAndWriteAgreeOnCanonicalScaffold():void{
        $args=$this->initArgs('wizard_fixture_v1.2','v1.2');
        [$rc,$dry,$out,$err]=$this->invoke($args);self::assertSame(0,$rc,$out.$err);
        self::assertTrue($dry['summary']['dry_run']);self::assertFileDoesNotExist($this->dir.'/init');
        [$rc,$actual,$out,$err]=$this->invoke([...$args,'--dry-run=false']);self::assertSame(0,$rc,$out.$err);
        self::assertFalse($actual['summary']['dry_run']);self::assertSame($dry['data'],$actual['data']);
        foreach($actual['data']['paths'] as $file)self::assertFileExists($file);
        $graph=json_decode(file_get_contents($actual['data']['paths'][0]),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('1.2.0',$graph['graphVersion']);
        $g=(new SchemaImporter(strict:true,compatibilityMode:CompatibilityMode::STRICT))->importJson($graph);
        self::assertSame('wizard_fixture_v1.2',$g->graphCode);
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $s=$engine->start($g,'es')->state;$r=$engine->choose($g,$s,10,'es');
        self::assertSame(2,$r->state->currentNodeId);self::assertSame([10],$r->state->history->edges());
        self::assertSame('pending',$actual['data']['manifest']['status']);
        $before=array_map('sha1_file',$actual['data']['paths']);
        $this->rejects([...$args,'--dry-run=false']);
        self::assertSame($before,array_map('sha1_file',$actual['data']['paths']));
    }
    public function testLateInitCollisionPreflightDoesNotCreateFirstGraph():void{
        $meta=$this->dir.'/init/wizard/wizard_fixture_v1/v1/meta';mkdir($meta,0700,true);
        file_put_contents($meta.'/README.md','keep');
        $this->rejects([...$this->initArgs(),'--dry-run=false']);
        self::assertSame('keep',file_get_contents($meta.'/README.md'));
        self::assertFileDoesNotExist(dirname($meta).'/json');
        self::assertFileDoesNotExist($meta.'/manifest.json');
    }
    public function testExportCollisionDoesNotCreateGraphOrChangeReadme():void{
        mkdir($this->dir.'/export');file_put_contents($this->dir.'/export/README.md','keep');
        $this->rejects($this->exportArgs());
        self::assertSame('keep',file_get_contents($this->dir.'/export/README.md'));
        self::assertFileDoesNotExist($this->dir.'/export/graph.json');
    }
    public function testOutputDirectorySymlinkAndTraversalRejected():void{
        mkdir($this->dir.'/target');symlink($this->dir.'/target',$this->dir.'/link');
        $this->rejects($this->exportArgs('@dir/link'));
        $this->rejects([...$this->initArgs(out:'@dir/link'),'--dry-run=false']);
        $this->rejects($this->exportArgs('@dir/target/../outside'));
        self::assertSame([],glob($this->dir.'/target/*'));self::assertFileDoesNotExist($this->dir.'/outside');
    }
    public function testDanglingOutputSymlinkIsNotOverwritten():void{
        mkdir($this->dir.'/export');symlink($this->dir.'/missing',$this->dir.'/export/graph.json');
        $this->rejects($this->exportArgs());
        self::assertTrue(is_link($this->dir.'/export/graph.json'));
        self::assertFileDoesNotExist($this->dir.'/missing');self::assertFileDoesNotExist($this->dir.'/export/README.md');
    }
    public function testInvalidParentFailsWithoutCreatingSibling():void{
        $base=$this->dir.'/init/wizard/wizard_fixture_v1/v1';mkdir($base,0700,true);
        file_put_contents($base.'/meta','sentinel');
        $this->rejects([...$this->initArgs(),'--dry-run=false']);
        self::assertSame('sentinel',file_get_contents($base.'/meta'));self::assertFileDoesNotExist($base.'/json');
    }
    public function testUnsupportedFormatDoesNotCreateOutput():void{
        foreach(['dsl','mermaid'] as $format){
            $this->rejects($this->exportArgs('@dir/export',$format));
            self::assertFileDoesNotExist($this->dir.'/export');
        }
    }

    /** A private catalog mirror, never modify official repo files. */
    private function catalog(string $fault):string{
        $root=$this->dir.'/mirror';mkdir($root.'/bin',0700,true);
        foreach(glob($this->root.'/bin/*') as $file)if(is_file($file))copy($file,$root.'/bin/'.basename($file));
        foreach(['src','Infrastructure','Application','tests','vendor','tools'] as $name)
            if(is_dir($this->root.'/'.$name))symlink($this->root.'/'.$name,$root.'/'.$name);
        $docs=$root.'/resources';$official=$this->root.'/resources';
        $entry=$docs.'/templates/wizard/'.self::CODE.'/v1';
        mkdir($entry.'/json',0700,true);mkdir($entry.'/meta',0700,true);
        mkdir($docs.'/schemas',0700,true);copy($official.'/schemas/execkernel_template_manifest_schema.json',$docs.'/schemas/execkernel_template_manifest_schema.json');
        $from=$official.'/templates/wizard/'.self::CODE.'/v1';
        copy($from.'/json/graph.json',$entry.'/json/graph.json');
        copy($from.'/meta/README.md',$entry.'/meta/README.md');
        $manifest=json_decode(file_get_contents($from.'/meta/manifest.json'),true,512,JSON_THROW_ON_ERROR);
        switch($fault){
            case 'identity':$manifest['family']='funnel';break;
            case 'version':$manifest['version']='v2';break;
            case 'formats-object':$manifest['supportedFormats']=['a'=>'json'];break;
            case 'formats-nested':$manifest['supportedFormats']=[['json']];break;
            case 'missing-format':$manifest['supportedFormats'][]='dsl';break;
            case 'missing-json':$manifest['supportedFormats']=['dsl'];mkdir($entry.'/dsl');file_put_contents($entry.'/dsl/graph.dsl','placeholder');unlink($entry.'/json/graph.json');break;
            case 'blank-description':$manifest['description']='   ';break;
            case 'pending':$manifest['status']='pending';break;
            case 'wrong-graph':$g=json_decode(file_get_contents($entry.'/json/graph.json'),true);$g['graphCode']='other';file_put_contents($entry.'/json/graph.json',json_encode($g));break;
            case 'invalid-graph':$g=json_decode(file_get_contents($entry.'/json/graph.json'),true);$g['edges'][0]['toNode']=999;file_put_contents($entry.'/json/graph.json',json_encode($g));break;
            case 'missing-readme':unlink($entry.'/meta/README.md');break;
            case 'linked-graph':unlink($entry.'/json/graph.json');symlink($from.'/json/graph.json',$entry.'/json/graph.json');break;
        }
        $json=json_encode($manifest,JSON_THROW_ON_ERROR);
        if($fault==='duplicate-key')$json=str_replace('"status":"published"','"status":"pending","\u0073tatus":"published"',$json);
        file_put_contents($entry.'/meta/manifest.json',$json);
        if($fault==='wrong-layout')rename($entry,dirname($entry).'/v2');
        if($fault==='missing-manifest')unlink($entry.'/meta/manifest.json');
        if($fault==='root-link'){
            rename($docs.'/templates',$docs.'/linked-templates');
            symlink($docs.'/linked-templates',$docs.'/templates');
        }
        if($fault==='linked-directory'){
            rename($entry.'/json',$docs.'/linked-json');
            symlink($docs.'/linked-json',$entry.'/json');
        }
        return $root;
    }
    public static function badCatalogs():iterable{
        foreach(['identity','version','formats-object','formats-nested','missing-format','missing-json','blank-description','wrong-graph','invalid-graph','missing-readme','linked-graph','duplicate-key','wrong-layout','missing-manifest','root-link','linked-directory'] as $fault)yield $fault=>[$fault];
    }
    #[DataProvider('badCatalogs')]
    public function testBrokenCatalogNeverAdvertisesPublishedTemplate(string $fault):void{
        $root=$this->catalog($fault);
        $this->rejects(['scaffold','list'],$root);
        $this->rejects($this->exportArgs(),$root);
        self::assertFileDoesNotExist($this->dir.'/export');
    }
    public function testPendingTemplateVisibleButNotExportable():void{
        $root=$this->catalog('pending');
        [$rc,$d,$out,$err]=$this->invoke(['scaffold','list','--status=pending'],$root);
        self::assertSame(0,$rc,$out.$err);self::assertSame(1,$d['summary']['templates']);
        $this->rejects($this->exportArgs(),$root);self::assertFileDoesNotExist($this->dir.'/export');
    }
    public function testOfficialCatalogFiltersMatchPhysicalFormats():void{
        [$rc,$d,$out,$err]=$this->invoke(['scaffold','list','--status=published','--format=json']);
        self::assertSame(0,$rc,$out.$err);self::assertSame(8,$d['summary']['templates']);
        $rows=$d['data']['templates'];$codes=array_column($rows,'templateCode');$sorted=$codes;sort($sorted,SORT_STRING);
        self::assertSame($sorted,$codes);self::assertCount(8,array_unique($codes));
        foreach(['wizard','decision_tree','eligibility','funnel'] as $family){
            [$rc,$d]=$this->invoke(['scaffold','list','--family='.$family]);
            self::assertSame(0,$rc);self::assertSame(2,$d['summary']['templates']);
        }
        foreach(['dsl','mermaid'] as $format){
            [$rc,$d]=$this->invoke(['scaffold','list','--format='.$format]);
            self::assertSame(0,$rc);self::assertSame(0,$d['summary']['templates']);
        }
    }

    public function testDryRunReportsExistingCollisionWithoutWriting():void{
        $meta=$this->dir.'/init/wizard/wizard_fixture_v1/v1/meta';
        mkdir($meta,0700,true);file_put_contents($meta.'/manifest.json','keep');
        $this->rejects($this->initArgs());
        self::assertSame('keep',file_get_contents($meta.'/manifest.json'));
        self::assertFileDoesNotExist(dirname($meta).'/json');
    }

    public static function templates():iterable{
        yield 'wizard onboarding'=>['wizard','wizard_onboarding_v1','Has completado el flujo de onboarding.'];
        yield 'wizard product setup'=>['wizard','wizard_product_setup_v1','La configuración básica del producto está lista.'];
        yield 'issue triage'=>['decision_tree','decision_tree_issue_triage_v1','Se ha determinado una ruta de resolución básica.'];
        yield 'support routing'=>['decision_tree','decision_tree_support_routing_v1','La solicitud se ha asignado a la ruta adecuada.'];
        yield 'membership check'=>['eligibility','eligibility_membership_check_v1','Se ha completado la validación básica de membresía.'];
        yield 'subsidy check'=>['eligibility','eligibility_subsidy_check_v1','Se ha completado la validación básica de elegibilidad.'];
        yield 'demo request'=>['funnel','funnel_demo_request_v1','Hemos registrado la solicitud de demo.'];
        yield 'signup capture'=>['funnel','funnel_signup_capture_v1','Se ha capturado la información básica de registro.'];
    }
    #[DataProvider('templates')]
    public function testOfficialExportRunsDocumentedPath(string $family,string $code,string $content):void{
        $original=$this->root.'/resources/templates/'.$family.'/'.$code.'/v1';
        $hash=hash_file('sha256',$original.'/json/graph.json');
        [$rc,$d,$out,$err]=$this->invoke(['scaffold','export','--template='.$code,'--version=v1','--format=json','--output=@dir/export']);
        self::assertSame(0,$rc,$out.$err);self::assertSame('published',$d['data']['manifest']['status']);
        self::assertSame($hash,hash_file('sha256',$this->dir.'/export/graph.json'));
        self::assertSame(file_get_contents($original.'/meta/README.md'),file_get_contents($this->dir.'/export/README.md'));
        $p=json_decode(file_get_contents($this->dir.'/export/graph.json'),true,512,JSON_THROW_ON_ERROR);
        // Existing templates intentionally remain legacy-unversioned.
        $g=(new SchemaImporter(strict:true))->importJson($p);
        self::assertSame($code,$g->graphCode);
        $engine=(new ExecKernelFactory())->build(timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $start=$engine->start($g,'es',new Context(['fixture'=>1.0]),deferEvents:true);$start->eventBatch?->discard();
        self::assertSame(1,$start->state->currentNodeId);
        self::assertSame('available',$start->payload['edges'][0]['availability']);
        self::assertSame([1],array_column($start->payload['edges'],'id'));
        $end=$engine->choose($g,$start->state,1,'es',deferEvents:true);$end->eventBatch?->discard();
        self::assertSame(2,$end->state->currentNodeId);
        self::assertSame([1,2],$end->state->history->nodes());self::assertSame([1],$end->state->history->edges());
        self::assertSame(1.0,$end->state->context->get('fixture'));
        self::assertSame($content,$end->payload['outputs'][0]['content']);
        self::assertSame($end->state->toArray(),$engine->resume($g,$end->state,'es')->state->toArray());
        $this->rejects(['scaffold','export','--template='.$code,'--version=v1','--format=json','--output=@dir/export']);
        self::assertSame($hash,hash_file('sha256',$original.'/json/graph.json'));
        self::assertSame($hash,hash_file('sha256',$this->dir.'/export/graph.json'));
    }


    public function testIncompatibleGeneratedGraphRevisionFailsBeforeWritingEvenInDryRun():void{
        foreach(['v2.3.4','v3','v0'] as $version){
            $args=$this->initArgs('wizard_fixture_'.$version,$version);
            $this->rejects($args);
            $this->rejects([...$args,'--dry-run=false']);
            self::assertFileDoesNotExist($this->dir.'/init');
        }
    }

}
