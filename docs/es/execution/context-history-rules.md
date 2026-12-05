---
title: "Reglas basadas en contexto e historial"
description: "Haz que una opción dependa de los datos actuales de tu aplicación, de un paso visitado o de una elección ya registrada en la sesión."
---

Una regla puede hacer que una arista esté disponible porque un valor sea verdadero ahora, porque la sesión ya haya llegado a un nodo concreto o porque haya seguido un recorrido determinado. Son requisitos que responden a preguntas distintas. Elegir el adecuado permite que tu aplicación ofrezca el siguiente paso por el motivo que realmente exige tu proceso.

Esta guía aplica la distinción presentada en [Contexto, estado de sesión e historial](../concepts/context-state-history.md): el contexto contiene los valores suministrados al motor y el historial registra las aristas aceptadas y los nodos visitados. Las reglas predefinidas `context_value`, `visited_node` y `selected_edge` permiten que un grafo utilice esas dos fuentes de información.

## Parte de datos que tu aplicación pueda justificar

Utiliza el contexto para un hecho que pueda cambiar con independencia del recorrido. Tu aplicación puede validar un formulario, leer una configuración actual de la cuenta o comprobar si existen los adjuntos necesarios, y después suministrar el resultado bajo una clave que exprese su significado. El motor evalúa el valor que recibe; esas comprobaciones corresponden a tu aplicación.

En este ejemplo, `readyToSend` es un booleano que tu aplicación establece después de validar una solicitud de soporte. Que un campo enviado desde el navegador afirme que la solicitud está preparada no constituye esa validación. Obtén el valor en la parte de tu aplicación responsable de aceptar los datos y conserva en la sesión sólo la información que necesita la regla.

El grafo del ejemplo prepara la solicitud. Llegar a su nodo final devuelve un resultado que tu aplicación puede mostrar; enviar la solicitud sigue siendo una acción de la aplicación.

## Dos recorridos pueden llegar al mismo paso

En el nodo raíz `10`, la persona elige comprobaciones guiadas o rápidas. El recorrido guiado toma la arista `201` hasta el nodo de orientación `15` y después la `206` hasta el nodo `20`, que contiene la lista de comprobación. El recorrido rápido toma la arista `202` directamente hasta esa misma lista. La arista `203` regresa desde la lista a las opciones del nodo `10`.

![Dos recorridos desde las opciones del nodo 10 llegan a la lista de comprobación del nodo 20: las aristas guiadas 201 y 206 pasan por el nodo 15, mientras que la rápida 202 llega directamente. Ambos regresan por la arista 203. Visitar el nodo 20 registra cualquiera de los recorridos; haber elegido la arista 201 identifica el guiado.](../../assets/execution/cards-04/history-rules-es.svg)

De vuelta en las opciones, la arista `204` termina la preparación en el terminal `30` cuando la solicitud está preparada y la sesión ha visitado la lista. La arista `205` ofrece un resumen guiado en el terminal `40` sólo si se utilizó el recorrido guiado. Son dos finales distintos de este ejemplo.

El [grafo JSON completo](../../examples/execution/history-review.json) incluye los recorridos, las etiquetas traducidas y el contenido de los terminales. Los siguientes fragmentos explican sus reglas; puedes seguir las decisiones sin ejecutar el grafo.

## Combina un valor actual con un paso visitado

Estas dos entradas del array `conditions` del grafo pertenecen a la arista `204`:

```json
[
  {
    "edge_id": 204,
    "rule": "context_value",
    "params": {
      "key": "readyToSend",
      "operator": "==",
      "value": true
    }
  },
  {
    "edge_id": 204,
    "rule": "visited_node",
    "params": {
      "node_id": 20,
      "must_be_visited": true
    }
  }
]
```

La primera entrada lee la clave exacta `readyToSend` del contexto. Aunque el operador se escribe `==`, esta regla compara los valores de forma estricta: coincide el booleano `true`, pero no la cadena `"true"` ni el número `1`. Si falta la clave, la condición de igualdad también falla. Suministra un valor del tipo que espera tu definición.

La segunda entrada pregunta si el nodo `20` aparece en el historial de nodos de la sesión. Se cumple después de llegar a la lista por cualquiera de los recorridos y sigue cumpliéndose cuando la sesión vuelve al nodo `10`. No significa «el nodo actual es el 20» ni «la persona completó todos los elementos de la lista». Esto último es un hecho que debe establecer tu aplicación, representado aquí mediante `readyToSend`.

Las condiciones asociadas a una misma arista se combinan con **AND**. La arista `204` exige que se cumplan ambas: tener preparada la solicitud no permite saltarse la lista, y visitar la lista no convierte por sí solo la solicitud en una solicitud preparada. El evaluador comprueba las condiciones en orden y se detiene cuando una bloquea la arista.

Para aceptar varios valores de un mismo campo, una regla `context_value` puede comprobar la pertenencia a una lista. Por ejemplo, un proceso que admite los niveles de servicio `standard` o `priority` puede utilizar estos parámetros:

```json
{
  "key": "serviceLevel",
  "operator": "in",
  "value": ["standard", "priority"]
}
```

Con el contexto `{"serviceLevel": "priority"}`, esa regla se cumple; con `{"serviceLevel": "basic"}`, falla. Aquí `value` es la lista de valores admitidos y el contexto proporciona el valor que se busca en ella. La pertenencia también distingue los tipos de forma estricta. Añadir dos condiciones de igualdad para los dos niveles exigiría ambas igualdades, en vez de expresar esta alternativa.

## Pregunta qué recorrido siguió la sesión

Un nodo visitado no siempre identifica la elección que llevó hasta él. En este grafo, ambos recorridos alcanzan el nodo `20`, pero sólo el guiado utiliza la arista `201`. Por eso la arista `205`, que abre el resumen guiado, utiliza esta condición:

```json
{
  "edge_id": 205,
  "rule": "selected_edge",
  "params": {
    "edge_id": 201,
    "must_be_used": true
  }
}
```

El `edge_id` exterior asocia la condición a la elección que se está evaluando, la `205`. El `edge_id` dentro de `params` identifica la elección anterior que se busca en el historial, la `201`. Distinguir esos papeles resulta especialmente útil cuando la regla consulta otra parte de un grafo más grande.

`selected_edge` significa «esta arista ya se ha aceptado en esta sesión». No se refiere a una opción resaltada en la interfaz ni a la elección que se está solicitando ahora. Las condiciones se evalúan antes de añadir al historial la arista solicitada y su destino. Por eso, exigir que una arista todavía sin utilizar ya se haya elegido a sí misma bloquearía su primer uso.

Las dos reglas de historial comprueban la presencia en cualquier punto del historial conservado. No comprueban cuánto tiempo hace que ocurrió algo, cuántas veces aparece un nodo ni el orden de dos acontecimientos. La raíz inicial ya cuenta como nodo visitado.

Los indicadores booleanos también permiten exigir ausencia. Por ejemplo, el recorrido rápido `202` sólo se permite mientras no se haya elegido el guiado:

```json
{
  "edge_id": 202,
  "rule": "selected_edge",
  "params": {
    "edge_id": 201,
    "must_be_used": false
  }
}
```

El grafo completo aplica la regla inversa a la arista `201`, comprobando que no se haya utilizado la `202`. Así, las comprobaciones guiadas y rápidas son alternativas dentro de una sesión. Volver a las opciones no ofrece cambiar al otro recorrido. El recorrido ya utilizado también está sujeto a la [protección contra ciclos](cycle-protection.md), que impide volver a utilizar una misma arista.

Utiliza identificadores enteros y booleanos reales en estos parámetros. Omitir `must_be_visited` o `must_be_used` equivale a `true`; escribir el indicador expresamente puede facilitar la lectura del requisito.

## Interpreta las opciones desde tu aplicación

La tabla muestra las dos opciones finales en el nodo `10`. «Disponible» significa que sus reglas y las demás comprobaciones de navegación se cumplen con las entradas indicadas.

| Situación en el nodo `10` | `readyToSend` utilizado al evaluar | Terminar la preparación, `204` | Resumen guiado, `205` |
| --- | --- | --- | --- |
| Sesión nueva, sin recorrido previo | `false` | Bloqueada: solicitud sin preparar | Bloqueada: no hay recorrido guiado |
| Sesión nueva, sin recorrido previo | `true` | Bloqueada: lista sin visitar | Bloqueada: no hay recorrido guiado |
| Regreso por las comprobaciones rápidas, `202`, `203` | `true` | Disponible | Bloqueada: no se utilizó la `201` |
| Regreso por las comprobaciones guiadas, `201`, `206`, `203` | `false` | Bloqueada: solicitud sin preparar | Disponible |
| Mismo historial guiado, con datos validados y preparados | `true` | Disponible | Disponible |

Tu aplicación recibe las aristas con su disponibilidad en el payload del nodo. Puede explicar por qué la preparación sigue incompleta u ofrecer el resumen guiado porque el recorrido anterior lo hace pertinente. Debe solicitar al motor la arista elegida, para que vuelva a evaluar la elección. [Evaluación de condiciones y disponibilidad de aristas](condition-evaluation.md) explica esa relación entre las opciones mostradas y el avance efectivo.

## Suministra el dato actual al elegir

Supongamos que la sesión ha regresado por el recorrido guiado. Su contexto todavía contiene `readyToSend: false`, pero tu aplicación acaba de validar la solicitud. En este fragmento PHP, `$engine` es el motor core configurado, `$graph` es el grafo JSON cargado, `$state` es esa sesión de vuelta en las opciones y `$lang` es el idioma de presentación elegido:

```php
use ExecKernel\Domain\Session\Context;

$result = $engine->choose(
    $graph,
    $state,
    204,
    $lang,
    contextUpdates: new Context(['readyToSend' => true]),
);

$state = $result->state;
$payload = $result->payload;
```

El motor evalúa la arista `204` con el valor propuesto y el historial existente. La condición de contexto encuentra `true`; la de historial encuentra el nodo `20`. Al aceptar la elección, el estado devuelto queda en el terminal `30`, con `readyToSend: true` y este recorrido:

```json
{
  "nodes": [10, 15, 20, 10, 30],
  "edges": [201, 206, 203, 204]
}
```

El payload tiene tipo `terminal` y el contenido «Solicitud preparada». Tu aplicación puede mostrar ese resultado y ofrecer su acción de envío. Conserva el estado devuelto para continuar gestionando la sesión.

También puedes consultar las opciones con valores propuestos antes de avanzar. Como explica [Actualizaciones de contexto y valores candidatos](context-updates.md), esa consulta no guarda la propuesta: vuelve a suministrar los valores previstos en `choose()`. Si se rechaza una elección, ni el contexto propuesto ni el recorrido intentado pasan a formar parte de un paso aceptado.

El [ejemplo PHP completo](../../examples/execution/history-review.php) carga el grafo, sigue ambos recorridos en sesiones distintas, compara las opciones resultantes y termina la sesión guiada. Presupone el autoloader del core instalado y el JSON junto al script; fija el reloj para poder comparar sus observaciones.

Utiliza las reglas de historial para expresar requisitos sobre el propio recorrido. Mantén la autorización, la validación de datos y la evidencia del trabajo real en la lógica de aplicación que se ocupa de ellos. La [referencia de reglas predefinidas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) desarrolla los demás operadores y contratos de parámetros.
