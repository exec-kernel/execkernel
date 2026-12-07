---
title: "Sesiones y contexto"
description: "Controla una sesión con el motor y proporciona nuevos valores de forma segura."
---

En el [inicio rápido con PHP local](../getting-started/local-php-quickstart.md), el cliente coordinaba el motor, el cargador y el almacén. Aquí utilizamos el mismo [grafo de entrega](../getting-started/first-graph.md) directamente con el motor. Cada sesión tiene un nodo actual, un contexto (los datos proporcionados por tu aplicación) y un historial (los nodos visitados y las aristas recorridas). Las llamadas directas al motor reciben ese estado y devuelven el estado y el payload resultantes; tu aplicación debe conservar el resultado.

## Preparar el motor

Guarda [engine.php](https://docs.execkernel.org/examples/guides/engine.php) junto a `vendor/`, con el grafo de entrega en `graphs/`. Varias guías posteriores reutilizan esta configuración.

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
```

## Controlar una sesión

Hay cuatro operaciones. `start()` crea una sesión, `getPayload()` describe el paso actual sin avanzar, `choose()` recorre una arista y `resume()` reconstruye el resultado a partir de un estado guardado.

Guarda [drive-session.php](https://docs.execkernel.org/examples/guides/drive-session.php) en el mismo directorio. Empieza con la entrega no disponible, consulta cómo afecta un nuevo valor, elige la entrega a domicilio y, por último, reconstruye el resultado a partir de una instantánea del estado:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\SessionState;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

// Preview with a new value: $state is not modified
$updates = new Context(['delivery_available' => true]);
$preview = $engine->getPayload($graph, $state, 'en', contextUpdates: $updates);
foreach ($preview['edges'] as $edge) {
    if ($edge['id'] === 20) {
        echo $edge['availability'], PHP_EOL;
    }
}

// Choose: pass the same values again
$state = $engine->choose($graph, $state, 20, 'en', contextUpdates: $updates)->state;

// Serialize and reconstruct the state
$snapshot = $state->toArray();
$resumed = $engine->resume($graph, SessionState::fromArray($snapshot), 'en');
echo $resumed->payload['title'], PHP_EOL;
```

```text
available
Home delivery selected
```

Ejecuta `php drive-session.php`. Los objetos de estado no se modifican directamente, así que conserva siempre el estado devuelto. En una integración directa no se guarda nada automáticamente. Este ejemplo solo reconstruye un estado en memoria; no escribe una sesión persistente. Si almacenas las instantáneas por tu cuenta, restáuralas únicamente desde tu propio almacenamiento en el servidor, nunca desde datos enviados por un navegador.

## Proporcionar nuevos valores

El **contexto** es lo que tu aplicación sabe sobre una sesión, y suele crecer a medida que esta avanza. Los valores proporcionados en `contextUpdates` se combinan con los almacenados para evaluar esa llamada concreta. Así, la consulta anterior pudo mostrar la entrega como disponible mientras la sesión permanecía sin cambios.

Como una consulta previa no guarda nada, debes volver a proporcionar los valores en `choose()`. Si la elección se rechaza, no se aplica ninguno.

La combinación es deliberadamente sencilla: cada clave que envías sustituye al valor anterior y las demás claves se mantienen. Los valores anidados no se combinan (los arrays están deshabilitados por defecto), no se admite `null` y se conservan los tipos, por lo que `true` y `"true"` son distintos.

El mismo grafo, estado, datos de entrada, instante de evaluación y comportamiento de las reglas conducen a la misma decisión. Utiliza un instante explícito en las pruebas que incluyan reglas temporales y ten en cuenta los datos externos de las reglas. Consultar las opciones no equivale a reservarlas: la elección vuelve a comprobarse. A continuación, consulta [Integrar sesiones en tu aplicación](application-integration.md).
