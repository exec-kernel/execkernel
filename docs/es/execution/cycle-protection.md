---
title: "Detección y protección contra ciclos"
description: "Comprende cuándo se permite regresar a un nodo, por qué no se puede reutilizar una arista y cómo debe responder tu aplicación al rechazo."
---

Un grafo contiene un ciclo cuando un recorrido puede regresar a un nodo por el que ya ha pasado. Un proceso útil puede necesitar ese regreso: una persona consulta unas indicaciones, comprueba sus datos y vuelve a las opciones disponibles. ExecKernel permite ciclos entre nodos distintos cuando el grafo cumple sus requisitos estructurales.

Durante una sesión, el motor aplica una protección más concreta: **una arista ya registrada en el historial de esa sesión no se puede volver a recorrer**. Regresar a un nodo mediante aristas todavía sin utilizar puede funcionar. Intentar una arista anterior por segunda vez se rechaza. Esta distinción permite que tu aplicación ofrezca un regreso sin convertir ese recorrido en un bucle repetible indefinidamente.

## Sigue un regreso permitido

Vamos a retomar el grafo de preparación de solicitudes presentado en [Reglas basadas en contexto e historial](context-history-rules.md). El nodo raíz `10` ofrece las opciones de preparación. La arista `201` lleva a las indicaciones del nodo `15`; la `206` continúa hasta la lista de comprobación del nodo `20`; la `203` regresa a las opciones del nodo `10`. La arista `204` ofrece una salida al terminal `30`, siempre que se haya visitado la lista y tu aplicación suministre `readyToSend: true`.

La figura muestra la parte de ese grafo necesaria para entender el regreso y la salida. Se omiten el recorrido rápido y el final con resumen guiado del grafo completo.

![Un circuito permitido utiliza las aristas 201, 206 y 203 para regresar desde el nodo 10, pasando por las indicaciones del 15 y la lista del 20, al nodo 10. Intentar otra vez la arista 201 se bloquea porque ya está en el historial. La arista 204, sin utilizar, todavía permite llegar al terminal 30 cuando se cumplen sus condiciones.](../../assets/execution/cards-04/cycle-protection-es.svg)

Esto sucede cuando tu aplicación solicita las tres aristas en orden:

| Elección | Posición después de aceptarla | Por qué la permite la protección contra ciclos |
| --- | --- | --- |
| `201` | Indicaciones, nodo `15` | Todavía no se ha utilizado la arista `201`. |
| `206` | Lista de comprobación, nodo `20` | Todavía no se ha utilizado la arista `206`. |
| `203` | Opciones, nodo `10` | Todavía no se ha utilizado la arista `203`, aunque el nodo `10` ya se visitó al inicio. |

Después del regreso, el historial relevante es:

```json
{
  "nodes": [10, 15, 20, 10],
  "edges": [201, 206, 203]
}
```

El nodo `10` aparece dos veces. Ninguna arista aparece dos veces. `CycleBreaker` consulta el historial de aristas, de modo que repetir ese nodo no provoca un rechazo.

## Tomar otra vez la misma arista es una operación distinta

En el nodo `10`, volver a solicitar la arista `201` reutilizaría la primera arista del recorrido. Su otra condición sigue cumpliéndose en esta sesión, pero `CycleBreaker` encuentra la `201` en el historial y rechaza el avance.

El payload normal del nodo ya describe esta elección como bloqueada. Estos son los campos relevantes de la arista `201`:

```json
{
  "id": 201,
  "enabled": false,
  "disabled_reason": "cycle_blocked",
  "availability": "blocked"
}
```

Tu aplicación puede desactivar la elección o explicar su estado a partir de ese resultado. Una petición directa sigue protegida aunque una pantalla antigua todavía ofrezca la opción.

En una integración PHP local, la elección rechazada lanza `CycleBreakerViolationException`. En el siguiente fragmento, `$engine` es el motor core configurado, `$graph` es el grafo de preparación de solicitudes cargado, `$state` es el estado posterior a `201`, `206`, `203`, todavía con `readyToSend: false`, y `$lang` es el idioma elegido:

```php
use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\CycleBreakerViolationException;

try {
    $state = $engine->choose(
        $graph,
        $state,
        201,
        $lang,
        contextUpdates: new Context(['readyToSend' => true]),
    )->state;
} catch (CycleBreakerViolationException $error) {
    $rejection = [
        'ek_code' => $error->ekCode,
        'edge_id' => $error->context['edge_id'],
    ];
    $payload = $engine->getPayload($graph, $state, $lang);
}
```

Los datos del rechazo son:

```json
{
  "ek_code": "EK-SEC-CYC-001",
  "edge_id": 201
}
```

El estado original permanece en el nodo `10`, con las aristas `[201, 206, 203]`. La actualización propuesta tampoco se acepta: `readyToSend` sigue siendo `false`. Tu aplicación puede conservar ese estado, explicar que el recorrido ya se utilizó y mostrar las opciones actuales. Repetir la misma petición con las mismas entradas encontrará la misma protección.

Otra arista todavía sin utilizar puede seguir siendo válida. En este ejemplo, elegir la `204` con el valor validado `readyToSend: true` funciona y devuelve el terminal «Solicitud preparada». El motor añade la `204` y el nodo `30` al historial; no elimina el circuito anterior.

El [ejemplo PHP completo](../../examples/execution/cycle-protection.php), junto con el [grafo JSON](../../examples/execution/history-review.json), recorre el regreso permitido, recoge este rechazo y después utiliza la salida válida. Presupone el autoloader del core instalado y el JSON junto al script, y fija el reloj para obtener una observación reproducible.

## Un ciclo estructural también necesita una salida

La protección contra ciclos actúa sobre una sesión. La validación del grafo responde a una pregunta anterior: si la definición tiene una estructura que el motor pueda ejecutar.

Todos los nodos deben ser accesibles desde la raíz y disponer de un camino estructural hasta un terminal. Un nodo no terminal necesita una arista saliente y un terminal no tiene aristas salientes. Un ciclo entre varios nodos puede cumplir estos requisitos porque alguna salida conduce a un terminal. Un circuito cerrado sin ese camino no puede cumplirlos.

Un bucle directo es otro caso inválido: una arista cuyo origen y destino sean el mismo nodo se rechaza al construir o cargar el grafo. Añadir una salida a un terminal no convierte ese bucle directo en válido.

| Definición | Resultado estructural |
| --- | --- |
| Varios nodos distintos forman un ciclo, con un camino desde cada nodo hasta un terminal | El ciclo por sí mismo no invalida el grafo. Los demás requisitos de validación siguen aplicándose. |
| Una parte accesible del grafo no tiene camino hasta un terminal | Se rechaza con el código de validación subyacente `EK-GRAPH-051`. |
| Una arista empieza y termina en el mismo nodo | Se rechaza con el código de validación subyacente `EK-GRAPH-031`. |

Cuando estas definiciones se rechazan mediante `JsonGraphLoader`, el error principal es `EK-SEC-LOD-001`; su campo `validation_ek_code` conserva el código de validación subyacente de la tabla. [Validación de grafos y diagnóstico](../graphs/validation-diagnostics.md) explica cómo utilizar esa distinción al corregir una definición.

Un camino estructural no tiene en cuenta el contexto actual ni las elecciones anteriores de la sesión. Por tanto, que un grafo sea válido no garantiza que todas sus sesiones tengan una salida disponible en todo momento. Una condición puede bloquearla o una arista necesaria puede haberse utilizado ya. Comprueba los estados de regreso que tu aplicación puede alcanzar, incluidos su contexto e historial.

El grafo de preparación de solicitudes trata los recorridos guiado y rápido como alternativas dentro de una sesión. Así evita ofrecer una segunda visita a la lista común cuando su arista de regreso `203` ya se ha utilizado. Es una decisión de diseño del grafo expresada mediante condiciones; la protección contra ciclos sigue encargándose de rechazar cualquier arista repetida.

## Conserva el sentido del recorrido y de los límites

La protección depende de un historial completo y fiable. La política de historial predeterminada del motor conserva las aristas anteriores, también en recorridos largos. Al guardar y restaurar una sesión, se debe conservar ese historial. Eliminar entradas antiguas para hacer disponible una arista también elimina la información que utilizan las reglas de historial y la protección contra ciclos.

Un límite opcional de profundidad cumple otra función. `FlowSecurityPolicy::maxDepth` cuenta las aristas aceptadas y puede detener una sesión después del número de transiciones elegido, aunque todas las aristas sean nuevas. Su valor predeterminado es `null`, por lo que esa política no impone un máximo de profundidad mientras tu aplicación no lo configure. Una política de rechazo del historial es otro límite posible: detiene su crecimiento en lugar de olvidar elecciones anteriores en silencio. [Presupuestos de ejecución y circuit breakers](budgets-circuit-breakers.md) explica esos controles.

Diseña un regreso pensando en lo que la persona debe poder hacer al volver. Proporciona una salida utilizable para el estado correspondiente y representa una segunda revisión finita con sus pasos y aristas previstos. Una petición a `choose()` sigue intentando una sola transición; la existencia de un ciclo no hace que el motor lo recorra automáticamente.

Ante una navegación rechazada, conserva el último estado aceptado y utiliza el motivo recibido para decidir la siguiente acción. [Transiciones rechazadas y recuperación de errores](rejections-recovery.md) desarrolla esa recuperación y distingue un rechazo de navegación confirmado de una persistencia incierta.
