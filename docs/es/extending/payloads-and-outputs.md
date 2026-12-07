---
title: "Extender payloads y salidas"
description: "Añade tus propios datos a lo que devuelve el motor y define nuevos tipos de resultado final."
---

En el [ejemplo de entrega](../getting-started/first-graph.md), supongamos que la interfaz debe mostrar cuántas opciones puede ofrecer y que la pantalla de recogida debe mostrar un código de recogida ilustrativo con un botón para copiarlo. Lo primero es un **hook de salida**; lo segundo, un **tipo de salida terminal**. En ambos casos, ExecKernel transporta los datos y tu frontend los muestra.

Si el texto nunca cambia, no necesitas ninguno de los dos: colócalo en los metadatos del nodo o en `extras`.

## Ambos en un único plugin

Guarda [delivery-outputs.php](https://docs.execkernel.org/examples/extending/delivery-outputs.php) junto a `vendor/`, utilizando `graphs/delivery-options.json`. Este ejemplo registra un hook para los payloads de nodo y un validador para un nuevo tipo de salida terminal.

```php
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
```

Ejecuta `php delivery-outputs.php`. La salida es:

```text
open options: 1
pickup-code PICK-4821
```

Fíjate en las dos claves del manifiesto, que son fáciles de confundir: `outputs` enumera **clases de hooks** y `terminal_outputs` enumera **nombres de tipos**.

## Qué puede cambiar un hook

Los hooks se ejecutan en orden después de construir el payload; cada uno recibe el resultado anterior. Añade datos bajo tu propia clave en `extras`, evitando colisiones con otros hooks. En este ejemplo, `openOptions` cuenta las opciones habilitadas, incluidas las pendientes; no afirma que todas las aristas ofrecidas hayan superado su evaluación final. El motor comprueba el resultado: `type` y `node_id` deben seguir coincidiendo, no se pueden inventar aristas ni cambiar sus conexiones, se restablece la disponibilidad calculada por el motor y el payload debe seguir siendo datos simples dentro de su límite de tamaño. Un hook cambia lo que se muestra, nunca la sesión.

## Qué es un tipo terminal

El validador devuelve `true` para aceptar una salida. Se comprueba al cargar el grafo: un tipo no registrado o uno registrado con contenido inválido se rechaza. El código estático de este ejemplo es solo un dato de presentación, no una credencial ni una autorización real de recogida. Un tipo no añade campos nuevos: trabajas con `type`, `content`, `label`, `url`, `open_behavior` y `lang`.

En el frontend, gestiona tu tipo de forma explícita e inserta los valores mediante `textContent`. Aquí `payload` es el payload terminal aceptado y la página tiene un elemento con identificador `results`.

```js
for (const output of payload.outputs ?? []) {
  if (output.type !== 'pickup-code') continue;
  const button = document.createElement('button');
  button.textContent = `${output.label}: ${output.content}`;
  button.onclick = async () => {
    try {
      await navigator.clipboard.writeText(output.content);
    } catch {
      button.textContent = 'Copy manually: ' + output.content;
    }
  };
  document.getElementById('results').append(button);
}
```

El acceso al portapapeles requiere un contexto de seguridad y permisos adecuados en el navegador; gestiona los fallos en tu interfaz. Un hook o un tipo de salida no es una regla de transición, un handler de efectos secundarios ni un sustituto de la autorización de tu aplicación. Consulta los [contratos de extensión](https://docs.execkernel.org/es/reference/plugin-extension-contracts/) para conocer los detalles de validación y registro.
