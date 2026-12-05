---
title: "Contexto, estado de sesión e historial"
description: "Comprende qué conserva una sesión y distingue los datos propuestos de un avance aceptado."
---

El **estado** de una sesión describe su progreso por un grafo. Incluye el nodo actual, el **contexto** utilizado para evaluar las elecciones y el **historial** de nodos y aristas recorridos. Cada parte responde a una pregunta distinta: dónde está la sesión, con qué datos cuenta el motor para decidir y cómo ha llegado hasta aquí.

Distinguir esas preguntas ayuda a tu aplicación a continuar el proceso correctamente. Un valor nuevo puede cambiar si una elección está permitida sin cambiar la posición actual de la sesión. Sólo una elección aceptada la desplaza por una arista.

## Leer el estado de una sesión

Retomamos el ejemplo del taller presentado en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/). Una persona ha elegido asistir de forma presencial y ha llegado al nodo `200`, donde puede seleccionar la sede de Valencia mediante la arista `201`. Para esta explicación, esa arista exige que el valor de contexto `placesAvailable` sea verdadero.

Este extracto muestra los campos del estado que nos interesan en ese paso:

```json
{
  "current_node": 200,
  "context": {
    "placesAvailable": false
  },
  "history": {
    "nodes": [100, 200],
    "edges": [101]
  }
}
```

El nodo actual indica que la sesión está en el paso de selección de sede. El contexto dice que no hay plazas, por lo que la elección de Valencia no cumple ahora su condición. El historial recoge cómo ha llegado la sesión: empezó en el nodo `100` y recorrió la arista `101` hasta el nodo `200`.

El contexto contiene los valores que se aportan a la ejecución. Una condición puede utilizar un booleano como `placesAvailable`, una cantidad u otro dato pertinente para decidir si se puede recorrer una arista. Tu aplicación obtiene esos valores y se los entrega al motor; sus nombres y su significado corresponden a tu proceso.

El historial tiene otra función. Registra el recorrido, incluido el nodo inicial. Puede ayudar a tu aplicación a mostrar los pasos realizados o a comprender cómo ha llegado una sesión a su posición actual. No conserva las versiones anteriores del contexto: el recorrido, por sí solo, no permite reconstruir todos los valores que han cambiado.

## Comprobar datos propuestos antes de elegir

Supongamos que tu aplicación vuelve a consultar la disponibilidad de la sede y ahora encuentra una plaza. Puede preguntar al motor qué opciones habría con `placesAvailable: true` antes de solicitar el avance.

Para esa evaluación, el motor combina los valores propuestos con el contexto existente. En este ejemplo, la condición de Valencia se cumple con el valor nuevo. El estado original sigue indicando el nodo `200`, `placesAvailable: false` y el historial `[100, 200]`. La consulta ha respondido a una pregunta sobre una elección posible; no la ha realizado.

![Estado actual en el nodo 200 con placesAvailable a false. Una consulta evalúa el valor true propuesto y muestra la arista 201 disponible, conservando el estado actual. Elegir la arista 201 con ese valor devuelve un estado nuevo en el nodo 300 y amplía el historial.](../../assets/concepts/cards-02b/context-proposal-es.svg)

Si tu aplicación decide continuar, aporta el valor nuevo junto con la elección de la arista `201`. El motor evalúa esa elección y, si la acepta, devuelve un estado nuevo con el contexto actualizado y el recorrido ampliado:

```json
{
  "current_node": 300,
  "context": {
    "placesAvailable": true
  },
  "history": {
    "nodes": [100, 200, 300],
    "edges": [101, 201]
  }
}
```

Los tres cambios corresponden al paso aceptado: la posición es ahora el terminal `300`, el contexto contiene el valor utilizado en la elección y el historial incorpora la arista y el destino.

Una consulta previa no guarda sus valores propuestos para una elección posterior. Si tu aplicación consulta con `placesAvailable: true` y después solicita la elección usando sólo el contexto original, el motor sigue recibiendo false y la rechaza. Los valores que quieras utilizar deben acompañar a la petición de avance.

## Conservar el estado resultante

Una operación aceptada devuelve un estado nuevo; no reescribe el objeto de estado original. Tu aplicación o su integración debe conservar el resultado para continuar desde la nueva posición. Si la elección se rechaza, el estado original sigue siendo el punto de partida.

[Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/) explica cuándo se guarda ese resultado y quién coordina la operación. Para conocer las llamadas con las que se aporta contexto desde una aplicación, consulta [Actualización del contexto](https://docs.execkernel.org/es/execution/context-updates/).
