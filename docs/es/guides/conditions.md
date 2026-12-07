---
title: "Condiciones y disponibilidad"
description: "Controla qué aristas pueden recorrerse y cómo explicarlo en tu interfaz."
---

En el [grafo de entrega](../getting-started/first-graph.md), la entrega a domicilio solo está disponible cuando la aplicación proporciona `delivery_available: true`. Mediante las condiciones, un grafo expresa «este camino solo está abierto si...». Cada condición está vinculada a una arista y, cuando una arista tiene varias, todas deben cumplirse.

## Qué recibe tu interfaz

Como vimos al [consultar previamente una sesión](sessions-and-context.md), cada arista saliente de un payload de nodo informa de su disponibilidad, para que puedas decidir qué mostrar antes de que el usuario pulse:

| `availability` | `enabled` | Significado |
| --- | --- | --- |
| `available` | `true` | Se han superado las comprobaciones de la consulta previa |
| `blocked` | `false` | Algo impide recorrerla; consulta `disabled_reason` |
| `pending` | `true` | La decisión se aplaza, normalmente hasta una regla personalizada que se ejecuta al elegir |

Observa que las aristas `pending` también tienen `enabled`: ofrecer la posibilidad de intentarlo no equivale a confirmarlo. Un problema técnico o un ciclo también pueden bloquear una arista. Incluso una arista `available` se comprueba de nuevo al elegirla, porque los datos o el tiempo pueden haber cambiado. Utiliza el payload como indicación y el resultado de `choose()` como respuesta definitiva.

## Reglas sobre los datos

`context_value` compara un valor del contexto. Supongamos que la opción de entrega requiere además un servicio estándar o prioritario. Añade una segunda condición a la arista `20`:

```json
{
  "edge_id": 20,
  "rule": "context_value",
  "params": {
    "key": "service_level",
    "operator": "in",
    "value": ["standard", "priority"]
  }
}
```

Ambas condiciones deben cumplirse. Las comparaciones son estrictas respecto a los tipos y una clave ausente no satisface una igualdad. Proporciona valores de confianza desde tu aplicación al elegir la arista, no los datos del formulario sin validar. Consulta [Sesiones y contexto](sessions-and-context.md) para ver cómo se combinan los valores propuestos.

## Reglas sobre el recorrido

A veces lo que importa es por dónde ha pasado la sesión. Imagina un proceso de preparación en el que el usuario debe visitar una lista de comprobación antes de terminar. `visited_node` recibe un `node_id` y `selected_edge` recibe el `edge_id` de una elección anterior. Sus indicadores, `must_be_visited` y `must_be_used`, valen `true` por defecto; establécelos en `false` para exigir que no aparezcan.

Estas reglas solo comprueban la presencia, no el orden ni el número de veces. El nodo raíz cuenta como visitado y la arista que se está solicitando todavía no forma parte del historial.

Prueba [history-review.json](https://docs.execkernel.org/examples/guides/history-review.json) con [history-review.php](https://docs.execkernel.org/examples/guides/history-review.php). Guarda ambos junto a `vendor/` y ejecuta `php history-review.php`. El ejemplo de preparación de solicitudes compara el recorrido guiado con el rápido: terminar requiere haber visitado el nodo `20` de la lista de comprobación, mientras que el resumen de la guía requiere haber recorrido la arista `201`. Ambos recorridos pueden visitar la lista; solo uno tiene esa arista en su historial.

Como criterio general, utiliza el contexto para datos que pueden cambiar y el historial para requisitos sobre el recorrido. Validar las entradas y autorizar a los usuarios sigue siendo responsabilidad de tu aplicación.

Consulta los [parámetros de las reglas integradas](https://docs.execkernel.org/es/reference/rules-condition-parameters/) para conocer todos los operadores. A continuación, explora las [condiciones temporales](time-conditions.md), los [ciclos](cycles.md) y los [errores](errors.md).
