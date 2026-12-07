---
title: "Custom loaders and validators"
description: "Read graphs from your own storage and reject the ones that do not meet your requirements."
---

Imagine that your graph definitions live in your own CMS and your shop requires every screen to have a Spanish title. Those are two separate extensions: a **loader** fetches a definition, a **validator** decides whether to accept it.

Check the [built-in loaders](../guides/loading-graphs.md) first; you may not need your own.

## Load from your storage

If you already have the definition as an array, hand it to `ArrayGraphLoader`, which runs the normal checks. Reuse the delivery graph from [Your first graph](../getting-started/first-graph.md). Save [shop-loader.php](https://docs.execkernel.org/examples/extending/shop-loader.php) beside `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;

final class ShopGraphLoader implements GraphLoaderInterface
{
    public function __construct(private readonly Closure $fetch)
    {
    }

    public function load(string|int $graphCode): Graph
    {
        return (new ArrayGraphLoader(($this->fetch)($graphCode)))->load($graphCode);
    }
}

// This application owns the mapping from graph identity to a trusted source.
$loader = new ShopGraphLoader(static function (string|int $code): array {
    if ($code !== 'delivery-options') {
        throw new FlowNotFoundException((string) $code);
    }
    return json_decode(
        file_get_contents(__DIR__ . '/graphs/delivery-options.json'),
        true, 512, JSON_THROW_ON_ERROR,
    );
});

echo $loader->load('delivery-options')->graphCode, PHP_EOL;
```

Run `php shop-loader.php`.

```text
delivery-options
```

Pass the requested code to the inner `load()`: if your storage returns a different graph, it is rejected instead of running under the wrong name. Return one complete snapshot of the definition. Do not concatenate an untrusted graph identifier into a path or SQL statement. If the definition uses plugin extensions, pass the same configured registry and compatibility value into the inner loader.

There is also a `GraphRepositoryInterface` (`fetch()` returns the array) if you want to separate storage from loading, and `PluginLoaderFactory` if loaders are chosen by name from a [plugin](plugins.md). The [complete repository-loader.php](https://docs.execkernel.org/examples/extending/repository-loader.php) example illustrates that registration and application-owned storage using a separate support-request graph; run it beside `vendor/`.

## Add a requirement

Implement `GraphValidatorInterface`, register it in a plugin and give the registry to the loader. Return normally to accept; throw to reject. Save [spanish-titles.php](https://docs.execkernel.org/examples/extending/spanish-titles.php) beside `vendor/`:

```php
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
```

Save the [bilingual delivery definition](https://docs.execkernel.org/examples/guides/delivery-options-bilingual.json) from [Defining graphs](../guides/defining-graphs.md) as `graphs/delivery-options-bilingual.json`, then run `php spanish-titles.php`. Both files are read individually, not registered together in a catalogue.

```text
EK-SEC-LOD-001 Node 1 has no Spanish title.
delivery-options accepted
```

The first definition has only English titles, so it is rejected; the bilingual one passes. The loader wraps your error: `ekCode` says loading failed, and the exception context keeps your fields plus `validation_ek_code`.

Two traps:

- A validator only runs in loaders that receive the registry. Registering it is not enough.
- `GraphValidationRuleInterface` looks similar but is a different contract, used inside a validation pipeline, and `addValidator()` does not accept it.

A validator has no way to return warnings: it accepts or rejects. The normal validation pipeline has its own diagnostic contract. For the extension signatures, see [plugin contracts](https://docs.execkernel.org/reference/plugin-extension-contracts/).
