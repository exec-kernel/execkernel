---
title: "Cargadores y validadores personalizados"
description: "Lee grafos desde tu propio almacenamiento y rechaza los que no cumplen tus requisitos."
---

Imagina que tus definiciones de grafos están en tu propio CMS y que tu tienda exige un título en español para cada pantalla. Son dos extensiones distintas: un **cargador** obtiene una definición y un **validador** decide si la acepta.

Consulta primero los [cargadores incluidos](../guides/loading-graphs.md); quizá no necesites uno propio.

## Cargar desde tu almacenamiento

Si ya tienes la definición como array, pásala a `ArrayGraphLoader`, que realiza las comprobaciones habituales. Reutiliza el grafo de entrega de [Tu primer grafo](../getting-started/first-graph.md). Guarda [shop-loader.php](https://docs.execkernel.org/examples/extending/shop-loader.php) junto a `vendor/`:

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

Ejecuta `php shop-loader.php`.

```text
delivery-options
```

Pasa el código solicitado al `load()` interno: si tu almacenamiento devuelve un grafo diferente, se rechaza en lugar de ejecutarlo con el nombre incorrecto. Devuelve una instantánea completa de la definición. No concatenes un identificador de grafo sin validar en una ruta o sentencia SQL. Si la definición utiliza extensiones de plugins, pasa el mismo registro configurado y valor de compatibilidad al cargador interno.

También existe una `GraphRepositoryInterface` (`fetch()` devuelve el array) si quieres separar el almacenamiento de la carga, y `PluginLoaderFactory` si los cargadores se eligen por nombre desde un [plugin](plugins.md). El [ejemplo completo repository-loader.php](https://docs.execkernel.org/examples/extending/repository-loader.php) ilustra ese registro y el almacenamiento gestionado por la aplicación mediante un grafo independiente de solicitudes de soporte; ejecútalo junto a `vendor/`.

## Añadir un requisito

Implementa `GraphValidatorInterface`, regístralo en un plugin y proporciona el registro al cargador. Termina normalmente para aceptar; lanza una excepción para rechazar. Guarda [spanish-titles.php](https://docs.execkernel.org/examples/extending/spanish-titles.php) junto a `vendor/`:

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

Guarda la [definición bilingüe de entrega](https://docs.execkernel.org/examples/guides/delivery-options-bilingual.json) de [Definir grafos](../guides/defining-graphs.md) como `graphs/delivery-options-bilingual.json` y ejecuta `php spanish-titles.php`. Ambos archivos se leen por separado, no se registran juntos en un catálogo.

```text
EK-SEC-LOD-001 Node 1 has no Spanish title.
delivery-options accepted
```

La primera definición solo tiene títulos en inglés, por lo que se rechaza; la bilingüe supera la comprobación. El cargador envuelve tu error: `ekCode` indica que la carga ha fallado y el contexto de la excepción conserva tus campos, además de `validation_ek_code`.

Dos posibles errores:

- Un validador solo se ejecuta en los cargadores que reciben el registro. No basta con registrarlo.
- `GraphValidationRuleInterface` se parece, pero es un contrato distinto utilizado dentro de un pipeline de validación, y `addValidator()` no lo admite.

Un validador no puede devolver advertencias: acepta o rechaza. El pipeline normal de validación tiene su propio contrato de diagnóstico. Para conocer las firmas de las extensiones, consulta los [contratos de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/).
