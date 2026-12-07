---
title: "Reglas personalizadas"
description: "Utiliza tu propio código para decidir si se puede recorrer una arista."
---

Cuando las reglas de contexto, historial y tiempo no son suficientes, una arista puede invocar un **handler** tuyo. En este ejemplo, un pedido solo puede seguir el recorrido «cajas completas» si su cantidad llena exactamente cajas de seis unidades.

Se necesitan tres cosas: el grafo identifica el handler, el factory registra su código fuente y un **controlador de sandbox** lo ejecuta.

## Ejemplo: cajas completas

Guarda [full-boxes.php](https://docs.execkernel.org/examples/guides/full-boxes.php) junto a `vendor/`. Es un grafo distinto del ejemplo de entrega, para que se vean con claridad los argumentos y el contexto del propio handler.

La condición identifica un handler registrado y proporciona el tamaño de la caja:

```json
{
  "edge_id": 10,
  "rule": "custom_rule",
  "params": {
    "handler": "full_boxes",
    "args": {"box_size": 6}
  }
}
```

El programa completo define el grafo, permite el nombre del handler durante la importación estricta y registra su código PHP con un controlador. El handler requiere al menos una caja completa y devuelve un booleano.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Importer\SchemaImporter;
use ExecKernel\Infrastructure\Sandbox\FiberTimeoutDriver;

$importer = new SchemaImporter(
    strict: true,
    allowedCustomHandlers: ['full_boxes'],
);

$graph = $importer->importJson([
    'graph_code' => 'boxes',
    'root_node_id' => 1,
    'default_lang' => 'en',
    'allowed_langs' => ['en'],
    'nodes' => [
        ['id' => 1],
        ['id' => 2, 'is_terminal' => true],
    ],
    'edges' => [['id' => 10, 'from' => 1, 'to' => 2]],
    'metadata' => [
        ['node_id' => 1, 'lang' => 'en', 'title' => 'Quantity'],
        ['node_id' => 2, 'lang' => 'en', 'title' => 'Accepted'],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'en', 'text' => 'Full boxes'],
    ],
    'conditions' => [[
        'edge_id' => 10,
        'rule' => 'custom_rule',
        'params' => [
            'handler' => 'full_boxes',
            'args' => ['box_size' => 6],
        ],
    ]],
]);

$engine = (new ExecKernelFactory())->build(
    customRules: [
        'full_boxes' => <<<'RULE'
            $quantity = $api->context->get("quantity");
            $size = $args["box_size"];
            return $quantity >= $size && $quantity % $size === 0;
            RULE,
    ],
    sandboxDriver: new FiberTimeoutDriver(),
);

foreach ([12, 10] as $quantity) {
    $session = $engine->start(
        $graph, 'en', new Context(['quantity' => $quantity]),
    );
    echo $quantity, ': ', $session->payload['edges'][0]['availability'], PHP_EOL;

    try {
        $result = $engine->choose($graph, $session->state, 10, 'en');
        echo $result->payload['title'], PHP_EOL;
    } catch (ForbiddenEdgeException $error) {
        echo $error->ekCode, ' / ', $error->reason, PHP_EOL;
    }
}
```

Ejecuta `php full-boxes.php`:

```text
12: pending
Accepted
10: pending
EK-SEC-NAV-002 / custom_rule_failed
```

El handler lee el contexto propuesto mediante `$api->context->get()` y recibe los `args` del grafo en `$args`. Utiliza entradas de confianza y validadas; incluir el nombre de un handler en la lista de permitidos no instala su código. Nunca registres código fuente proporcionado por un formulario.

La consulta previa no ejecuta este handler. Ambas cantidades aparecen como `pending`; cuando se intenta realizar una elección, el handler decide si se cumple la condición. Una condición integrada anterior de la misma arista puede bloquear la elección antes de ejecutar el handler.

## Elegir un controlador

Por defecto, el motor no tiene un límite de aceptación basado en el tiempo transcurrido para las reglas personalizadas. Un controlador puede tener su propio tiempo máximo de ejecución y, además, puedes configurar `PerformanceBudget::customRuleMaxMs` al construir el motor.

| Controlador | Límite de ejecución |
| --- | --- |
| `FiberTimeoutDriver` | Mismo proceso PHP; comprueba el tiempo transcurrido después de la ejecución. No puede interrumpir código PHP arbitrario. Utiliza solo código de confianza. |
| `PHPDisabledFunctionsDriver` | Subproceso PHP CLI supervisado, con restricciones de funciones, memoria y sistema de archivos. Ten en cuenta el tiempo de arranque del proceso. |
| `DockerIsolatedDriver` | Delega la ejecución en un comando o callable proporcionado. El aislamiento depende de esa implementación; la clase por sí sola no crea un contenedor aislado. |

Un timeout notificado por un controlador y un exceso del límite del motor son fallos distintos. Aumentar un límite no aumenta el otro. Consulta [Límites y circuit breakers](limits.md). Si necesitas un tipo de regla registrado en lugar de un handler de código fuente ejecutado en un sandbox, consulta [Reglas como plugins](https://docs.execkernel.org/es/extending/rule-plugins/).

## False no significa un fallo técnico

| Resultado | Excepción (código) |
| --- | --- |
| El handler devuelve `false` | `ForbiddenEdgeException` (`EK-SEC-NAV-002`) |
| Devuelve algo que no es un booleano | `SandboxInvalidReturnException` (`EK-RULE-022`) |
| Error de ejecución, código prohibido o timeout del controlador | `SandboxRuntimeException` (`EK-RULE-021`) |
| No hay ningún controlador configurado | `SandboxDriverUnavailableException` (`EK-FATAL-003`) |
| Se supera el límite de tiempo | `UserRuleTooSlowException` (`EK-PERF-002`) |

Solo el primer caso significa que los datos del usuario no cumplen los requisitos. Los demás son problemas técnicos y deben comunicarse como tales. Un límite general de reglas también puede producir `EK-RULE-004`, y el circuito del handler puede abrirse tras fallos de ejecución repetidos. Devolver un booleano normalmente elimina los fallos acumulados; no constituye un fallo por sí mismo.
