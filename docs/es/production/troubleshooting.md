---
title: "Resolución de problemas"
description: "Pasa de un síntoma al componente de tu integración que puede explicarlo."
---

Empieza por lo que puedes observar, identifica qué componente es responsable de ese dato, realiza una corrección y comprueba de nuevo el mismo síntoma.

| Síntoma | Qué comprobar primero |
| --- | --- |
| El grafo no se carga | Ejecuta `validate` sobre ese archivo exacto; consulta [herramientas de grafos](../guides/graph-tools.md) |
| Una opción está bloqueada | Nodo actual, condiciones de la arista y contexto de esa sesión |
| La pantalla muestra un paso anterior | Consulta el backend mediante `resume` y vuelve a mostrar su respuesta |
| `Session not found.` | Identificador, entorno, caducidad, eliminación, volumen de almacenamiento |
| `401` o `429` de la API | [Acceso y límites de frecuencia](https://docs.execkernel.org/es/production/deploying-the-api/) |
| `EK-PERF-002` con una regla personalizada | El límite de duración configurado para las reglas personalizadas; consulta [límites](../guides/limits.md) |
| El proceso ha terminado, pero no llega el webhook | Publicación, listener, cola, entrega HTTP, receptor |
| Peticiones lentas | Mide por separado el motor, almacenamiento, entrega y HTTP |

Cuando informes de un incidente o lo registres, conserva la operación y el instante, el identificador de sesión, código y versión de grafo, nodo actual, arista, código de error y cualquier identificador de traza u operación. Excluye las credenciales y los datos personales.

## ¿Por qué está bloqueada esta opción?

Reutiliza el grafo de entrega de [Tu primer grafo](../getting-started/first-graph.md). En un checkout del código fuente con sus dependencias, `bin/ek-debug` evalúa previamente una arista contra un estado guardado sin elegirla. No es un ejecutable instalado por Composer. Guarda [delivery-debug-state.php](https://docs.execkernel.org/examples/production/delivery-debug-state.php) junto a `vendor/` y ejecútalo para escribir un archivo de estado:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]), timestamp: 1700000000)->state;

file_put_contents(
    __DIR__ . '/state.json',
    json_encode($state->toArray(), JSON_THROW_ON_ERROR),
);
```

```sh
php bin/ek-debug condition --graph=graphs/delivery-options.json \
  --state=state.json --edge=20 --timestamp=1700000000
```

La respuesta incluye `"allowed": false`, `"rule": "context_value"` y `"reason": "context_value_failed"`. El código de salida 0 significa que se ha ejecutado el diagnóstico, no que la arista esté permitida.

Ten en cuenta lo que no puede ver: no se cargan tus reglas personalizadas, plugins, almacén ni sandbox. Pasa `--timestamp` cuando las reglas dependan del tiempo. Los valores del contexto están ocultos a menos que añadas `--include-context`.

Si el contexto es correcto, el bloqueo es correcto: explica el requisito al usuario. Si no lo es, corrige el lugar donde tu aplicación obtiene ese dato. Editar el archivo de estado no cambia nada en tu backend.

## No se puede recuperar la sesión

La API responde a una sesión inexistente con HTTP `404`, código `EK-SESSION-001`. Puede significar un identificador mal escrito, otro entorno, una eliminación o una sesión retirada por el TTL del almacén. La caducidad explícita del motor tiene una respuesta HTTP 410 independiente (`EK-TIME-002`). Comprueba el código, el identificador de sesión y el entorno. Un `/healthz` correcto no demuestra que exista una sesión concreta.

Si se perdió la respuesta a `start` y nunca recibiste un identificador, la API suministrada no permite buscarlo por la referencia de negocio de tu aplicación. No supongas que el inicio falló; reconcilia el resultado mediante tus propios registros de integración.

## Un webhook no ha llegado

Sigue la cadena: ¿se publicó el lote de eventos aplazado después de guardar? ¿Está conectado el listener y coincide la suscripción? Con un dispatcher basado en colas, ¿ha procesado alguien la cola? ¿Ha comunicado el `failureObserver` del listener un `delivery_id`? Una petición que ha superado su timeout puede haberse recibido, así que reintenta con la misma identidad de entrega solo mediante un mecanismo de entrega controlado por tu aplicación y un receptor capaz de eliminar duplicados. No vuelvas a elegir la arista para reenviar una notificación.

Para consultar cada código, véase [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/).
