---
title: "Exportación de estado y evidencia histórica"
description: "Exporta una sesión para inspeccionarla, distingue su estado actual de la evidencia de ejecución registrada y selecciona una ventana de la traza sin perder su significado."
---

Una exportación de estado permite a tu aplicación inspeccionar dónde está una sesión, qué recorrido ha seguido y qué valores de contexto conserva ahora. Sirve para una pantalla de soporte, una descarga de diagnóstico o una comparación con otro estado guardado. Para explicar cómo cambiaron esos valores, tu aplicación necesita evidencia registrada mientras avanzaba la sesión.

Esta guía utiliza `StateExporter` para la instantánea y `DebugReplayExporter` para una traza registrada. Reciben datos distintos y responden a preguntas diferentes. Para guardar una sesión de modo que el motor pueda continuarla, utiliza la representación de persistencia descrita en [Serialización e integridad del estado](https://docs.execkernel.org/es/state/serialization-integrity/).

## Exportar la sesión que quieres inspeccionar

`StateExporter` recibe un `Graph` cargado, un `SessionState` y un idioma para los metadatos del nodo. Proporciona la definición que utiliza esa sesión, incluida su revisión: el exportador combina los datos de la sesión con información de ese grafo. Tu aplicación decide qué sesión exportar y dónde guardar o mostrar el resultado.

Considera una pequeña solicitud de gastos. La aplicación recoge un importe en el nodo `10`, pasa a una pantalla de revisión en el nodo `20` mediante la arista `101` y envía la solicitud mediante la `102` hasta el terminal `30`. Una condición `context_value` permite el envío cuando `amount <= 150`. El grafo decide si admite esa transición; tu aplicación se ocupa de la tramitación posterior de la solicitud.

El primer importe introducido es `180`. La sesión ha llegado a la pantalla de revisión, pero aún no se ha enviado. Con ese estado en `$state` y su definición cargada en `$graph`, expórtalo así:

```php
use ExecKernel\Application\StateExport\StateExporter;

$exporter = new StateExporter(
    engineVersion: '0.2.0',
    sessionId: 'expense-example',
);

$snapshot = $exporter->export($graph, $state, 'es');
$json = $exporter->exportAsJson($graph, $state, 'es');
```

`export()` devuelve un array; `exportAsJson()` devuelve su representación JSON. El parámetro opcional `sessionId` asocia la descarga con la clave de sesión de tu aplicación. `engineVersion` es una etiqueta que tu aplicación proporciona para identificar el runtime utilizado; el exportador no averigua esa versión por sí mismo.

La parte relevante de esta instantánea es:

```json
{
  "current": {
    "node_id": 20,
    "is_terminal": false,
    "available_edges": [102]
  },
  "history": {
    "visited_nodes": [10, 20],
    "used_edges": [101]
  },
  "context": {
    "values": {
      "amount": 180
    }
  }
}
```

`current` describe el nodo actual, `history` conserva los identificadores ordenados de nodos y aristas, y `context.values` contiene el contexto actual. La exportación completa también incluye la identidad del grafo, la versión del formato, la clave de sesión opcional, las etiquetas de versión aplicables y los metadatos del nodo actual en el idioma resuelto.

**En una exportación de estado, `available_edges` enumera las aristas que salen del nodo actual en el grafo. No evalúa sus condiciones.** Por eso aparece la arista `102` aunque `180 <= 150` sea falso. En la vista real del runtime de este ejemplo, esa arista está `blocked`. Utiliza el payload del motor cuando tu aplicación necesite presentar las opciones actuales; [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) explica esa vista y la comprobación que se realiza al elegir.

## Saber qué historia contiene la instantánea

La persona corrige ahora el importe a `120` y envía la solicitud. La exportación final contiene el nodo `30`, el recorrido `[10, 20, 30]`, las aristas `[101, 102]` y el valor actual `amount: 120`.

Ese contexto final no revela el valor anterior `180`. El recorrido visitado tampoco permite saber por sí solo cuándo ocurrió cada transición ni qué resultados de reglas se observaron. Esos hechos deben haberse registrado por separado.

| Pregunta de tu aplicación | Exportación de estado | Traza de ejecución registrada |
| --- | --- | --- |
| ¿Dónde está la sesión ahora? | Nodo actual, indicador de terminal y contexto actual. | El estado final registrado, si existe y es coherente con los pasos. |
| ¿Qué nodos y aristas se recorrieron? | Identificadores ordenados del historial. | El mismo recorrido, con registros individuales de cada paso. |
| ¿Qué contenía `amount` antes del envío? | Sólo el valor en el momento exportado. | Contexto inicial y cambios registrados en cada paso. |
| ¿Cuándo se eligió la arista `102`? | No puede recuperarse sólo a partir del recorrido. | El timestamp registrado para ese paso. |
| ¿Qué condiciones se evaluaron y qué devolvieron? | No incluye resultados de reglas por paso. | Los resultados que se hayan conservado en `evaluated_conditions`. |

`StateExporter` puede incluir un `timeline`, un `timeSnapshot` o un `contextPolicy` proporcionados a su constructor. Son datos adicionales que tu aplicación ya tiene; pasarlos no reconstruye una historia que falta. Por ejemplo, una línea temporal debe proceder de eventos registrados, y un reloj proporcionado debe identificarse según lo que represente.

## Capturar la evidencia junto a la operación

Una traza de replay combina un estado inicial con una lista ordenada de transiciones. Cada transición registra su nodo de partida, la arista elegida, el nodo resultante, los cambios de contexto de entrada, el timestamp, la disponibilidad observada y las condiciones evaluadas. Tu aplicación compone y conserva ese registro mientras todavía dispone de las entradas y los resultados de la operación.

El descargable utiliza una pequeña captura en memoria. Antes de cada navegación prepara el contexto candidato y observa la disponibilidad de las aristas en el timestamp explícito. Cuando la navegación termina correctamente, lee `Navigator::lastConditionEvaluationTrace()` y añade los cambios de entrada reales y el nodo resultante. En una aplicación con persistencia, coordina ese registro con la confirmación de la escritura de la sesión para que la traza describa el avance que tu aplicación aceptó. `DebugReplayExporter` no realiza esa captura ni proporciona un servicio de historial duradero.

Este es un extracto de la segunda transición capturada:

```json
{
  "step_number": 1,
  "node_before": 20,
  "node_after": 30,
  "selected_edge": 102,
  "available_edges": [102],
  "context_diff": {
    "amount": 120
  },
  "timestamp": 1700000010,
  "evaluated_conditions": [
    {
      "edge_id": 102,
      "rule": "context_value",
      "result": true
    }
  ]
}
```

Los pasos se numeran desde cero. `context_diff` registra la actualización proporcionada para esta elección: `amount` pasa a `120` antes de evaluar la arista `102`. En esta traza, `available_edges` es una observación capturada para ese contexto candidato y ese instante, a diferencia de la lista de aristas salientes de `StateExporter`. El resultado de la regla indica que la evaluación real de la condición permitió el paso. La [traza completa](../../examples/state/evidence-trace.json) también conserva sus parámetros de entrada y el valor observado.

El timestamp inicial es `1700000000`; las dos transiciones ocurrieron cinco y diez segundos después según el reloj explícito del ejemplo. Esos tiempos proceden de las operaciones utilizadas para producir la traza. No se han deducido de la sesión final.

## Validar una traza y seleccionar una ventana de inspección

Utiliza `DebugReplayExporter` cuando ya tengas la traza registrada como array:

```php
use ExecKernel\Replay\DebugReplayExporter;

$recorded = json_decode(
    file_get_contents(__DIR__ . '/evidence-trace.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);

$debug = new DebugReplayExporter();
$full = $debug->export($recorded);
$window = $debug->export($recorded, step: 1);
```

El exportador valida el registro completo antes de devolver cualquiera de los dos resultados. Comprueba el orden de los pasos, la continuidad entre nodos, la evidencia requerida y la coherencia con el estado final registrado. Los timestamps absolutos se normalizan a segundos desde epoch. No vuelve a ejecutar las condiciones ni demuestra que el registro proporcionado sea auténtico.

`$full['export_scope']` vale `full_trace`. La vista seleccionada lleva esta información:

```json
{
  "export_scope": "inspection_window",
  "window": {
    "start_step": 1,
    "end_step": 1,
    "source_step_count": 2
  }
}
```

La ventana contiene sólo el paso solicitado, pero conserva la información inicial y final de la traza original. Sirve para mostrar una parte concreta de un registro de diagnóstico. **No es una traza ejecutable independiente:** el primer paso omitido estableció el contexto y el historial con los que comenzó el segundo. Para reproducir un tramo, proporciona la traza completa a `ReplayScenario::fromTrace()` y selecciona allí el rango, como muestra [Replay determinista, comparativo y parcial](https://docs.execkernel.org/es/state/replay/).

Conserva la evidencia completa para esa operación. Si tu aplicación necesita compartir una vista de diagnóstico más pequeña o con datos ocultos, guarda el original por separado e identifica la vista como tal; eliminar valores de contexto o pasos puede impedir la reconstrucción histórica.

## Utilizar el ejemplo completo

El [grafo de gastos](../../examples/state/evidence-expense-graph.json) y [evidence-example.php](../../examples/state/evidence-example.php) producen las instantáneas, la traza completa y la ventana de inspección descritas. Coloca ambos archivos en la raíz de un proyecto PHP que ya utilice ExecKernel, junto a su directorio `vendor/`. El script carga `vendor/autoload.php` desde esa raíz.

`php evidence-example.php es` imprime los cuatro artefactos y la disponibilidad del runtime antes de confirmar. También puedes inspeccionar directamente la [exportación final de estado](../../examples/state/evidence-state-export.json) y la [traza completa de ejecución](../../examples/state/evidence-trace.json) generadas. Compara cómo tratan `amount`: la exportación final conserva `120`, mientras que la traza conserva la secuencia `0`, `180`, `120` y los instantes en los que se utilizaron las dos actualizaciones.
