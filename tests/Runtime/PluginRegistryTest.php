<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ConditionEvaluationResult;
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Domain\Engine\PayloadBuilder;
use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Engine\RuntimeEventListenerInterface;
use ExecKernel\Domain\Engine\Rules\RuleInterface;
use ExecKernel\Domain\Engine\WebhookDispatcherInterface;
use ExecKernel\Domain\Graph\Edge;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListenerFactory;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Validation\GraphValidationPipeline;
use ExecKernel\Infrastructure\Validation\RawGraphData;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

final class PluginRegistryTest extends TestCase
{
    public function testRegistersPluginManifestAndCapabilities(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-demo',
            'version' => '1.0.0',
            'description' => 'Plugin demo',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'rules' => [DummyRule::class],
                'listeners' => [DummyListener::class],
                'loaders' => [DummyLoader::class],
            ],
        ]);

        $registry = new PluginRegistry();
        DummyPlugin::$booted = false;
        $registry->registerPluginFromManifest($manifestPath, new DummyPlugin());

        self::assertTrue(DummyPlugin::$booted);
        self::assertSame([DummyRule::class], $registry->rules());
        self::assertSame([DummyListener::class], $registry->listeners());
        self::assertSame([DummyLoader::class], $registry->loaders());
        self::assertArrayHasKey('execkernel-plugin-demo', $registry->manifests());
    }

    public function testPluginRegistrationValidatesEngineVersionRange(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-range',
            'version' => '1.0.0',
            'engine_min_version' => '1.0.0',
            'engine_max_version' => '2.0.0',
            'provides' => [
                'rules' => [DummyRule::class],
            ],
        ]);

        $registry = new PluginRegistry(engineVersion: '1.5.0');
        $registry->registerPluginFromManifest($manifestPath, new RulesOnlyPlugin());

        self::assertSame([DummyRule::class], $registry->rules());
        self::assertCount(0, $registry->warnings());
    }

    public function testPluginRegistrationWarnsWhenOutOfRangeInLooseMode(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-warning',
            'version' => '1.0.0',
            'engine_min_version' => '1.0.0',
            'engine_max_version' => '1.4.0',
            'provides' => [
                'rules' => [DummyRule::class],
            ],
        ]);

        $registry = new PluginRegistry(engineVersion: '1.5.0', compatibilityMode: CompatibilityMode::LOOSE);
        $registry->registerPluginFromManifest($manifestPath, new RulesOnlyPlugin());

        $warnings = $registry->warnings();

        self::assertCount(1, $warnings);
        self::assertSame('EK-WARN-033', $warnings[0]['ek_code'] ?? null);
        self::assertSame('execkernel-plugin-warning', $warnings[0]['context']['plugin'] ?? null);
    }

    public function testPluginRegistrationRejectsOutOfRangeInStrictMode(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-strict',
            'version' => '1.0.0',
            'engine_min_version' => '1.0.0',
            'engine_max_version' => '1.4.0',
            'provides' => [
                'rules' => [DummyRule::class],
            ],
        ]);

        $registry = new PluginRegistry(engineVersion: '1.5.0', compatibilityMode: CompatibilityMode::STRICT);

        $this->expectException(InvalidArgumentException::class);
        $registry->registerPluginFromManifest($manifestPath, new RulesOnlyPlugin());
    }

    public function testListenersReceiveRuntimeEvents(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-listener',
            'version' => '1.0.0',
            'description' => 'Listener plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'rules' => [],
                'listeners' => [DummyListener::class],
                'loaders' => [],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new ListenerPlugin());

        DummyListener::reset();

        $engine = $this->buildEngine($registry);
        $engine->start($this->buildGraph(), 'es');

        self::assertCount(1, DummyListener::$events);
        self::assertSame(1, DummyListener::$events[0]['flow_id']);
    }

    public function testRegistryRejectsUndeclaredProvides(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-restricted',
            'version' => '1.0.0',
            'description' => 'Restricted plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'rules' => [DummyRule::class],
                'listeners' => [],
                'loaders' => [],
            ],
        ]);

        $registry = new PluginRegistry();

        $this->expectException(InvalidArgumentException::class);
        $registry->registerPluginFromManifest($manifestPath, new InvalidPlugin());
    }

    public function testRegistryAppliesRulesToEvaluator(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-rules',
            'version' => '1.0.0',
            'description' => 'Rules plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'rules' => [DummyRule::class],
                'listeners' => [],
                'loaders' => [],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new RulesOnlyPlugin());

        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $evaluator = new ConditionEvaluator([], $dispatcher, $timeProvider);
        $registry->applyRules($evaluator);

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'dummy_rule',
                'params' => [],
            ],
        ]);

        $edge = $graph->edgesById[10];
        $timestamp = 1700000000;
        $state = new SessionState($graph->graphCode, 1, new Context(), new History([], [1]), $timestamp, $timestamp, $timestamp, flowId: 1);
        $result = $evaluator->evaluateEdge($graph, $edge, $state);

        self::assertTrue($result->allowed);
    }

    public function testFactoryAppliesPluginRulesAutomatically(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-factory-rules',
            'version' => '1.0.0',
            'description' => 'Rules plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'rules' => [DummyRule::class],
                'listeners' => [],
                'loaders' => [],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new RulesOnlyPlugin());

        $factory = new ExecKernelFactory();
        $engine = $factory->build([], null, $registry);

        $graph = $this->buildGraph([
            [
                'edge_id' => 10,
                'rule' => 'dummy_rule',
                'params' => [],
            ],
        ]);

        $start = $engine->start($graph, 'es');
        $result = $engine->choose($graph, $start->state, 10, 'es');

        self::assertSame('terminal', $result->payload['type'] ?? null);
    }

    public function testRegistersValidatorsAndOutputHooks(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-validators',
            'version' => '1.0.0',
            'description' => 'Validator and output hook plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'validators' => [DummyGraphValidator::class],
                'outputs' => [DummyOutputHook::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new ValidatorOutputPlugin());

        self::assertSame([DummyGraphValidator::class], $registry->validators());
        self::assertSame([DummyOutputHook::class], $registry->outputHooks());
    }

    public function testRegistersWebhookDispatchersFromManifest(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-webhooks',
            'version' => '1.0.0',
            'description' => 'Webhook plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'webhooks' => [DependentWebhookDispatcher::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new WebhookPlugin(new DependencyStub('secret')));

        self::assertSame([DependentWebhookDispatcher::class], $registry->webhookDispatchers());
    }

    public function testWebhookDispatchersInstantiateWithDependencies(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-webhooks-factory',
            'version' => '1.0.0',
            'description' => 'Webhook plugin factory',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'webhooks' => [DependentWebhookDispatcher::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new WebhookPlugin(new DependencyStub('token')));

        $dispatchers = $registry->instantiateWebhookDispatchers();

        self::assertCount(1, $dispatchers);
        self::assertInstanceOf(DependentWebhookDispatcher::class, $dispatchers[0]);
        self::assertSame('token', $dispatchers[0]->dependencyName());
    }

    public function testWebhookDispatchersWireIntoRuntimeListener(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-webhooks-runtime',
            'version' => '1.0.0',
            'description' => 'Webhook plugin runtime',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'webhooks' => [DependentWebhookDispatcher::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new WebhookPlugin(new DependencyStub('runtime')));

        DependentWebhookDispatcher::reset();

        $graph = $this->buildGraphWithWebhooks([
            [
                'url' => 'https://example.com/hook',
                'events' => ['execkernel.node.enter'],
            ],
        ]);

        $engine = $this->buildEngine($registry);
        $factory = new WebhookRuntimeListenerFactory();
        $listener = $factory->attachToEngine($engine, $graph, $registry);

        self::assertInstanceOf(\ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener::class, $listener);

        $engine->start($graph, 'es', null, false, 'session-1', 1700000000);

        self::assertNotEmpty(DependentWebhookDispatcher::$payloads);
        self::assertSame('execkernel.node.enter', DependentWebhookDispatcher::$payloads[0]['event'] ?? null);
    }

    public function testGraphValidatorsRunDuringLoad(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-validation',
            'version' => '1.0.0',
            'description' => 'Validation plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'validators' => [DummyGraphValidator::class],
                'outputs' => [],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new ValidatorOnlyPlugin());

        DummyGraphValidator::reset();

        $payload = [
            'graph_code' => 'plugin_graph',
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                [
                    'node_id' => 2,
                    'type' => 'content',
                    'url' => 'https://example.com',
                    'label' => 'Finalizar',
                    'content' => 'Final',
                ],
            ],
            'conditions' => [],
            'default_lang' => 'es',
        ];

        (new ArrayGraphLoader($payload, null, null, $registry))->load('plugin_graph');

        self::assertTrue(DummyGraphValidator::$validated);
        self::assertSame('plugin_graph', DummyGraphValidator::$lastGraphCode);
    }

    public function testOutputHooksAreAppliedToPayload(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-outputs',
            'version' => '1.0.0',
            'description' => 'Output hook plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'validators' => [],
                'outputs' => [DummyOutputHook::class],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new OutputOnlyPlugin());

        $engine = $this->buildEngine($registry);
        $start = $engine->start($this->buildGraph(), 'es');
        $result = $engine->choose($this->buildGraph(), $start->state, 10, 'es');

        $outputs = $result->payload['outputs'] ?? [];
        $types = array_column($outputs, 'type');

        self::assertContains('content', $types);
    }

    public function testCoreTerminalOutputTypesValidate(): void
    {
        $data = $this->buildRawGraphData([
            ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Abrir'],
            [
                'node_id' => 2,
                'type' => 'content',
                'url' => 'https://example.com',
                'label' => 'Finalizar',
                'content' => 'Final',
            ],
            [
                'node_id' => 2,
                'type' => 'mixed',
                'url' => 'https://example.com',
                'label' => 'Mixto',
                'content' => 'Final',
            ],
        ]);

        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
        )->validate($data);

        self::assertTrue(true);
    }

    public function testPluginRegistersTerminalOutputTypeForValidation(): void
    {
        $manifestPath = $this->writeManifest([
            'name' => 'execkernel-plugin-terminal-output',
            'version' => '1.0.0',
            'description' => 'Terminal output type plugin',
            'requires' => ['execkernel' => '>=1.0.0'],
            'provides' => [
                'terminal_outputs' => ['custom'],
            ],
        ]);

        $registry = new PluginRegistry();
        $registry->registerPluginFromManifest($manifestPath, new TerminalOutputPlugin());

        $data = $this->buildRawGraphData([
            ['node_id' => 2, 'type' => 'custom', 'url' => 'https://example.com', 'label' => 'Custom', 'payload' => 'ok'],
        ]);

        GraphValidationPipeline::default(
            engineVersion: '1.0.0',
            compatibilityMode: CompatibilityMode::LOOSE,
            strict: true,
            terminalOutputRegistry: $registry->terminalOutputRegistry(),
        )->validate($data);

        self::assertTrue(true);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeManifest(array $manifest): string
    {
        $path = sys_get_temp_dir() . '/plugin_' . uniqid('', true) . '.json';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));

        return $path;
    }

    private function buildEngine(PluginRegistry $registry): ExecKernel
    {
        $dispatcher = new FlowEventsDispatcher();
        $timeProvider = FixedTimeProvider::fromTimestamp(1700000000);
        $navigator = new Navigator(
            new ConditionEvaluator([], $dispatcher, $timeProvider),
            new CycleBreaker($dispatcher),
            $dispatcher,
        );

        return new ExecKernel(
            $navigator,
            new PayloadBuilder(),
            $dispatcher,
            pluginRegistry: $registry,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $conditions
     */
    private function buildGraph(array $conditions = []): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'conditions' => $conditions,
            'default_lang' => 'es',
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }

    /**
     * @param array<int, array<string, mixed>> $outputs
     */
    private function buildRawGraphData(array $outputs): RawGraphData
    {
        return new RawGraphData(
            rootNodeId: 1,
            graphCode: 'plugin_outputs',
            nodes: [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            edges: [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            labels: [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            metadata: [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            outputs: $outputs,
            conditions: [],
            graphVersion: null,
            dslVersion: null,
            defaultLang: 'es',
            allowedLangs: ['es'],
        );
    }

    /**
     * @param array<int, array<string, mixed>> $webhooks
     */
    private function buildGraphWithWebhooks(array $webhooks): Graph
    {
        $payload = [
            'graph_id' => 1,
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 1, 'node_id' => 1, 'lang' => 'es', 'title' => 'Inicio'],
                ['id' => 2, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'redirect', 'url' => 'https://example.com', 'label' => 'Continuar'],
            ],
            'conditions' => [],
            'default_lang' => 'es',
            'webhooks' => $webhooks,
        ];

        return (new ArrayGraphLoader($payload))->load(1);
    }
}

final class DummyPlugin implements PluginInterface
{
    public static bool $booted = false;

    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(DummyRule::class);
        $registry->addListener(DummyListener::class);
        $registry->addLoader(DummyLoader::class);
    }

    public function boot(): void
    {
        self::$booted = true;
    }
}

final class ListenerPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addListener(DummyListener::class);
    }

    public function boot(): void
    {
    }
}

final class InvalidPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(UndeclaredRule::class);
    }

    public function boot(): void
    {
    }
}

final class RulesOnlyPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addRule(DummyRule::class);
    }

    public function boot(): void
    {
    }
}

final class ValidatorOutputPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addValidator(DummyGraphValidator::class);
        $registry->addOutputHook(DummyOutputHook::class);
    }

    public function boot(): void
    {
    }
}

final class ValidatorOnlyPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addValidator(DummyGraphValidator::class);
    }

    public function boot(): void
    {
    }
}

final class OutputOnlyPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(DummyOutputHook::class);
    }

    public function boot(): void
    {
    }
}

final class WebhookPlugin implements PluginInterface
{
    public function __construct(private readonly DependencyStub $dependency)
    {
    }

    public function register(PluginRegistry $registry): void
    {
        $dependency = $this->dependency;
        $registry->addWebhookDispatcher(
            DependentWebhookDispatcher::class,
            static fn (): DependentWebhookDispatcher => new DependentWebhookDispatcher($dependency),
        );
    }

    public function boot(): void
    {
    }
}

final class TerminalOutputPlugin implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addTerminalOutputType('custom', static function (array $output): bool {
            return is_string($output['payload'] ?? null) && $output['payload'] !== '';
        });
    }

    public function boot(): void
    {
    }
}

final class DummyRule implements RuleInterface
{
    public function getType(): string
    {
        return 'dummy_rule';
    }

    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?\DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        return ConditionEvaluationResult::allowed();
    }
}

final class DummyGraphValidator implements GraphValidatorInterface
{
    public static bool $validated = false;

    public static ?string $lastGraphCode = null;

    public static function reset(): void
    {
        self::$validated = false;
        self::$lastGraphCode = null;
    }

    public function validate(array $graphDefinition): void
    {
        self::$validated = true;
        $graphCode = $graphDefinition['graph_code'] ?? null;
        self::$lastGraphCode = is_string($graphCode) ? $graphCode : null;
    }
}

final class DummyOutputHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        if (($payload['type'] ?? null) !== 'terminal') {
            return $payload;
        }

        $payload['outputs'][] = [
            'type' => 'content',
            'content' => 'hooked',
        ];

        return $payload;
    }
}

final class UndeclaredRule implements RuleInterface
{
    public function getType(): string
    {
        return 'undeclared_rule';
    }

    public function evaluate(
        array $params,
        Edge $edge,
        SessionState $state,
        ?\DateTimeImmutable $now = null,
    ): ConditionEvaluationResult {
        return ConditionEvaluationResult::allowed();
    }
}

final class DummyListener implements RuntimeEventListenerInterface
{
    /** @var array<int, array<string, mixed>> */
    public static array $events = [];

    public static function reset(): void
    {
        self::$events = [];
    }

    public function subscribe(FlowEventsDispatcher $dispatcher): void
    {
        $dispatcher->on('engine.start', function (array $payload): void {
            self::$events[] = $payload;
        });
    }
}

final class DummyLoader implements GraphLoaderInterface
{
    public function load(string|int $graphCode): Graph
    {
        throw new RuntimeException('Loader no disponible en test.');
    }
}

final class DependencyStub
{
    public function __construct(public readonly string $name)
    {
    }
}

final class DependentWebhookDispatcher implements WebhookDispatcherInterface
{
    /** @var array<int, array<string, mixed>> */
    public static array $payloads = [];

    public function __construct(private readonly DependencyStub $dependency)
    {
    }

    public static function reset(): void
    {
        self::$payloads = [];
    }

    public function dependencyName(): string
    {
        return $this->dependency->name;
    }

    /**
     * @param array<string, mixed> $webhookConfig
     * @param array<string, mixed> $payload
     */
    public function dispatch(array $webhookConfig, array $payload): void
    {
        self::$payloads[] = $payload;
    }
}
