---
title: "Replay y exportación de estado"
description: "Inspecciona una sesión y averigua si una solicitud anterior seguiría siendo aceptada por un grafo modificado."
---

Dos necesidades distintas: una pantalla de soporte que muestra **dónde está una sesión** y una investigación sobre **cómo ha llegado hasta allí**. Utilizan datos diferentes.

| | Exportación de estado | Traza de ejecución |
| --- | --- | --- |
| Se construye a partir de | Un grafo y un estado actual | Registros que tu aplicación capturó en cada paso |
| Responde a | Dónde está, qué recorrido ha seguido, contexto actual | Qué datos de entrada e instantes tuvo cada paso |
| Se puede reproducir | Solo como escenario con reloj fijo, recorrido y contexto necesarios | Sí, con evidencias válidas y completas |

## Exportar un estado

Reutiliza el grafo de entrega de [Tu primer grafo](../getting-started/first-graph.md) en `graphs/`. Guarda [export-delivery.php](https://docs.execkernel.org/examples/guides/export-delivery.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Application\StateExport\StateExporter;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

$engine = (new ExecKernelFactory())->build();
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

$export = (new StateExporter(engineVersion: '{{CORE_VERSION}}', sessionId: 'order-1'))->export($graph, $state, 'en');

echo 'node ', $export['current']['node_id'], PHP_EOL;
echo 'edges ', implode(',', $export['current']['available_edges']), PHP_EOL;
```

Ejecuta `php export-delivery.php`. La salida es:

```text
node 1
edges 10,20
```

Observa que la arista `20` aparece en la lista aunque la entrega no está disponible. **En una exportación, `available_edges` son las aristas salientes del nodo; no se evalúan las condiciones.** Para mostrar las opciones reales, utiliza el payload del motor.

## Capturar las elecciones

Para ver algo más que una sola transición, utilizaremos una solicitud de gastos: se introduce un importe, se revisa y se envía si es como máximo 150. El grafo registra las elecciones; tu aplicación decide qué acciones de negocio se realizan después.

Guarda [evidence-expense-graph.json](https://docs.execkernel.org/examples/guides/evidence-expense-graph.json), [capture-expense.php](https://docs.execkernel.org/examples/guides/capture-expense.php) y [replay-expense.php](https://docs.execkernel.org/examples/guides/replay-expense.php) junto a `vendor/`. El programa de captura ejecuta dos elecciones en instantes explícitos, primero con un importe de 180 y después con un importe propuesto de 120. Registra el estado inicial, las aristas seleccionadas, los cambios de contexto, los instantes de evaluación y los resultados de las condiciones.

```bash
php capture-expense.php > expense-evidence.json
php replay-expense.php
```

ExecKernel no mantiene automáticamente un archivo persistente de trazas. El primer script captura un ejemplo en memoria y lo serializa mediante `DebugReplayExporter`. En tu aplicación, registra las operaciones aceptadas y sus datos de entrada cuando se confirme el estado. Conserva la revisión del grafo que las produjo y protege los datos sensibles.

## Reproducir con otra revisión

El segundo script lee la traza completa capturada y crea un grafo de destino independiente, con un límite inferior de 100 y versión de grafo `1.1.0`. Ejecuta una reconstrucción estricta y una reevaluación comparativa.

Esta es la llamada de comparación de ese script; `$replay` es el motor de replay configurado, `$trace` es la traza completa capturada y los dos objetos de grafo son las definiciones histórica y de destino:

```php
$changed = $replay->replay(ReplayScenario::fromTrace(
    $trace,
    ReplayMode::REEVALUATION,
    target: $targetGraph,
    historicalGraph: $historicalGraph,
    engineVersion: '{{CORE_VERSION}}',
    allowSideEffects: false,
    allowWebhooks: false,
));
```

La versión que se pasa aquí identifica el entorno de ejecución de replay configurado, no la versión de compatibilidad del modelo del grafo. La traza original contiene su propia versión registrada.

![La solicitud de gastos registrada llegó al nodo 30 con importe 120 y límite 150. El nuevo límite de 100 rechaza la segunda elección y deja el nodo 20 con el importe anterior de 180.](https://docs.execkernel.org/docs-assets/guides/replay-divergence-es.svg)

| Comparación | Resultado |
| --- | --- |
| Estricta, definición histórica | Nodo final 30 |
| Reevaluación, destino sin cambios | Nodo final 30, sin divergencias |
| Reevaluación, límite 100 | Nodo final 20, `edge_blocked` |

En modo estricto, el replay reconstruye el recorrido registrado sin reevaluar las condiciones; con el grafo histórico, también puede comprobar la coherencia del grafo. Esto no demuestra que el registro original sea veraz.

La reevaluación utiliza las elecciones y los instantes registrados con condiciones integradas deterministas sobre el grafo de destino. No ejecuta listeners ni webhooks. Los tipos de regla no admitidos, incluido `custom_rule` en una arista seleccionada, se rechazan. La ausencia de divergencias significa coincidencia dentro del recorrido comparado, no equivalencia de todos los recorridos posibles.

## Inspeccionar parte de una traza

`DebugReplayExporter` puede generar una ventana de inspección. Es una vista de lectura, no una traza completa que puedas reproducir. Para centrarte en la segunda elección, pasa la **traza completa** a `ReplayScenario::fromTrace()` con los límites inclusivos `start: 1, end: 1`. El script incluye esta comparación parcial y reconstruye el estado y el historial anteriores.

Una exportación de estado normal no contiene los datos de entrada ni los instantes registrados en cada paso. Con una instantánea temporal fija y el recorrido completo, puede servir para un escenario hipotético explícito, pero no para demostrar una coincidencia histórica.

Consulta los [contratos de exportación de estado y replay](https://docs.execkernel.org/es/reference/state-export-replay/) para conocer los formatos, los campos obligatorios y los detalles de las divergencias.
