<?php

declare(strict_types=1);

namespace ExecKernel\Domain\Engine;

use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Domain\Graph\GraphLoaderInterface;

final class PluginRegistry
{
    private const PLUGIN_VERSION_WARNING_CODE = 'EK-WARN-033';

    /** @var list<class-string<RuleInterface>> */
    private array $rules = [];

    /** @var list<class-string<GraphValidatorInterface>> */
    private array $validators = [];

    /** @var list<class-string<RuntimeEventListenerInterface>> */
    private array $listeners = [];

    /** @var list<class-string<GraphLoaderInterface>> */
    private array $loaders = [];

    /** @var list<class-string<PayloadOutputHookInterface>> */
    private array $outputHooks = [];

    /** @var list<class-string<WebhookDispatcherInterface>> */
    private array $webhookDispatchers = [];

    /** @var array<string, array<string, mixed>> */
    private array $manifests = [];

    /** @var list<PluginInterface> */
    private array $plugins = [];

    /** @var array<class-string, callable> */
    private array $factories = [];

    /** @var list<class-string<RuntimeEventListenerInterface>> */
    private \WeakMap $attachedListeners;
    private \WeakMap $appliedRules;
    private bool $sealed=false;
    private bool $booting=false;
    private array $constructing=[];
    private ?array $ruleTypes=null;

    /** @var array<string, mixed>|null */
    private ?array $activeManifest = null;

    private TerminalOutputRegistry $terminalOutputRegistry;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $warnings = [];

    public function __construct(
        ?TerminalOutputRegistry $terminalOutputRegistry = null,
        private readonly string $engineVersion = '1.0.0',
        private readonly CompatibilityMode $compatibilityMode = CompatibilityMode::LOOSE,
    ) {
        $this->terminalOutputRegistry = $terminalOutputRegistry === null ? TerminalOutputRegistry::default() : clone $terminalOutputRegistry;
        $this->attachedListeners=new \WeakMap();
        $this->appliedRules=new \WeakMap();
        if ($this->parseSemver($engineVersion)===null) {
            throw new \InvalidArgumentException('Invalid plugin engine version.');
        }
    }

    public function registerPluginFromManifest(string $manifestPath, PluginInterface $plugin): void
    {
        $manifest = $this->loadManifest($manifestPath);
        $this->registerPlugin($plugin, $manifest);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    public function registerPlugin(PluginInterface $plugin, array $manifest): void
    {
        $this->assertMutable();
        if ($this->activeManifest!==null) {
            throw new \LogicException('Nested plugin registration is not supported.');
        }
        $manifest=$this->normalizeManifest($manifest);
        $name=$manifest['name'];
        if (isset($this->manifests[$name]) || in_array($plugin,$this->plugins,true)) {
            throw new \InvalidArgumentException('Plugin name or instance already registered.');
        }
        $before=$this->capabilities();
        $factories=$this->factories;
        $terminal=clone $this->terminalOutputRegistry;
        $warnings=$this->warnings;
        $this->activeManifest=$manifest;
        try {
            $this->assertEngineCompatibility($manifest);
            $plugin->register($this);
            foreach ($this->capabilities() as $section=>$entries) {
                $added=array_values(array_diff($entries,$before[$section]));
                $declared=$manifest['provides'][$section];
                sort($added,SORT_STRING);
                sort($declared,SORT_STRING);
                if ($added!==$declared) {
                    throw new \InvalidArgumentException('Plugin capabilities do not match manifest: '.$section);
                }
            }
            $this->booting=true;
            $plugin->boot();
            $this->plugins[]=$plugin;
            $this->manifests[$name]=$manifest;
        } catch (\Throwable $failure) {
            $this->rules=$before['rules'];
            $this->validators=$before['validators'];
            $this->listeners=$before['listeners'];
            $this->loaders=$before['loaders'];
            $this->outputHooks=$before['outputs'];
            $this->webhookDispatchers=$before['webhooks'];
            $this->terminalOutputRegistry=$terminal;
            $this->factories=$factories;
            $this->warnings=$warnings;
            throw $failure;
        } finally {
            $this->activeManifest=null;
            $this->booting=false;
        }
    }

    private function capabilities(): array
    {
        return ['rules'=>$this->rules,'validators'=>$this->validators,'listeners'=>$this->listeners,
            'loaders'=>$this->loaders,'outputs'=>$this->outputHooks,'webhooks'=>$this->webhookDispatchers,
            'terminal_outputs'=>$this->terminalOutputRegistry->types()];
    }

    private function assertMutable(): void
    {
        if ($this->sealed || $this->booting || $this->constructing!==[]) {
            throw new \LogicException('Plugin registry is no longer mutable.');
        }
    }

    public function seal(): void
    {
        if ($this->activeManifest!==null) {
            throw new \LogicException('Cannot consume an incomplete plugin registry.');
        }
        $this->sealed=true;
    }

    public function isSealed(): bool
    {
        return $this->sealed;
    }

    public function addRule(string $ruleClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('rules', $ruleClass);
        $this->assertClassImplements($ruleClass, RuleInterface::class, 'rule');
        if (in_array($ruleClass,$this->rules,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: rules.');
        }
        $this->registerFactory($ruleClass,$factory);
        $this->rules[]=$ruleClass;
    }

    public function addValidator(string $validatorClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('validators', $validatorClass);
        $this->assertClassImplements($validatorClass, GraphValidatorInterface::class, 'validator');
        if (in_array($validatorClass,$this->validators,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: validators.');
        }
        $this->registerFactory($validatorClass,$factory);
        $this->validators[]=$validatorClass;
    }

    public function addListener(string $listenerClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('listeners', $listenerClass);
        $this->assertClassImplements($listenerClass, RuntimeEventListenerInterface::class, 'listener');
        if (in_array($listenerClass,$this->listeners,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: listeners.');
        }
        $this->registerFactory($listenerClass,$factory);
        $this->listeners[]=$listenerClass;
    }

    public function addLoader(string $loaderClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('loaders', $loaderClass);
        $this->assertClassImplements($loaderClass, GraphLoaderInterface::class, 'loader');
        if (in_array($loaderClass,$this->loaders,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: loaders.');
        }
        $this->registerFactory($loaderClass,$factory);
        $this->loaders[]=$loaderClass;
    }

    public function addOutputHook(string $hookClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('outputs', $hookClass);
        $this->assertClassImplements($hookClass, PayloadOutputHookInterface::class, 'output hook');
        if (in_array($hookClass,$this->outputHooks,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: outputs.');
        }
        $this->registerFactory($hookClass,$factory);
        $this->outputHooks[]=$hookClass;
    }

    public function addWebhookDispatcher(string $dispatcherClass, ?callable $factory = null): void
    {
        $this->assertMutable();
        $this->assertProvided('webhooks', $dispatcherClass);
        $this->assertClassImplements($dispatcherClass, WebhookDispatcherInterface::class, 'webhook dispatcher');
        if (in_array($dispatcherClass,$this->webhookDispatchers,true)) {
            throw new \InvalidArgumentException('Duplicate plugin capability: webhooks.');
        }
        $this->registerFactory($dispatcherClass,$factory);
        $this->webhookDispatchers[]=$dispatcherClass;
    }

    public function addTerminalOutputType(string $type, callable $validator): void
    {
        $this->assertMutable();
        $this->assertProvided('terminal_outputs',$type);
        $this->terminalOutputRegistry->addType($type,$validator);
    }

    public function terminalOutputRegistry(): TerminalOutputRegistry
    {
        $this->seal();
        return clone $this->terminalOutputRegistry;
    }

    public function attachListeners(FlowEventsDispatcher $dispatcher): void
    {
        $this->seal();
        if (isset($this->attachedListeners[$dispatcher])) {
            return;
        }
        $listeners=array_map(fn(string $class)=>$this->instantiateListener($class),$this->listeners);
        $dispatcher->registerSubscriptions(function () use ($dispatcher,$listeners): void {
            foreach ($listeners as $listener) {
                $listener->subscribe($dispatcher);
            }
        });
        $this->attachedListeners[$dispatcher]=true;
    }

    private function instantiateRules(): array
    {
        $this->seal();
        $rules=[];
        $types=[];
        foreach ($this->rules as $class) {
            $rule=$this->instantiateRule($class);
            $type=$rule->getType();
            if (trim($type)==='' || trim($type)!==$type || in_array($type,Rules\RuleParameterContract::TYPES,true)
                || in_array($type,$types,true)) {
                throw new \InvalidArgumentException('Duplicate, reserved or invalid plugin rule type.');
            }
            $rules[]=$rule;
            $types[]=$type;
        }
        if ($this->ruleTypes!==null && $types!==$this->ruleTypes) {
            throw new \InvalidArgumentException('Plugin rule factory changed its declared type.');
        }
        $this->ruleTypes=$types;
        return $rules;
    }

    public function ruleTypes(): array
    {
        $this->seal();
        if ($this->ruleTypes===null) {
            $this->instantiateRules();
        }
        return $this->ruleTypes;
    }

    public function applyRules(ConditionEvaluator $evaluator): void
    {
        $this->seal();
        if (isset($this->appliedRules[$evaluator])) {
            return;
        }
        $evaluator->registerRules($this->instantiateRules());
        $this->appliedRules[$evaluator]=true;
    }

    public function initializeRuntime(ConditionEvaluator $evaluator,FlowEventsDispatcher $dispatcher): void
    {
        $already=isset($this->appliedRules[$evaluator]);
        try {
            $evaluator->registerRulesTransaction(function () use ($evaluator,$dispatcher): void {
                $this->applyRules($evaluator);
                $this->attachListeners($dispatcher);
            });
        } catch (\Throwable $failure) {
            if (!$already) {
                unset($this->appliedRules[$evaluator]);
            }
            throw $failure;
        }
    }

    /** @return list<PayloadOutputHookInterface> */
    public function instantiateOutputHooks(): array
    {
        $this->seal();
        return array_map(fn(string $class)=>$this->instantiateOutputHook($class),$this->outputHooks);
    }

    /**
     * @return list<GraphValidatorInterface>
     */
    public function instantiateValidators(): array
    {
        $this->seal();
        $validators = [];

        foreach ($this->validators as $validatorClass) {
            $validators[] = $this->instantiateValidator($validatorClass);
        }

        return $validators;
    }

    /**
     * @return list<WebhookDispatcherInterface>
     */
    public function instantiateWebhookDispatchers(): array
    {
        $this->seal();
        $dispatchers = [];

        foreach ($this->webhookDispatchers as $dispatcherClass) {
            $dispatchers[] = $this->instantiateWebhookDispatcher($dispatcherClass);
        }

        return $dispatchers;
    }

    /**
     * @param class-string<GraphLoaderInterface> $loaderClass
     */
    public function instantiateLoader(string $loaderClass): GraphLoaderInterface
    {
        $this->seal();
        if (!in_array($loaderClass,$this->loaders,true)) {
            throw new \InvalidArgumentException('Loader is not registered.');
        }
        $instance = $this->instantiate($loaderClass, 'loader');

        if (!$instance instanceof GraphLoaderInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es un loader válido.', $loaderClass));
        }

        return $instance;
    }

    /**
     * @return list<class-string<RuleInterface>>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * @return list<class-string<GraphValidatorInterface>>
     */
    public function validators(): array
    {
        return $this->validators;
    }

    /**
     * @return list<class-string<RuntimeEventListenerInterface>>
     */
    public function listeners(): array
    {
        return $this->listeners;
    }

    /**
     * @return list<class-string<GraphLoaderInterface>>
     */
    public function loaders(): array
    {
        return $this->loaders;
    }

    /**
     * @return list<class-string<PayloadOutputHookInterface>>
     */
    public function outputHooks(): array
    {
        return $this->outputHooks;
    }

    /**
     * @return list<class-string<WebhookDispatcherInterface>>
     */
    public function webhookDispatchers(): array
    {
        return $this->webhookDispatchers;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function manifests(): array
    {
        return $this->manifests;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private function normalizeManifest(array $manifest): array
    {
        $manifest=\ExecKernel\Domain\Graph\DeclarativeArray::snapshot($manifest);
        $name = $manifest['name'] ?? null;
        $version = $manifest['version'] ?? null;
        $requires = $manifest['requires'] ?? null;
        $engineMin = $manifest['engine_min_version'] ?? null;
        $engineMax = $manifest['engine_max_version'] ?? null;
        $provides = $manifest['provides'] ?? null;

        if (!is_string($name) || trim($name)==='' || trim($name)!==$name) {
            throw new \InvalidArgumentException('Plugin manifest inválido: falta name.');
        }

        if (!is_string($version) || $this->parseSemver($version)===null) {
            throw new \InvalidArgumentException('Plugin manifest inválido: falta version.');
        }

        if ($engineMin !== null && (!is_string($engineMin) || $engineMin === '')) {
            throw new \InvalidArgumentException('Plugin manifest inválido: engine_min_version inválido.');
        }

        if ($engineMax !== null && (!is_string($engineMax) || $engineMax === '')) {
            throw new \InvalidArgumentException('Plugin manifest inválido: engine_max_version inválido.');
        }

        if ($requires!==null) {
            if (!is_array($requires) || array_diff_key($requires,['execkernel'=>true])!==[]
                || !is_string($requires['execkernel'] ?? null)) {
                throw new \InvalidArgumentException('Unsupported plugin requirements.');
            }
            [$requiredMin,$requiredMax]=$this->parseEngineRequirement($requires['execkernel']);
            if (($engineMin!==null && $requiredMin!==null && $engineMin!==$requiredMin)
                || ($engineMax!==null && $requiredMax!==null && $engineMax!==$requiredMax)) {
                throw new \InvalidArgumentException('Conflicting plugin version requirements.');
            }
            $engineMin??=$requiredMin;
            $engineMax??=$requiredMax;
        }
        if ($engineMin===null && $engineMax===null) {
            throw new \InvalidArgumentException('Plugin engine requirement missing.');
        }

        if ($engineMin !== null && $this->parseSemver($engineMin) === null) {
            throw new \InvalidArgumentException('Plugin manifest inválido: engine_min_version debe ser semver.');
        }

        if ($engineMax !== null && $this->parseSemver($engineMax) === null) {
            throw new \InvalidArgumentException('Plugin manifest inválido: engine_max_version debe ser semver.');
        }

        if ($engineMin !== null && $engineMax !== null && $this->compareSemver($engineMin, $engineMax) === 1) {
            throw new \InvalidArgumentException('Plugin manifest inválido: engine_min_version supera engine_max_version.');
        }

        if (!is_array($provides)) {
            throw new \InvalidArgumentException('Plugin manifest inválido: provides debe ser un objeto.');
        }

        $provides = $this->normalizeProvides($provides);

        $manifest['name'] = $name;
        $manifest['version'] = $version;
        $manifest['requires'] = $requires;
        $manifest['engine_min_version'] = $engineMin;
        $manifest['engine_max_version'] = $engineMax;
        $manifest['provides'] = $provides;

        return $manifest;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function parseEngineRequirement(string $requirement): array
    {
        $requirement = trim($requirement);
        if ($requirement === '') {
            throw new \InvalidArgumentException('Plugin manifest inválido: requires.execkernel vacío.');
        }

        $min=null;
        $max=null;
        foreach (preg_split('/\s+/', $requirement) as $part) {
            if (preg_match('/^(>=|<=)?(\d+\.\d+\.\d+)$/D',$part,$m)!==1
                || $this->parseSemver($m[2])===null) {
                throw new \InvalidArgumentException('Invalid plugin version requirement token.');
            }
            $op=$m[1];
            $v=$m[2];
            if ($op==='>=' || $op==='') {
                if ($min!==null) { throw new \InvalidArgumentException('Duplicate lower bound.'); }
                $min=$v;
            }
            if ($op==='<=' || $op==='') {
                if ($max!==null) { throw new \InvalidArgumentException('Duplicate upper bound.'); }
                $max=$v;
            }
        }

        return [$min, $max];
    }

    /**
     * @param array<string, mixed> $provides
     * @return array<string, list<string>>
     */
    private function normalizeProvides(array $provides): array
    {
        $allowed = ['rules', 'validators', 'listeners', 'loaders', 'outputs', 'webhooks', 'terminal_outputs'];
        if (array_diff(array_keys($provides),$allowed)!==[]) {
            throw new \InvalidArgumentException('Unknown plugin capability section.');
        }
        $normalized = [];

        foreach ($allowed as $key) {
            $entries = array_key_exists($key,$provides) ? $provides[$key] : [];
            if (!is_array($entries) || !array_is_list($entries)) {
                throw new \InvalidArgumentException(sprintf('Plugin manifest inválido: provides.%s debe ser array.', $key));
            }

            foreach ($entries as $entry) {
                if (!is_string($entry) || trim($entry)==='' || trim($entry)!==$entry) {
                    throw new \InvalidArgumentException('Invalid plugin capability name.');
                }
            }
            if (count($entries)!==count(array_unique($entries))) {
                throw new \InvalidArgumentException('Duplicate plugin capability in manifest.');
            }
            $normalized[$key]=$entries;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadManifest(string $manifestPath): array
    {
        if (!is_file($manifestPath)) {
            throw new \InvalidArgumentException('plugin.json no encontrado.');
        }

        $contents = file_get_contents($manifestPath);
        if ($contents === false) {
            throw new \InvalidArgumentException('No se pudo leer plugin.json.');
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('plugin.json inválido: JSON malformado.');
        }

        if (!is_array($decoded) || !str_starts_with(ltrim($contents),'{')) {
            throw new \InvalidArgumentException('plugin.json inválido: estructura no soportada.');
        }
        $this->assertUniqueManifestKeys($contents);

        return $decoded;
    }

    /** Called only after JSON decoding has established valid JSON syntax. */
    private function assertUniqueManifestKeys(string $json): void
    {
        $stack=[];
        $length=strlen($json);
        for ($i=0;$i<$length;++$i) {
            $char=$json[$i];
            if ($char==='{' || $char==='[') {
                $stack[]=$char==='{' ? [] : null;
                continue;
            }
            if ($char==='}' || $char===']') {
                array_pop($stack);
                continue;
            }
            if ($char!=='"') { continue; }
            $start=$i;
            for (++$i;$i<$length;++$i) {
                if ($json[$i]==="\\") { ++$i; continue; }
                if ($json[$i]==='"') { break; }
            }
            $after=$i+1;
            while ($after<$length && ctype_space($json[$after])) { ++$after; }
            $level=count($stack)-1;
            if (($json[$after] ?? null)!==':' || $level<0 || $stack[$level]===null) { continue; }
            $key=json_decode(substr($json,$start,$i-$start+1),true,512,JSON_THROW_ON_ERROR);
            if (isset($stack[$level][$key])) {
                throw new \InvalidArgumentException('Duplicate plugin manifest JSON key.');
            }
            $stack[$level][$key]=true;
        }
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function assertEngineCompatibility(array $manifest): void
    {
        $engineMin = $manifest['engine_min_version'] ?? null;
        $engineMax = $manifest['engine_max_version'] ?? null;

        if ($engineMin === null && $engineMax === null) {
            return;
        }

        $engineSemver = $this->parseSemver($this->engineVersion);
        if ($engineSemver === null) {
            throw new \InvalidArgumentException('Versión del motor inválida para plugins.');
        }

        $outOfRange = false;

        if ($engineMin !== null && $this->compareSemver($this->engineVersion, $engineMin) === -1) {
            $outOfRange = true;
        }

        if ($engineMax !== null && $this->compareSemver($this->engineVersion, $engineMax) === 1) {
            $outOfRange = true;
        }

        if (!$outOfRange) {
            return;
        }

        $name = $manifest['name'] ?? 'plugin';
        $context = [
            'plugin' => $name,
            'engine_version' => $this->engineVersion,
            'engine_min_version' => $engineMin,
            'engine_max_version' => $engineMax,
        ];

        if ($this->compatibilityMode->isStrict()) {
            throw new \InvalidArgumentException(sprintf(
                'El plugin %s no es compatible con la versión del motor.',
                $name,
            ));
        }

        $this->warnings[] = [
            'ek_code' => self::PLUGIN_VERSION_WARNING_CODE,
            'severity' => 'WARNING',
            'message' => 'Plugin fuera de rango de versión soportada.',
            'context' => $context,
            'hint' => 'Revisa engine_min_version / engine_max_version del plugin.',
        ];
    }

    private function compareSemver(string $left, string $right): int
    {
        $leftSemver = $this->parseSemver($left);
        $rightSemver = $this->parseSemver($right);

        if ($leftSemver === null || $rightSemver === null) {
            throw new \InvalidArgumentException('Comparación semver inválida.');
        }

        foreach ([0, 1, 2] as $index) {
            if ($leftSemver[$index] === $rightSemver[$index]) {
                continue;
            }

            return $leftSemver[$index] < $rightSemver[$index] ? -1 : 1;
        }

        return 0;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function parseSemver(string $version): ?array
    {
        return \ExecKernel\Domain\Versioning\VersionNumber::semver($version);
    }

    private function assertProvided(string $section, string $className): void
    {
        if ($this->activeManifest === null) {
            return;
        }

        $provides = $this->activeManifest['provides'][$section] ?? [];
        if (!in_array($className, $provides, true)) {
            throw new \InvalidArgumentException(sprintf(
                'El plugin %s intenta registrar %s no declarado en manifest.',
                $this->activeManifest['name'],
                $className,
            ));
        }
    }

    /**
     * @param class-string $expectedInterface
     */
    private function assertClassImplements(string $className, string $expectedInterface, string $label): void
    {
        if ($className === '' || !class_exists($className)) {
            throw new \InvalidArgumentException(sprintf('Clase de %s inválida: %s.', $label, $className));
        }

        if ((new \ReflectionClass($className))->getName()!==$className) {
            throw new \InvalidArgumentException('Use the canonical component class name.');
        }

        if (!is_subclass_of($className, $expectedInterface)) {
            throw new \InvalidArgumentException(sprintf('La clase %s no implementa %s.', $className, $expectedInterface));
        }
    }

    /**
     * @param class-string<RuleInterface> $ruleClass
     */
    private function instantiateRule(string $ruleClass): RuleInterface
    {
        $instance = $this->instantiate($ruleClass, 'rule');

        if (!$instance instanceof RuleInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es una RuleInterface válida.', $ruleClass));
        }

        return $instance;
    }

    /**
     * @param class-string<GraphValidatorInterface> $validatorClass
     */
    private function instantiateValidator(string $validatorClass): GraphValidatorInterface
    {
        $instance = $this->instantiate($validatorClass, 'validator');

        if (!$instance instanceof GraphValidatorInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es un GraphValidatorInterface válido.', $validatorClass));
        }

        return $instance;
    }

    /**
     * @param class-string<RuntimeEventListenerInterface> $listenerClass
     */
    private function instantiateListener(string $listenerClass): RuntimeEventListenerInterface
    {
        $instance = $this->instantiate($listenerClass, 'listener');

        if (!$instance instanceof RuntimeEventListenerInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es un listener válido.', $listenerClass));
        }

        return $instance;
    }

    /**
     * @param class-string<PayloadOutputHookInterface> $hookClass
     */
    private function instantiateOutputHook(string $hookClass): PayloadOutputHookInterface
    {
        $instance = $this->instantiate($hookClass, 'output hook');

        if (!$instance instanceof PayloadOutputHookInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es un output hook válido.', $hookClass));
        }

        return $instance;
    }

    /**
     * @param class-string<WebhookDispatcherInterface> $dispatcherClass
     */
    private function instantiateWebhookDispatcher(string $dispatcherClass): WebhookDispatcherInterface
    {
        $instance = $this->instantiate($dispatcherClass, 'webhook dispatcher');

        if (!$instance instanceof WebhookDispatcherInterface) {
            throw new \InvalidArgumentException(sprintf('La clase %s no es un webhook dispatcher válido.', $dispatcherClass));
        }

        return $instance;
    }

    private function instantiate(string $className, string $label): object
    {
        if (isset($this->constructing[$className])) {
            throw new \LogicException('Recursive plugin component factory.');
        }
        $this->constructing[$className]=true;
        try {
            $factory=$this->factories[$className] ?? null;
            $instance=$factory!==null
                ? $this->invokeFactory($factory,$className)
                : (new \ReflectionClass($className))->newInstance();
            if (!$instance instanceof $className) {
                throw new \InvalidArgumentException('Factory did not return the declared component: '.$label);
            }
            return $instance;
        } finally {
            unset($this->constructing[$className]);
        }
    }

    private function registerFactory(string $className, ?callable $factory): void
    {
        if (array_key_exists($className,$this->factories)) {
            if ($factory!==null && $this->factories[$className]!==$factory) {
                throw new \InvalidArgumentException('Plugin component factory cannot be replaced.');
            }
            return;
        }
        if ($factory===null) {
            $reflection=new \ReflectionClass($className);
            if (!$reflection->isInstantiable() || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0)>0) {
                throw new \InvalidArgumentException('Plugin component requires an explicit factory.');
            }
        } else {
            $reflection=new \ReflectionFunction(\Closure::fromCallable($factory));
            if ($reflection->getNumberOfRequiredParameters()>1) {
                throw new \InvalidArgumentException('Plugin factory requires at most one argument.');
            }
        }
        $this->factories[$className]=$factory;
    }

    private function invokeFactory(callable $factory, string $className): mixed
    {
        $reflection = new \ReflectionFunction(\Closure::fromCallable($factory));
        $requiredParameters = $reflection->getNumberOfRequiredParameters();

        return match ($requiredParameters) {
            0 => $factory(),
            1 => $factory($this),
            default => throw new \InvalidArgumentException(sprintf(
                'La fábrica para %s debe aceptar 0 o 1 argumentos.',
                $className,
            )),
        };
    }
}
