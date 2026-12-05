<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeveloperCliAuditTest extends TestCase
{
    private string $dir;
    private string $source;
    protected function setUp():void{
        $this->dir=sys_get_temp_dir().'/ek-dx-'.bin2hex(random_bytes(8));
        mkdir($this->dir,0700);
        $this->source=json_encode(['graph_code'=>'dx-audit','root_node_id'=>0,'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-7,'is_terminal'=>true]],
            'edges'=>[['id'=>-3,'from'=>0,'to'=>-7]],'labels'=>[['edge_id'=>-3,'lang'=>'es','text'=>'Continue']],
            'metadata'=>[['node_id'=>0,'lang'=>'es','title'=>'Original'],['node_id'=>-7,'lang'=>'es','title'=>'Done']],
            'conditions'=>[['edge_id'=>-3,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1.0]]],
            'outputs'=>[]],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        file_put_contents($this->dir.'/graph.json',$this->source);
        file_put_contents($this->dir.'/plan.femig','{"version":"1.0.0-mig.001","actions":[{"type":"RENAME_NODE","nodeId":0,"lang":"es","title":"New"}]}');
    }
    protected function tearDown():void{
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $item){if($item->isDir()&&!$item->isLink())rmdir($item->getPathname());else unlink($item->getPathname());}
        rmdir($this->dir);
    }
    private function invokeCli(array $args,string $input='',string $binary='execkernel'):array{
        $args=array_map(fn($a)=>str_replace('@dir',$this->dir,$a),$args);
        $p=proc_open([PHP_BINARY,dirname(__DIR__,2).'/bin/'.$binary,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($p))throw new RuntimeException('Unable to start CLI fixture');
        if($input!=='')fwrite($pipes[0],$input);
        fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
        fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);
        return [$rc,$out,$err,json_decode($out,true)];
    }
    public static function badArguments():iterable{
        yield 'unknown scaffold option'=>[['scaffold','list','--unknown=yes','--json']];
        yield 'duplicate scaffold flag'=>[['scaffold','list','--json','--json']];
        yield 'stray positional'=>[['scaffold','list','stray','--json']];
        yield 'missing option value'=>[['scaffold','init','--template','--json']];
        yield 'invalid boolean'=>[['scaffold','list','--json=maybe']];
        yield 'unknown migrate option'=>[['migrate','inspect','--plan=@dir/plan.femig','--typo=yes','--json']];
        yield 'duplicate migrate option'=>[['migrate','inspect','--plan=@dir/plan.femig','--plan=@dir/plan.femig','--json']];
        yield 'invalid migrate mode'=>[['migrate','apply','--plan=@dir/plan.femig','--graph=@dir/graph.json','--mode=other','--json']];
        yield 'missing migrate subcommand'=>[['migrate','--json']];
        yield 'unknown command'=>[['unknown','--json']];
    }
    #[DataProvider('badArguments')]
    public function testUsageFailureIsStructured(array $args):void{
        [$rc,$out,$err,$d]=$this->invokeCli($args);
        self::assertSame(4,$rc,$out.$err);
        self::assertIsArray($d,$out.$err);
        self::assertFalse($d['ok']);
        self::assertSame('EK-LOADER-004',$d['error']['ek_code']);
        self::assertSame('',$err);
    }
    public function testHelpIsSuccessfulAndDoesNotNeedInput():void{
        foreach([['--help'],['migrate','--help'],['scaffold','list','--help'],['validate','--help'],['bench','--help']] as $args){
            [$rc,$out,$err]=$this->invokeCli($args);
            self::assertSame(0,$rc,$out.$err);self::assertStringContainsString('execkernel',$out);self::assertSame('',$err);
        }
    }
    public function testGraphOutputNeverReplacesInputOrExistingArtifact():void{
        $dest=$this->dir.'/existing.json';file_put_contents($dest,'sentinel');
        foreach(['graph.json','existing.json'] as $name){
            [$rc]=$this->invokeCli(['graph','export','@dir/graph.json','--format=json','--out=@dir/'.$name]);
            self::assertNotSame(0,$rc);
        }
        self::assertSame($this->source,file_get_contents($this->dir.'/graph.json'));
        self::assertSame('sentinel',file_get_contents($dest));
        [$rc]=$this->invokeCli(['graph','export','@dir/graph.json','--format=json','--out=@dir/new.json']);
        self::assertSame(0,$rc);self::assertFileExists($this->dir.'/new.json');
    }
    public function testSymlinkAndHardlinkOutputNeverModifyTarget():void{
        symlink($this->dir.'/graph.json',$this->dir.'/link.json');
        link($this->dir.'/graph.json',$this->dir.'/hard.json');
        foreach(['link.json','hard.json'] as $name){
            [$rc]=$this->invokeCli(['graph','export','@dir/graph.json','--format=json','--out=@dir/'.$name]);
            self::assertNotSame(0,$rc);
        }
        self::assertSame($this->source,file_get_contents($this->dir.'/graph.json'));
    }
    public function testOptimizerRejectsDuplicateAndPositionalArgs():void{
        foreach([['--mode=strict','--mode=permissive'],['unexpected']] as $tail){
            [$rc]=$this->invokeCli(['optimize','--graph=@dir/graph.json',...$tail]);
            self::assertSame(4,$rc);
        }
    }
    public function testBenchmarkReportRejectsCollisionsBeforeWritingAnyArtifact():void{
        $locust=dirname(__DIR__).'/Benchmarks/fixtures/locust_summary.json';
        $base=['bench','--report','--locust='.$locust];
        file_put_contents($this->dir.'/existing.json','sentinel');
        foreach([['--output=@dir/out.md','--output-json=@dir/existing.json'],
            ['--output=@dir/out.md','--output-json=@dir/out.md'],
            ['--output=@dir/out.md','--unknown=1']] as $args){
            [$rc]=$this->invokeCli([...$base,...$args]);
            self::assertNotSame(0,$rc);self::assertFileDoesNotExist($this->dir.'/out.md');
            self::assertSame('sentinel',file_get_contents($this->dir.'/existing.json'));
        }
    }
    public function testGraphJsonSeparatedFalseAndStdinRemainUnambiguous():void{
        [$rc,$out]=$this->invokeCli(['validate','--json','false','@dir/graph.json']);
        self::assertSame(0,$rc);self::assertNull(json_decode($out,true));
        [$rc,$out,$err,$d]=$this->invokeCli(['validate','--json','-'],$this->source);
        self::assertSame(0,$rc,$out.$err);self::assertTrue($d['ok']);
    }
    public function testDebugRejectsMismatchedMissingRevisionEvenOnTerminal():void{
        $s=json_decode($this->source,true,512,JSON_THROW_ON_ERROR);
        $s['graph_version']='1.0.0';$s['dsl_version']='1.0';
        file_put_contents($this->dir.'/versioned.json',json_encode($s,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        file_put_contents($this->dir.'/state.json',json_encode(['graph_code'=>'dx-audit','current_node'=>-7,'context'=>[],
            'history'=>['nodes'=>[0,-7],'edges'=>[-3]],'created_at'=>1,'updated_at'=>1,'last_transition_at'=>1,
            'graph_version'=>null,'dsl_version'=>null],JSON_THROW_ON_ERROR));
        [$rc,$out,$err,$d]=$this->invokeCli(['condition','--graph=@dir/versioned.json','--state=@dir/state.json','--edge=-3'],'','ek-debug');
        self::assertSame(2,$rc,$out.$err);self::assertSame('EK-GRAPH-060',$d['ek_code']);
    }
    public function testGraphMalformedJsonFlagStillReturnsMachineReadableUsageError():void{
        [$rc,$out,$err,$d]=$this->invokeCli(['validate','@dir/graph.json','--json=maybe']);
        self::assertSame(4,$rc,$out.$err);
        self::assertIsArray($d,$out.$err);self::assertFalse($d['ok']);
        self::assertSame('EK-LOADER-004',$d['error']['ek_code']);self::assertSame('',$err);
    }
    public function testInvalidMigrationInputIsNotUnexpectedInternalFailure():void{
        file_put_contents($this->dir.'/bad.femig','{"version":"bad","actions":[]}');
        [$rc,$out,$err,$d]=$this->invokeCli(['migrate','inspect','--plan=@dir/bad.femig','--json']);
        self::assertSame(4,$rc,$out.$err);
        self::assertFalse($d['ok']);self::assertSame('EK-LOADER-004',$d['error']['ek_code']);
        self::assertSame('',$err);
    }
    public function testBenchmarkModesRejectIgnoredOptionsAndAliasConflict():void{
        foreach([
            ['--compare','--baseline=@dir/graph.json','--report=@dir/graph.json','--report-path=@dir/graph.json'],
            ['--compare','--baseline=@dir/graph.json','--report=@dir/graph.json','--output=@dir/no.md'],
            ['--report','--measurement=@dir/graph.json','--template=@dir/graph.json','--output=@dir/no.md'],
            ['--report','--locust=@dir/graph.json','--baseline=@dir/graph.json','--output=@dir/no.md'],
        ] as $tail){
            [$rc]=$this->invokeCli(['bench',...$tail]);self::assertSame(4,$rc);
            self::assertFileDoesNotExist($this->dir.'/no.md');
        }
    }
    public function testDiagnosticPayloadsRepeatExactlyApartFromInformationalTimestamp():void{
        foreach([['validate'],['lint'],['explain'],['graph','stats']] as $args){
            [$a,$outA,$errA,$first]=$this->invokeCli([...$args,'@dir/graph.json','--json']);
            [$b,$outB,$errB,$second]=$this->invokeCli([...$args,'@dir/graph.json','--json']);
            self::assertSame(0,$a,$outA.$errA);self::assertSame(0,$b,$outB.$errB);
            self::assertSame(1,substr_count(trim($outA),"\n")+1);
            self::assertSame(1,substr_count(trim($outB),"\n")+1);
            self::assertNotEmpty($first['timestamp']);self::assertNotEmpty($second['timestamp']);
            unset($first['timestamp'],$second['timestamp']);
            self::assertSame($first,$second);
        }
        self::assertSame($this->source,file_get_contents($this->dir.'/graph.json'));
    }
    public function testGraphArtifactStdoutRemainsPortableAndMatchesNewFile():void{
        [$rc,$out,$err,$d]=$this->invokeCli(['graph','export','@dir/graph.json','--format=json']);
        self::assertSame(0,$rc,$out.$err);
        [$rc2,$out2,$err2]=$this->invokeCli(['graph','export','@dir/graph.json','--format=json','--out=@dir/result.json']);
        self::assertSame(0,$rc2,$out2.$err2);
        self::assertSame('',$out2);
        self::assertSame($d,json_decode(file_get_contents($this->dir.'/result.json'),true,512,JSON_THROW_ON_ERROR));
        self::assertSame(1.0,$d['conditions'][0]['params']['value']);
    }

}
