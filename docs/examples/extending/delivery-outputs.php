<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\PayloadOutputHookInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class OpenOptionsHook implements PayloadOutputHookInterface
{
    public function apply(Graph $graph, SessionState $state, string $lang, array $payload): array
    {
        if ($graph->graphCode !== 'delivery-options' || $payload['type'] !== 'node') {
            return $payload;
        }

        $open = array_filter($payload['edges'], fn (array $edge): bool => $edge['enabled'] === true);
        if (array_key_exists('openOptions', $payload['extras'] ?? [])) {
            throw new LogicException('openOptions is already defined.');
        }
        $payload['extras']['openOptions'] = count($open);

        return $payload;
    }
}

final class ShopOutputs implements PluginInterface
{
    public function register(PluginRegistry $registry): void
    {
        $registry->addOutputHook(OpenOptionsHook::class);
        $registry->addTerminalOutputType(
            'pickup-code',
            static fn (array $output): bool =>
                is_string($output['content'] ?? null)
                && preg_match('/\A[A-Z0-9-]{4,16}\z/D', $output['content']) === 1
                && is_string($output['label'] ?? null)
                && trim($output['label']) !== ''
                && ($output['url'] ?? null) === null
                && ($output['open_behavior'] ?? null) === null,
        );
    }

    public function boot(): void
    {
    }
}

$plugins = new PluginRegistry(engineVersion: '{{CORE_VERSION}}', compatibilityMode: CompatibilityMode::STRICT);
$plugins->registerPlugin(new ShopOutputs(), [
    'name' => 'shop-outputs',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '{{CORE_VERSION}}'],
    'provides' => ['outputs' => [OpenOptionsHook::class], 'terminal_outputs' => ['pickup-code']],
]);

$definition = json_decode(
    file_get_contents(__DIR__ . '/graphs/delivery-options.json'),
    true, 512, JSON_THROW_ON_ERROR,
);
$definition['outputs'][0] = [
    'node_id' => 2,
    'type' => 'pickup-code',
    'lang' => 'en',
    'content' => 'PICK-4821',
    'label' => 'Copy code',
];

$graph = (new ArrayGraphLoader(
    $definition, pluginRegistry: $plugins, engineVersion: '{{CORE_VERSION}}',
))->load('delivery-options');
$engine = (new ExecKernelFactory())->build(pluginRegistry: $plugins);

$start = $engine->start($graph, 'en', new Context(['delivery_available' => false]));
echo 'open options: ', $start->payload['extras']['openOptions'], PHP_EOL;

$done = $engine->choose($graph, $start->state, 10, 'en');
$output = $done->payload['outputs'][0];
echo $output['type'], ' ', $output['content'], PHP_EOL;
