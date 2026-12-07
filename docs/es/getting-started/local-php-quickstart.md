---
title: "Inicio rápido con PHP local"
description: "Ejecuta un grafo dentro de tu aplicación PHP, muestra sus opciones y aplica una de ellas."
---

Utilizando el ejemplo de entrega de [Tu primer grafo](first-graph.md), vamos a ejecutar una sesión dentro de un script PHP convencional. El motor se ejecuta en el mismo proceso que tu código, así que no hay ningún servidor que desplegar ni nada que configurar aparte de Composer. Al terminar habrás iniciado una sesión, mostrado las opciones que vería un cliente, seleccionado una de ellas y leído el resultado.

Antes de empezar, [instala el paquete PHP](installation.md) y guarda el grafo de [Tu primer grafo](first-graph.md) como `graphs/delivery-options.json`.

## Cómo encajan las piezas

Para ejecutar un grafo, el cliente local necesita tres componentes. El **motor** evalúa las reglas y decide si una transición está permitida. El **cargador** busca un grafo por su nombre, en este caso en tu directorio `graphs/`. El **almacén de sesiones** recuerda en qué punto se encuentra cada ejecución. Aquí utilizaremos un almacén en memoria porque no necesita configuración, aunque pierde todo su contenido cuando termina el script.

## Escribir el script

Guarda el siguiente código como `quickstart.php`, junto a tu directorio `vendor/`, o [descarga el script](https://docs.execkernel.org/examples/getting-started/quickstart.php).

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new InMemorySessionStore()
));

$state = $client->start('delivery-options', ['delivery_available' => false], 'en');

echo $state->payload->title, PHP_EOL;
foreach ($state->payload->edges as $edge) {
    printf("  [%d] %s%s\n", $edge['id'], $edge['labels'][0]['text'], $edge['enabled'] ? '' : ' (blocked)');
}

try {
    $state = $client->navigate($state, 10);
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . PHP_EOL);
    exit(1);
}

echo PHP_EOL, $state->payload->title, PHP_EOL;
echo $state->payload->outputs[0]['content'], PHP_EOL;
```

La llamada a `start()` crea una sesión en el primer nodo. Su segundo argumento es el **contexto**: los datos que tu aplicación conoce sobre esta ejecución. Pasamos `delivery_available => false` para representar una dirección en la que la tienda no realiza entregas. En un proceso de compra real, tu backend calcularía este valor.

El estado devuelto contiene un **payload** con todo lo necesario para mostrar el paso actual: un título y una lista de aristas, cada una con su etiqueta y una indicación de si está habilitada. Al llamar a `navigate()` con el identificador de una arista, le pides al motor que recorra ese camino. Devuelve un nuevo estado, por eso el script vuelve a asignar el resultado a `$state`.

## Ejecutar el script

```bash
php quickstart.php
```

Deberías ver la pregunta con ambas opciones, seguida del resultado de elegir la recogida:

```text
How would you like to receive your order?
  [10] Collect from store
  [20] Home delivery (blocked)

Collection selected
Bring your order number when you collect your order.
```

La entrega a domicilio sigue apareciendo en la lista, de modo que tu interfaz puede mostrarla como no disponible en lugar de ocultarla. El mensaje final procede del grafo.

![Ejemplo de la interfaz de la aplicación antes y después de elegir la recogida. La entrega a domicilio está deshabilitada; la vista terminal muestra el resultado de la recogida.](https://docs.execkernel.org/docs-assets/getting-started/local-result-es.svg)

Registrar el pedido u organizar la recogida sigue siendo responsabilidad de tu aplicación.

## Cuando una opción no está permitida

Deshabilitar un botón ayuda a tus usuarios, pero no es lo que protege el proceso: el motor comprueba cada petición. Modifica el script para recorrer la arista `20` mientras la entrega no está disponible. El bloque catch imprime:

```text
EK-SEC-NAV-002
```

El SDK traduce este rechazo a `ExecKernelExecutionException`. Captura la excepción base del SDK, `ExecKernelException`, y utiliza el código EK para decidir qué muestra tu aplicación.

Ahora establece `delivery_available` en `true` en la llamada a `start()` y vuelve a ejecutar el script con la arista `20`. Esta vez alcanza el resultado de entrega a domicilio.

## Siguiente paso

Una aplicación real suele iniciar una sesión en una petición y continuarla en otra. [Sesiones persistentes](persistent-sessions-quickstart.md) explica cómo conservarlas.
