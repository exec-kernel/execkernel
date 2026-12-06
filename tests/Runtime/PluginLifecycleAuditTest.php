<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;
use ExecKernel\Domain\Engine\TerminalOutputRegistry;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\FlowDsl\FlowDslExporter;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\DslGraphLoader;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\Loader\PluginLoaderFactory;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListenerFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginLifecycleAuditTest extends TestCase
{
    private static function manifest(array $provides=[],array $extra=[]): array
    {
        return array_replace(['name'=>'plugin-audit','version'=>'1.0.0',
            'requires'=>['execkernel'=>'>=1.0.0 <=1.9.0'],'provides'=>$provides],$extra);
    }

    private static function reject(callable $call,string $type): Throwable
    {
        try { $call(); } catch (Throwable $e) { self::assertInstanceOf($type,$e,$e::class.": ".$e->getMessage());return $e; }
        self::fail('Expected rejection: '.$type);
    }

    private static function payload(array $conditions=[]): array
    {
        return [
            'graph_code'=>'plugin-audit','root_node_id'=>0,'graph_version'=>'1.0.0',
            'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>-2,'is_terminal'=>true]],
            'edges'=>[['id'=>-10,'from'=>0,'to'=>-2]],
            'metadata'=>[['id'=>1,'node_id'=>0,'lang'=>'es','title'=>'Inicio'],['id'=>2,'node_id'=>-2,'lang'=>'es','title'=>'Fin']],
            'labels'=>[['edge_id'=>-10,'lang'=>'es','text'=>'Continuar']],
            'outputs'=>[['node_id'=>-2,'type'=>'content','content'=>'Fin']],
            'conditions'=>array_map(fn($c)=>['edge_id'=>-10]+$c,$conditions),
            'webhooks'=>[['url'=>'https://example.test/plugin','events'=>['execkernel.node.enter']]],
        ];
    }

    private static function graph(array $conditions=[],?PluginRegistry $registry=null,bool $strict=false): Graph
    {
        return (new ArrayGraphLoader(self::payload($conditions)+['strict_validation'=>$strict],pluginRegistry:$registry))->load('plugin-audit');
    }

    private static function runtime(?PluginRegistry $registry=null,?FlowEventsDispatcher $dispatcher=null): array
    {
        $d=$dispatcher ?? new FlowEventsDispatcher();
        $clock=FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator=new ConditionEvaluator([],$d,$clock);
        $nav=new Navigator($evaluator,new CycleBreaker($d),$d);
        return [new ExecKernel($nav,new PayloadBuilder(),$d,pluginRegistry:$registry,timeProvider:$clock),$d,$evaluator];
    }

    public static function phases(): iterable
    {
        yield ['register'];
        yield ['boot'];
        yield ['boot-mutation'];
        yield ['consume'];
        yield ['nested'];
    }

    #[DataProvider('phases')]
    public function testFailedRegistrationRestoresCapabilitiesFactoriesWarningsAndManifest(string $phase): void
    {
        $r=new PluginRegistry(engineVersion:'1.0.0',compatibilityMode:CompatibilityMode::LOOSE);
        $r->addListener(LifecycleAuditListener::class);
        $plugin=new LifecycleAuditPlugin(
            function(PluginRegistry $r)use($phase){
                $r->addRule(LifecycleAuditRule::class,fn()=>new LifecycleAuditRule('bad-type'));
                $r->addTerminalOutputType('custom-audit',fn(array $p)=>false);
                if ($phase==='register') { throw new RuntimeException('register failed'); }
                if ($phase==='consume') { $r->ruleTypes(); }
                if ($phase==='nested') { $r->registerPlugin(new LifecycleAuditPlugin(fn()=>null),self::manifest([],['name'=>'nested'])); }
            },
            function()use($phase,$r){
                if ($phase==='boot') { throw new RuntimeException('boot failed'); }
                if ($phase==='boot-mutation') { $r->addOutputHook(LifecycleAuditHook::class); }
            },
        );
        self::reject(fn()=> $r->registerPlugin($plugin,self::manifest([
            'rules'=>[LifecycleAuditRule::class],'terminal_outputs'=>['custom-audit'],
        ],['requires'=>['execkernel'=>'>=2.0.0']])), $phase==='register'||$phase==='boot' ? RuntimeException::class:LogicException::class);
        self::assertSame([],$r->manifests());
        self::assertSame([],$r->rules());
        self::assertSame([],$r->warnings());
        self::assertSame([],$r->outputHooks());
        self::assertSame([LifecycleAuditListener::class],$r->listeners());
        self::assertFalse($r->isSealed());
        $good=new LifecycleAuditPlugin(function(PluginRegistry $r){
            $r->addRule(LifecycleAuditRule::class,fn()=>new LifecycleAuditRule('audit-rule'));
            $r->addTerminalOutputType('custom-audit',fn(array $p)=>isset($p['content']));
        });
        $r->registerPlugin($good,self::manifest(['rules'=>[LifecycleAuditRule::class],'terminal_outputs'=>['custom-audit']]));
        self::assertSame(['audit-rule'],$r->ruleTypes());
        self::assertTrue($r->terminalOutputRegistry()->validate(['type'=>'custom-audit','content'=>'ok']));
        self::assertSame(1,$good->boots);
        self::assertArrayHasKey('plugin-audit',$r->manifests());
    }

    public static function badManifests(): iterable
    {
        yield 'unknown token'=>[['requires'=>['execkernel'=>'>=1.0.0 nonsense']]];
        yield 'unsupported operator'=>[['requires'=>['execkernel'=>'>=1.0.0 <2.0.0']]];
        yield 'duplicate lower'=>[['requires'=>['execkernel'=>'>=1.0.0 >=0.0.0']]];
        yield 'range inverted'=>[['requires'=>['execkernel'=>'>=2.0.0 <=1.0.0']]];
        yield 'conflicting explicit range'=>[['engine_min_version'=>'2.0.0']];
        yield 'unsupported dependency'=>[['requires'=>['execkernel'=>'>=1.0.0','other'=>'1.0.0']]];
        yield 'invalid plugin semver'=>[['version'=>'latest']];
        yield 'overflow semver'=>[['version'=>'99999999999999999999999999.0.0']];
        yield 'leading zero semver'=>[['version'=>'01.0.0']];
        yield 'unknown capability'=>[['provides'=>['typo'=>[]]]];
        yield 'nonstring capability'=>[['provides'=>['rules'=>[false]]]];
        yield 'map capability'=>[['provides'=>['rules'=>['alias'=>LifecycleAuditRule::class]]]];
        yield 'duplicate capability'=>[['provides'=>['rules'=>[LifecycleAuditRule::class,LifecycleAuditRule::class]]]];
    }

    #[DataProvider('badManifests')]
    public function testManifestDoesNotSilentlyDropMalformedRequirements(array $extra): void
    {
        $r=new PluginRegistry();
        $plugin=new LifecycleAuditPlugin(fn()=>null);
        self::reject(fn()=> $r->registerPlugin($plugin,self::manifest([], $extra)),InvalidArgumentException::class);
        self::assertSame(0,$plugin->registers);
        self::assertSame([],$r->manifests());
    }

    public function testManifestFileRejectsDuplicateKeysAndMissingDeclaredCapability(): void
    {
        $r=new PluginRegistry();
        $plugin=new LifecycleAuditPlugin(fn()=>null);
        $path=tempnam(sys_get_temp_dir(),'plugin-audit-');
        try {
            file_put_contents($path,'{"name":"a","name":"b","version":"1.0.0","requires":{"execkernel":">=1.0.0"},"provides":{}}');
            self::reject(fn()=> $r->registerPluginFromManifest($path,$plugin),InvalidArgumentException::class);
            self::assertSame(0,$plugin->registers);
        } finally { unlink($path); }
        self::reject(fn()=> $r->registerPlugin($plugin,self::manifest(['rules'=>[LifecycleAuditRule::class]])),InvalidArgumentException::class);
        self::assertSame(0,$plugin->boots);
        self::assertSame([],$r->manifests());
    }

    public function testRegistryIsSealedAtConsumptionAndDoesNotOverwriteDefinitions(): void
    {
        $r=new PluginRegistry();
        $plugin=new LifecycleAuditPlugin(fn(PluginRegistry $r)=>$r->addRule(LifecycleAuditRule::class));
        $r->registerPlugin($plugin,self::manifest(['rules'=>[LifecycleAuditRule::class]]));
        self::reject(fn()=> $r->registerPlugin($plugin,self::manifest(['rules'=>[LifecycleAuditRule::class]],['name'=>'another'])),InvalidArgumentException::class);
        self::reject(fn()=> $r->registerPlugin(new LifecycleAuditPlugin(fn()=>null),self::manifest()),InvalidArgumentException::class);
        self::reject(fn()=> $r->addRule(LifecycleAuditRule::class,fn()=>new LifecycleAuditRule('replacement')),InvalidArgumentException::class);
        self::assertSame(1,$plugin->boots);
        self::runtime($r);
        self::assertTrue($r->isSealed());
        self::reject(fn()=> $r->addListener(LifecycleAuditListener::class),LogicException::class);
        self::reject(fn()=> $r->registerPlugin(new LifecycleAuditPlugin(fn()=>null),self::manifest([],['name'=>'new'])),LogicException::class);
        self::assertSame(['audit-rule'],$r->ruleTypes());
    }

    public function testRuleAndHookFactoriesHaveEngineScopeAndListenersHaveDispatcherScope(): void
    {
        $r=new PluginRegistry();
        $instances=[];$hooks=[];$listeners=[];
        $r->addRule(LifecycleAuditRule::class,function()use(&$instances){return $instances[]=new LifecycleAuditRule();});
        $r->addOutputHook(LifecycleAuditHook::class,function()use(&$hooks){return $hooks[]=new LifecycleAuditHook();});
        $r->addListener(LifecycleAuditListener::class,function()use(&$listeners){return $listeners[]=new LifecycleAuditListener();});
        [$a,$d,$evaluator]=self::runtime($r);
        $b=(new ExecKernelFactory())->build(pluginRegistry:$r,timeProvider:FixedTimeProvider::fromTimestamp(1700000000));
        $r->attachListeners($d);
        $r->applyRules($evaluator);
        $g=self::graph([['rule'=>'audit-rule','params'=>[]]]);
        $sa=$a->start($g,'es',sessionId:'a');
        $sb=$b->start($g,'es',sessionId:'b');
        self::assertCount(2,$instances);self::assertCount(2,$hooks);self::assertCount(2,$listeners);
        self::assertSame([0,0],array_map(fn($rule)=>$rule->calls,$instances));
        self::assertSame('pending',$sa->payload['edges'][0]['availability']);
        self::assertSame('pending',$sb->payload['edges'][0]['availability']);
        self::assertSame(1,$sa->payload['hook_count']);
        self::assertSame(1,$sb->payload['hook_count']);
        $end=$a->choose($g,$sa->state,-10,'es',sessionId:'a');
        self::assertSame(-2,$end->state->currentNodeId);
        self::assertSame(2,$end->payload['hook_count']);
        self::assertSame([1,0],array_map(fn($rule)=>$rule->calls,$instances));
        self::assertSame([['a'],['b']],array_map(fn($l)=>$l->sessions,$listeners));
    }

    public function testFailedSubscriptionRollsBackRulesAndCallbacksThenCanRetry(): void
    {
        $r=new PluginRegistry();$fail=true;
        $r->addRule(LifecycleAuditRule::class);
        $r->addListener(LifecycleAuditListener::class);
        $r->addListener(LifecycleFailingListener::class,function()use(&$fail){return new LifecycleFailingListener($fail);});
        [$engine,$d,$evaluator]=self::runtime();
        $preexisting=0;$d->on('audit-probe',function()use(&$preexisting){++$preexisting;});
        self::reject(fn()=> $r->initializeRuntime($evaluator,$d),RuntimeException::class);
        $d->dispatch('audit-probe');
        self::assertSame(1,$preexisting);
        self::assertSame(0,LifecycleFailingListener::$calls);
        $g=self::graph([['rule'=>'audit-rule','params'=>[]]]);
        self::assertFalse($engine->start($g,'es')->payload['edges'][0]['enabled']);
        $fail=false;
        $r->initializeRuntime($evaluator,$d);
        $r->initializeRuntime($evaluator,$d);
        $d->dispatch('audit-probe');
        self::assertSame(2,$preexisting);
        self::assertSame(1,LifecycleFailingListener::$calls);
        self::assertSame('pending',$engine->start($g,'es')->payload['edges'][0]['availability']);
    }

    public function testFactoryFailureAndRuleCollisionDoNotLeavePartialEvaluatorRegistration(): void
    {
        [$engine,$d,$eval]=self::runtime();
        $r=new PluginRegistry();
        $r->addRule(LifecycleAuditRule::class);
        $r->addRule(LifecycleOtherRule::class,fn()=>new LifecycleAuditRule());
        self::reject(fn()=> $r->applyRules($eval),InvalidArgumentException::class);
        $g=self::graph([['rule'=>'audit-rule','params'=>[]]]);
        self::assertFalse($engine->start($g,'es')->payload['edges'][0]['enabled']);
        $r=new PluginRegistry();
        $r->addRule(LifecycleAuditRule::class);
        $r->addRule(LifecycleOtherRule::class,fn()=>new LifecycleOtherRule('audit-rule'));
        self::reject(fn()=> $r->applyRules($eval),InvalidArgumentException::class);
        self::assertFalse($engine->start($g,'es')->payload['edges'][0]['enabled']);
        $r=new PluginRegistry();
        $r->addRule(LifecycleAuditRule::class,fn()=>new LifecycleAuditRule('context_value'));
        self::reject(fn()=> $r->applyRules($eval),InvalidArgumentException::class);
        self::assertFalse($engine->start($g,'es')->payload['edges'][0]['enabled']);
    }

    public function testRecursiveFactoryAndFactorySignatureAreRejected(): void
    {
        $r=new PluginRegistry();
        self::reject(fn()=> $r->addLoader(LifecycleAuditLoader::class),InvalidArgumentException::class);
        self::reject(fn()=> $r->addLoader(LifecycleAuditLoader::class,fn($a,$b)=>new LifecycleAuditLoader(self::graph())),InvalidArgumentException::class);
        $r->addLoader(LifecycleAuditLoader::class,fn(PluginRegistry $r)=>$r->instantiateLoader(LifecycleAuditLoader::class));
        self::reject(fn()=> $r->instantiateLoader(LifecycleAuditLoader::class),LogicException::class);
    }

    public function testLoaderPortAndAliasesDoNotPermitUnregisteredFactories(): void
    {
        $r=new PluginRegistry();$g=self::graph();
        $r->addLoader(LifecycleAuditLoader::class,fn()=>new LifecycleAuditLoader($g));
        $factory=new PluginLoaderFactory($r,['audit'=>LifecycleAuditLoader::class]);
        self::reject(fn()=> $factory->registerAlias('audit',LifecycleAuditLoader::class),InvalidArgumentException::class);
        self::assertSame($g,$factory->create('audit')->load('plugin-audit'));
        self::assertNotSame($factory->create('audit'),$factory->create('audit'));
        self::reject(fn()=> $r->instantiateLoader(ArrayGraphLoader::class),InvalidArgumentException::class);
        self::assertTrue($r->isSealed());
        self::assertSame('ExecKernel\\Domain\\Graph\\GraphLoaderInterface',GraphLoaderInterface::class);
    }

    public function testRegisteredRuleTypesAreRecognizedByStrictLoaderWithoutEvaluatingThem(): void
    {
        $r=new PluginRegistry();$rules=[];$checks=0;
        $r->addRule(LifecycleAuditRule::class,function()use(&$rules){return $rules[]=new LifecycleAuditRule();});
        $r->addValidator(LifecycleAuditValidator::class,function()use(&$checks){return new LifecycleAuditValidator(function()use(&$checks){++$checks;});});
        $p=self::payload([['rule'=>'audit-rule','params'=>[]]])+['strict_validation'=>true];
        $g=(new ArrayGraphLoader($p,pluginRegistry:$r))->load('plugin-audit');
        self::assertEquals($g,(new JsonGraphLoader(pluginRegistry:$r))->load(json_encode($p,JSON_THROW_ON_ERROR)));
        $dsl=(new FlowDslExporter())->export($g);
        self::assertEquals($g,(new DslGraphLoader(pluginRegistry:$r))->load($dsl));
        $path=tempnam(sys_get_temp_dir(),'plugin-graph-');$jsonPath=$path.'.json';rename($path,$jsonPath);
        try {
            file_put_contents($jsonPath,json_encode($p,JSON_THROW_ON_ERROR));
            self::assertEquals($g,(new LocalGraphLoader(pluginRegistry:$r))->load($jsonPath));
        } finally { unlink($jsonPath); }
        self::assertSame(4,$checks);
        self::assertSame(0,array_sum(array_map(fn($rule)=>$rule->calls,$rules)));
        self::reject(fn()=> (new ArrayGraphLoader($p))->load('plugin-audit'),ExecKernelException::class);
        $engine=(new ExecKernelFactory())->build(pluginRegistry:$r);
        $start=$engine->start($g,'es');
        self::assertSame('pending',$start->payload['edges'][0]['availability']);
        self::assertSame(-2,$engine->choose($g,$start->state,-10,'es')->state->currentNodeId);
        self::assertSame(1,array_sum(array_map(fn($rule)=>$rule->calls,$rules)));
    }

    public function testOutputTypeRegistryCannotReplaceBuiltinsOrLeakMutableRegistration(): void
    {
        $outputs=new TerminalOutputRegistry();
        self::reject(fn()=> $outputs->addType('redirect',fn()=>true),InvalidArgumentException::class);
        $r=new PluginRegistry($outputs);
        $outputs->addType('outside',fn()=>true);
        $r->addTerminalOutputType('custom-audit',fn(array $p)=>is_string($p['content'] ?? null));
        self::reject(fn()=> $r->addTerminalOutputType('content',fn()=>true),InvalidArgumentException::class);
        $copy=$r->terminalOutputRegistry();
        $copy->addType('outside-copy',fn()=>true);
        self::assertFalse($r->terminalOutputRegistry()->hasType('outside'));
        self::assertFalse($r->terminalOutputRegistry()->hasType('outside-copy'));
        self::assertFalse($r->terminalOutputRegistry()->validate(['type'=>'redirect']));
        self::assertTrue($r->terminalOutputRegistry()->validate(['type'=>'custom-audit','content'=>'x']));
    }

    public function testOutputDiagnosticsDistinguishUnknownTypeAndRejectedPayload(): void
    {
        $registry = new PluginRegistry();
        $calls = 0;
        $registry->addTerminalOutputType('custom-audit', static function (array $output) use (&$calls): bool {
            ++$calls;
            return ($output['content'] ?? null) === 'Información válida';
        });
        $payload = self::payload();
        $payload['outputs'] = [['node_id' => -2, 'type' => 'unknown-audit', 'content' => 'Contenido privado']];
        $error = self::reject(
            fn () => (new ArrayGraphLoader($payload, pluginRegistry: $registry))->load('plugin-audit'),
            \ExecKernel\Exception\InvalidGraphStructureException::class,
        );
        self::assertSame('EK-SEC-LOD-001', $error->ekCode);
        self::assertSame('Unknown output type.', $error->getMessage());
        self::assertSame(['node_id' => -2, 'output_type' => 'unknown-audit', 'validation_ek_code' => 'EK-OUTPUT-002'], $error->context);
        self::assertSame(0, $calls);

        $payload['outputs'][0]['type'] = 'custom-audit';
        $error = self::reject(
            fn () => (new ArrayGraphLoader($payload, pluginRegistry: $registry))->load('plugin-audit'),
            \ExecKernel\Exception\InvalidGraphStructureException::class,
        );
        self::assertSame('EK-SEC-LOD-001', $error->ekCode);
        self::assertSame('Output rejected by its type validator.', $error->getMessage());
        self::assertSame(['node_id' => -2, 'output_type' => 'custom-audit', 'validation_ek_code' => 'EK-OUTPUT-002'], $error->context);
        self::assertSame(1, $calls);

        $payload['outputs'][0]['content'] = 'Información válida';
        $graph = (new ArrayGraphLoader($payload, pluginRegistry: $registry))->load('plugin-audit');
        $engine = (new ExecKernelFactory())->build(pluginRegistry: $registry);
        $start = $engine->start($graph, 'es');
        self::assertSame('Inicio', $start->payload['title']);
        $terminal = $engine->choose($graph, $start->state, -10, 'es');
        self::assertSame('Fin', $terminal->payload['title']);
        self::assertSame('Información válida', $terminal->payload['outputs'][0]['content']);
    }

    public static function invalidHooks(): iterable
    {
        yield ['missing-url'];
        yield ['object'];
        yield ['unknown-type'];
        yield ['custom-rejected'];
        yield ['output-map'];
    }

    #[DataProvider('invalidHooks')]
    public function testInvalidHookPayloadCannotPublishSuccessOrChangeState(string $kind): void
    {
        $r=new PluginRegistry();
        $r->addTerminalOutputType('custom-audit', static fn(array $output): bool => false);
        $r->addOutputHook(LifecycleBadHook::class,fn()=>new LifecycleBadHook($kind));
        [$engine,$d]=self::runtime($r);
        $g=self::graph();
        $s=$engine->start($g,'es',sessionId:'s')->state;
        $before=$s->toArray();
        $d->startCapture();
        $error = self::reject(fn()=> $engine->choose($g,$s,-10,'es',sessionId:'s'),ExecKernelException::class);
        if ($kind === 'unknown-type' || $kind === 'custom-rejected') {
            self::assertSame('EK-OUTPUT-002', $error->ekCode);
            self::assertSame(
                $kind === 'unknown-type' ? 'Output hook returned an unknown output type.' : 'Output hook payload rejected by its type validator.',
                $error->getMessage(),
            );
            self::assertSame(['node_id' => -2, 'output_type' => $kind === 'unknown-type' ? 'unknown' : 'custom-audit'], $error->context);
        }
        $rows=$d->stopCapture();
        self::assertNotContains('engine.transitioned',array_column($rows,'event'));
        self::assertNotContains('terminal.reached',array_column($rows,'event'));
        self::assertSame($before,$s->toArray());
    }

    public function testWebhookIntegrationClaimIsUniquePerGraphRevisionAndDispatcher(): void
    {
        $r=new PluginRegistry();$r->addWebhookDispatcher(LifecycleWebhookSink::class);
        [$engine,$d]=self::runtime($r);$g=self::graph();
        LifecycleWebhookSink::$calls=[];
        $factory=new WebhookRuntimeListenerFactory();
        $l=$factory->attachToEngine($engine,$g,$r);
        self::assertNotNull($l);
        $engine->attachRuntimeListener($l);
        self::reject(fn()=> $factory->attachToEngine($engine,$g,$r),InvalidArgumentException::class);
        self::reject(fn()=> (new WebhookRuntimeListener($g,new LifecycleWebhookSink()))->subscribe($d),InvalidArgumentException::class);
        $engine->start($g,'es',sessionId:'a');
        self::assertCount(1,LifecycleWebhookSink::$calls);
        [$other]=self::runtime($r);
        $factory->attachToEngine($other,$g,$r);
        $other->start($g,'es',sessionId:'b');
        self::assertCount(2,LifecycleWebhookSink::$calls);
    }
}

final class LifecycleAuditPlugin implements PluginInterface
{
    public int $registers=0;
    public int $boots=0;
    public function __construct(private Closure $register,private ?Closure $boot=null) {}
    public function register(PluginRegistry $registry):void { ++$this->registers;($this->register)($registry); }
    public function boot():void { ++$this->boots;if ($this->boot!==null) { ($this->boot)(); } }
}
class LifecycleAuditRule implements RuleInterface
{
    public int $calls=0;
    public function __construct(private string $type='audit-rule') {}
    public function getType():string { return $this->type; }
    public function evaluate(array $params,Edge $edge,SessionState $state,?DateTimeImmutable $now=null):ConditionEvaluationResult
    { ++$this->calls;return ConditionEvaluationResult::allowed(); }
}
final class LifecycleOtherRule extends LifecycleAuditRule {}
final class LifecycleAuditListener implements RuntimeEventListenerInterface
{
    public array $sessions=[];
    public function subscribe(FlowEventsDispatcher $d):void
    { $d->on('runtime.session_started',function(array $p){$this->sessions[]=$p['session_id'];}); }
}
final class LifecycleFailingListener implements RuntimeEventListenerInterface
{
    public static int $calls=0;
    public function __construct(private bool $fail) {}
    public function subscribe(FlowEventsDispatcher $d):void
    {
        $d->on('audit-probe',static function(){++self::$calls;});
        if ($this->fail) { throw new RuntimeException('subscribe failed'); }
    }
}
final class LifecycleAuditHook implements PayloadOutputHookInterface
{
    private int $count=0;
    public function apply(Graph $g,SessionState $s,string $lang,array $p):array { $p['hook_count']=++$this->count;return $p; }
}
final class LifecycleBadHook implements PayloadOutputHookInterface
{
    public function __construct(private string $kind) {}
    public function apply(Graph $g,SessionState $s,string $lang,array $p):array
    {
        if ($s->currentNodeId===-2) {
            $p['outputs']=match($this->kind) {
                'missing-url'=>[['type'=>'redirect']],
                'object'=>[['type'=>'content','content'=>'x','extra'=>new stdClass()]],
                'unknown-type'=>[['type'=>'unknown']],
                'custom-rejected'=>[['type'=>'custom-audit','content'=>'Contenido privado']],
                'output-map'=>['bad'=>['type'=>'content','content'=>'x']],
            };
        }
        return $p;
    }
}
final class LifecycleAuditLoader implements GraphLoaderInterface
{
    public function __construct(private Graph $graph) {}
    public function load(string|int $graphCode):Graph {return $this->graph;}
}
final class LifecycleAuditValidator implements GraphValidatorInterface
{
    public function __construct(private Closure $check) {}
    public function validate(array $graphDefinition):void { ($this->check)(); }
}
final class LifecycleWebhookSink implements WebhookDispatcherInterface
{
    public static array $calls=[];
    public function dispatch(array $webhookConfig,array $payload):void { self::$calls[]=$payload; }
}
