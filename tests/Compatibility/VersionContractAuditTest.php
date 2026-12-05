<?php
declare(strict_types=1);

use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\{CompatibilityLevel,CompatibilityMatrix,CompatibilityMode,EditorModelCompatibilityMatrix,SdkApiCompatibilityMatrix};
use ExecKernel\Domain\Versioning\Pipeline\{VersionSet,UpgradeGraphExport};
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;
use ExecKernel\Infrastructure\Versioning\Pipeline\CompatibilityCheckStage;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Exception\ExecKernelException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionContractAuditTest extends TestCase
{
    private static function raw():array {
        return json_decode(file_get_contents(dirname(__DIR__,2).'/resources/versioning/EXECKERNEL_VERSION_MATRIX.json'),true,512,JSON_THROW_ON_ERROR);
    }

    private static function load(string $raw):CompatibilityMatrixLoader {
        $path=tempnam(sys_get_temp_dir(),'ek-matrix-audit-');
        try{file_put_contents($path,$raw);return new CompatibilityMatrixLoader($path);}
        finally{unlink($path);}
    }
    public static function malformedMatrices():iterable {
        $base=self::raw();
        foreach(['engine_model','editor_model','sdk_api'] as $section){
            $p=$base;$p[$section]['matrix'][-1]=$p[$section]['matrix'][1];
            yield 'negative major '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
            $p=$base;$p[$section]['matrix']['999999999999999999999999']=$p[$section]['matrix'][1];
            yield 'overflow major '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
        }
        $raw=json_encode($base,JSON_THROW_ON_ERROR);
        yield 'duplicate key'=>[str_replace('"1":"compatible"','"1":"incompatible","1":"compatible"',$raw)];
        yield 'escaped duplicate key'=>[str_replace('"1":"compatible"','"\u0031":"incompatible","1":"compatible"',$raw)];
        foreach(['engine_model'=>'engine_major','editor_model'=>'editor_major'] as $section=>$key){
            $p=$base;$p[$section]['minor_constraints'][]=$p[$section]['minor_constraints'][0];
            yield 'duplicate constraint '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
            $p=$base;$p[$section]['minor_constraints'][0]['max_minor']=-1;
            yield 'negative minor '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
            $p=$base;$p[$section]['minor_constraints'][0]['level']='compatible';
            if($section==='editor_model')$p[$section]['minor_constraints'][0]['model_major']=3;
            yield 'constraint relaxes base '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
            $p=$base;$p[$section]['minor_constraints'][0][$key]=99;
            yield 'constraint missing base '.$section=>[json_encode($p,JSON_THROW_ON_ERROR)];
        }
        $p=$base;$p['sdk_api']['matrix'][1]=['v01'];
        yield 'noncanonical api number'=>[json_encode($p,JSON_THROW_ON_ERROR)];
        $p=$base;$p['sdk_api']['matrix'][1]=['v999999999999999999999999'];
        yield 'overflow api number'=>[json_encode($p,JSON_THROW_ON_ERROR)];
        $p=$base;$p['sdk_api']['matrix'][1]=['v1','1'];
        yield 'duplicate normalized API version'=>[json_encode($p,JSON_THROW_ON_ERROR)];
        $p=$base;$p['sdk_api']['matrix'][1]=['a'=>'v1'];
        yield 'API version object instead of list'=>[json_encode($p,JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('malformedMatrices')]
    public function testInvalidMatricesRejectAtConfiguration(string $json):void {
        $this->expectException(InvalidArgumentException::class);
        self::load($json);
    }

    public function testOfficialMatrixRemainsExact():void {
        $loader=new CompatibilityMatrixLoader();
        $engine=new CompatibilityMatrix($loader);
        $editor=new EditorModelCompatibilityMatrix($loader);
        foreach(self::raw()['engine_model']['matrix'] as $major=>$models){
            foreach($models as $model=>$level)self::assertSame($level,$engine->modelCompatibility($major,$model,0)->value);
        }
        self::assertSame(CompatibilityLevel::WARNING,$engine->modelCompatibility(1,2,3));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE,$engine->modelCompatibility(1,2,4));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE,$engine->modelCompatibility(99,1,0));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE,$engine->modelCompatibility(1,1,-1));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE,$editor->modelCompatibility(1,1,-1));
        self::assertSame(CompatibilityLevel::COMPATIBLE,$editor->modelCompatibility(1,2,0));
        self::assertSame(CompatibilityLevel::INCOMPATIBLE,$editor->modelCompatibility(1,2,1));
    }

    public function testSdkVersionNumbersMustNotOverflowOrAcceptFinalNewline():void {
        $m=new SdkApiCompatibilityMatrix(new CompatibilityMatrixLoader());
        foreach(["1.0.0\n",'1.999999999999999999999.0','1.0.999999999999999999999','999999999999999999999.0.0'] as $v)
            self::assertNull($m->parseSdkMajor($v));
        foreach(['v01','v999999999999999999999','-1'] as $v)self::assertNull($m->normalizeApiVersion($v));
        self::assertSame(1,$m->parseSdkMajor('1.0.0'));
        self::assertSame('v1',$m->normalizeApiVersion(' V1 '));
    }

    private function graph(array $versions=[]):array{
        return $versions+['graph_code'=>'version-audit','graph_version'=>'1.0.0','schema_version'=>'1.0','dsl_version'=>'1.0',
            'root_node_id'=>1,'default_lang'=>'es','nodes'=>[['id'=>1],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>10,'from'=>1,'to'=>2]]];
    }

    public static function malformedVersions():iterable {
        yield 'graph patch overflow'=>[['graph_version'=>'1.0.9999999999999999999999']];
        yield 'graph newline'=>[['graph_version'=>"1.0.0\n"]];
        yield 'schema ignored patch overflow'=>[['schema_version'=>'1.0.9999999999999999999999']];
        yield 'dsl newline'=>[['dsl_version'=>"1.0\n"]];
    }

    #[DataProvider('malformedVersions')]
    public function testStrictLoaderRejectsInvalidVersionComponents(array $versions):void{
        try{(new ArrayGraphLoader($this->graph($versions),compatibilityMode:CompatibilityMode::STRICT))->load('version-audit');
            self::fail('Invalid version accepted');}
        catch(ExecKernelException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
    }

    public function testStrictPipelineRequiresSameCoreVersionsAsLoader():void{
        $stage=new CompatibilityCheckStage(CompatibilityMode::STRICT);
        foreach([new VersionSet('1.0.0',null,'1.0','1.0'),new VersionSet('1.0.0','1.0.0',null,'1.0'),
            new VersionSet('1.0.0','1.0.0','1.0',null)] as $versions){
            try{$stage->checkCompatibility(new UpgradeGraphExport('version-audit',$this->graph(),$versions));
                self::fail('Strict pipeline accepted missing version');}
            catch(\ExecKernel\Exception\VersionCompatibilityException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
        }
    }

    public function testRuleVersionRejectsOverflowEvenWhenMajorMatches():void{
        $graph=$this->graph();
        $graph['conditions']=[['edge_id'=>10,'rule'=>'context_value','params'=>['key'=>'v','operator'=>'==','value'=>1],
            'version'=>'1.0.999999999999999999999']];
        $this->expectException(\ExecKernel\Exception\VersionCompatibilityException::class);
        (new ArrayGraphLoader($graph))->load('version-audit');
    }

    public function testPipelineCannotAcceptOverflowedEngineOrSdk():void{
        $stage=new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        foreach([new VersionSet('1.0.99999999999999999999','1.0.0','1.0','1.0'),
            new VersionSet('1.0.0','1.0.0','1.0','1.0',sdkVersion:'1.0.99999999999999999999',apiVersion:'v1')] as $v){
            try{$stage->checkCompatibility(new UpgradeGraphExport('version-audit',$this->graph(),$v));self::fail('Overflow accepted');}
            catch(\ExecKernel\Exception\VersionCompatibilityException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
        }
    }

    public function testPluginVersionBoundaryRemainsStrict():void {
        foreach(["1.0.0\n",'1.0.999999999999999999999'] as $v){
            try{new PluginRegistry(engineVersion:$v);self::fail('Invalid plugin engine version');}
            catch(InvalidArgumentException){self::assertTrue(true);}
        }
    }

    public function testLooseWarningsAndStrictRejectionAgreeAtMinorBoundary():void {
        $loose=new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        $versions=new VersionSet('1.0.0','1.0.0','2.3','1.0');
        $export=new UpgradeGraphExport('version-audit',$this->graph(['dsl_version'=>'2.3']),$versions);
        $loose->checkCompatibility($export);
        self::assertCount(1,$loose->warnings());
        (new ArrayGraphLoader($export->graphSnapshot))->load('version-audit');
        $strict=new CompatibilityCheckStage(CompatibilityMode::STRICT);
        try{$strict->checkCompatibility($export);self::fail('Warning allowed in strict pipeline');}
        catch(\ExecKernel\Exception\VersionCompatibilityException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
        try{(new ArrayGraphLoader($export->graphSnapshot,compatibilityMode:CompatibilityMode::STRICT))->load('version-audit');self::fail('Warning allowed in strict loader');}
        catch(ExecKernelException $e){self::assertStringStartsWith('EK-',$e->ekCode);}
        $loose->checkCompatibility(new UpgradeGraphExport('version-audit',$this->graph(),new VersionSet('1.0.0','1.0.0','1.0','1.0')));
        self::assertSame([],$loose->warnings());
        $bad=new UpgradeGraphExport('version-audit',$this->graph(['dsl_version'=>'2.4']),new VersionSet('1.0.0','1.0.0','2.4','1.0'));
        try{$loose->checkCompatibility($bad);self::fail('Minor constraint bypassed');}
        catch(\ExecKernel\Exception\VersionCompatibilityException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
    }

    public function testMiddlewareAndPipelineRejectMalformedOptionalVersionDeclarations():void{
        $validator=new \ExecKernel\Application\Api\Middleware\SdkApiCompatibilityValidator();
        foreach([['sdk_version'=>'1.0.999999999999999999999'],['api_version'=>'v01'],['api_version'=>'v999999999999999999999'],['sdk_version'=>"1.0.0\n"]] as $payload){
            try{$validator->validate(new \ExecKernel\Application\Api\Middleware\HttpRequest('POST','/execkernel/session/start'),$payload);self::fail('Malformed declaration accepted');}
            catch(ExecKernelException $e){self::assertSame('EK-INPUT-400',$e->ekCode);}
        }
        $stage=new CompatibilityCheckStage(CompatibilityMode::LOOSE);
        foreach([new VersionSet('1.0.0','1.0.0','1.0','1.0',sdkVersion:'1.0.999999999999999999999'),
            new VersionSet('1.0.0','1.0.0','1.0','1.0',apiVersion:'v01'),
            new VersionSet('1.0.0','1.0.0',editorVersion:'1.0.999999999999999999999')] as $versions){
            try{$stage->checkCompatibility(new UpgradeGraphExport('version-audit',$this->graph(),$versions));self::fail('Malformed optional declaration accepted');}
            catch(\ExecKernel\Exception\VersionCompatibilityException $e){self::assertSame('EK-GRAPH-060',$e->ekCode);}
        }
        $validator->validate(new \ExecKernel\Application\Api\Middleware\HttpRequest('POST','/execkernel/session/start'),
            ['sdk_version'=>'1.0.0','api_version'=>' V1 ']);
        self::assertTrue(true);
    }

    public function testNumericVersionBoundaryDoesNotConflatePackageAndModelVersions():void{
        $max=(string)PHP_INT_MAX;
        $sdk=new SdkApiCompatibilityMatrix(new CompatibilityMatrixLoader());
        self::assertSame(PHP_INT_MAX,$sdk->parseSdkMajor($max.'.0.0'));
        self::assertSame('v'.$max,$sdk->normalizeApiVersion('v'.$max));
        self::assertSame(0,$sdk->parseSdkMajor('0.1.0'));
        self::assertSame([],$sdk->supportedApiVersionsForSdkMajor(0));
        self::assertSame(['v1'],$sdk->supportedApiVersionsForSdkMajor(1));
        $release=json_decode(file_get_contents(dirname(__DIR__,2).'/release/versions.json'),true,512,JSON_THROW_ON_ERROR);
        self::assertSame($release['javascript_sdk'],json_decode(file_get_contents(dirname(__DIR__,2).'/Application/sdk/js/package.json'),true,512,JSON_THROW_ON_ERROR)['version']);
    }

}
