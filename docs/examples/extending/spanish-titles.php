<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Engine\GraphValidatorInterface;
use ExecKernel\Domain\Engine\PluginInterface;
use ExecKernel\Domain\Engine\PluginRegistry;
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Exception\GraphValidationException;
use ExecKernel\Exception\InvalidGraphStructureException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class SpanishTitles implements GraphValidatorInterface
{
    public function validate(array $graphDefinition): void
    {
        $translated = [];
        foreach ($graphDefinition['metadata'] ?? [] as $entry) {
            if (($entry['lang'] ?? null) === 'es'
                && is_int($entry['node_id'] ?? null)
                && is_string($entry['title'] ?? null)
                && trim($entry['title']) !== '') {
                $translated[$entry['node_id']] = true;
            }
        }
        foreach ($graphDefinition['nodes'] as $node) {
            if (!isset($translated[$node['id']])) {
                throw new GraphValidationException("Node {$node['id']} has no Spanish title.", ['node_id' => $node['id']]);
            }
        }
    }
}

$plugins = new PluginRegistry(engineVersion: '{{CORE_VERSION}}', compatibilityMode: CompatibilityMode::STRICT);
$plugins->registerPlugin(new class implements PluginInterface {
    public function register(PluginRegistry $registry): void
    {
        $registry->addValidator(SpanishTitles::class);
    }

    public function boot(): void
    {
    }
}, [
    'name' => 'shop-checks',
    'version' => '1.0.0',
    'requires' => ['execkernel' => '{{CORE_VERSION}}'],
    'provides' => ['validators' => [SpanishTitles::class]],
]);

foreach (['delivery-options.json', 'delivery-options-bilingual.json'] as $file) {
    $definition = json_decode(
        file_get_contents(__DIR__ . '/graphs/' . $file),
        true, 512, JSON_THROW_ON_ERROR,
    );
    try {
        $graph = (new ArrayGraphLoader(
            $definition, pluginRegistry: $plugins, engineVersion: '{{CORE_VERSION}}',
        ))->load('delivery-options');
        echo $graph->graphCode, ' accepted', PHP_EOL;
    } catch (InvalidGraphStructureException $e) {
        echo $e->ekCode, ' ', $e->getMessage(), PHP_EOL;
    }
}
