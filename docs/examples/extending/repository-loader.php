<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Loader\PluginLoaderFactory;
use ExecKernel\Infrastructure\Repository\GraphRepositoryInterface;

/** Application example: replace the in-memory map with your own storage read. */
final class ApplicationGraphRepository implements GraphRepositoryInterface
{
    /** @param array<string, array<string, mixed>> $definitions */
    public function __construct(private readonly array $definitions)
    {
    }

    public function fetch(string|int $graphCode): array
    {
        if (!is_string($graphCode) || trim($graphCode) === '') {
            throw new InvalidArgumentException('This repository requires a graph code.');
        }
        if (!array_key_exists($graphCode, $this->definitions)) {
            throw new RuntimeException('Graph definition not found: ' . $graphCode);
        }
        return $this->definitions[$graphCode];
    }
}

final class RepositoryGraphLoader implements GraphLoaderInterface
{
    public function __construct(
        private readonly GraphRepositoryInterface $repository,
        private readonly PluginRegistry $plugins,
    ) {
    }

    public function load(string|int $graphCode): Graph
    {
        $definition = $this->repository->fetch($graphCode);

        return (new ArrayGraphLoader(
            $definition,
            pluginRegistry: $this->plugins,
            engineVersion: '{{CORE_VERSION}}',
        ))->load($graphCode);
    }
}

final class RepositoryLoaderPlugin implements PluginInterface
{
    public function __construct(
        private readonly GraphRepositoryInterface $repository,
    ) {
    }

    public function register(PluginRegistry $registry): void
    {
        $repository = $this->repository;
        $registry->addLoader(
            RepositoryGraphLoader::class,
            static fn (): RepositoryGraphLoader =>
                new RepositoryGraphLoader($repository, $registry),
        );
    }

    public function boot(): void
    {
    }
}

$definition = [
    'graph_code' => 'support-request',
    'root_node_id' => 10,
    'strict_validation' => true,
    'default_lang' => 'en',
    'allowed_langs' => ['en', 'es'],
    'nodes' => [['id' => 10], ['id' => 20, 'is_terminal' => true]],
    'edges' => [['id' => 101, 'from' => 10, 'to' => 20]],
    'metadata' => [
        ['node_id' => 10, 'lang' => 'en', 'title' => 'Review your support request'],
        ['node_id' => 10, 'lang' => 'es', 'title' => 'Revisa tu solicitud de ayuda'],
        ['node_id' => 20, 'lang' => 'en', 'title' => 'Ready for review'],
        ['node_id' => 20, 'lang' => 'es', 'title' => 'Lista para revisión'],
    ],
    'labels' => [
        ['edge_id' => 101, 'lang' => 'en', 'text' => 'Continue'],
        ['edge_id' => 101, 'lang' => 'es', 'text' => 'Continuar'],
    ],
    'outputs' => [
        ['node_id' => 20, 'type' => 'content', 'content' => 'Request prepared.'],
    ],
];

$repository = new ApplicationGraphRepository([
    'support-request' => $definition,
]);
$plugins = new PluginRegistry(
    engineVersion: '{{CORE_VERSION}}',
    compatibilityMode: CompatibilityMode::STRICT,
);
$plugins->registerPlugin(new RepositoryLoaderPlugin($repository), [
    'name' => 'app-repository-loader',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '{{CORE_VERSION}}'],
    'provides' => ['loaders' => [RepositoryGraphLoader::class]],
]);

$factory = new PluginLoaderFactory($plugins, [
    'application' => RepositoryGraphLoader::class,
]);
$loader = $factory->create('application');
$graph = $loader->load('support-request');

$lang = $argv[1] ?? 'en';
if (!in_array($lang, ['en', 'es'], true)) {
    throw new InvalidArgumentException('Use en or es.');
}
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);
$result = $engine->start($graph, $lang);

echo json_encode([
    'graph_code' => $graph->graphCode,
    'root_node_id' => $graph->rootNodeId,
    'nodes' => count($graph->nodesById),
    'title' => $result->payload['title'],
    'option' => $result->payload['edges'][0]['labels'][0]['text'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
