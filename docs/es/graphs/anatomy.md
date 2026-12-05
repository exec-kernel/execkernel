---
title: "Anatomía de un grafo"
description: "Lee una definición de grafo relacionando sus nodos, elecciones, condiciones y datos de presentación con el proceso que ofrece tu aplicación."
---

Una **definición de grafo** describe los pasos de un proceso, las elecciones que los conectan y la información asociada a cada posición. Tu aplicación entrega esa definición a ExecKernel, aporta los datos necesarios para decidir y utiliza el payload devuelto para presentar el paso actual o el resultado.

La definición pertenece al proceso. Cada sesión tiene su propio progreso por ella, como explica [Contexto, estado de sesión e historial](https://docs.execkernel.org/es/concepts/context-state-history/). Varias personas pueden utilizar el mismo grafo y realizar elecciones distintas.

## Un proceso pequeño que podemos leer

Pensemos en una aplicación que ofrece dos formas de aprender: leer una guía o practicar en el navegador. La elección empieza en el nodo `10`. La arista `101` selecciona la guía y termina en el nodo `20`; la arista `102` selecciona la práctica y termina en el nodo `30`.

La opción de práctica tiene una condición: la aplicación debe aportar `practiceEnabled: true` en el contexto de la sesión. La guía sigue disponible en ambos casos. Al terminar, la aplicación recibe información para presentar la guía o abrir el destino de práctica.

![El grafo learning-path empieza en el nodo 10. La arista 101 lleva al terminal 20, que proporciona contenido y una URL para la guía. La arista 102 exige practiceEnabled true y lleva al terminal 30, que proporciona un destino de redirección para la aplicación.](../../assets/graphs/cards-03/learning-path-es.svg)

Los bloques siguientes son extractos de la [definición completa learning-path](../../examples/graphs/learning-path.json). Separan las partes que estamos leyendo; el archivo completo las reúne y contiene registros de presentación en inglés y español.

## Identidad y navegación

La primera parte da nombre al grafo y declara su estructura:

```json
{
  "graph_code": "learning-path",
  "root_node_id": 10,
  "nodes": [
    { "id": 10 },
    { "id": 20, "is_terminal": true },
    { "id": 30, "is_terminal": true }
  ],
  "edges": [
    { "id": 101, "from": 10, "to": 20 },
    { "id": 102, "from": 10, "to": 30 }
  ]
}
```

`graph_code` identifica el grafo. Tu aplicación puede utilizarlo para seleccionar esta definición al cargar grafos desde un repositorio. `root_node_id` identifica el nodo donde empieza una sesión nueva.

Cada nodo tiene un `id` entero. La raíz es un nodo ordinario seleccionado mediante `root_node_id`; no necesita un tipo de nodo distinto. Los otros dos nodos declaran `is_terminal: true`, por lo que llegar a cualquiera de ellos termina la navegación.

Una arista también tiene su propio ID. Sus campos `from` y `to` hacen referencia a IDs de nodos existentes. Así, la aplicación dispone de un valor estable que enviar al elegir: solicitar la arista `101` pide recorrer la conexión de `10` a `20`. Cambiar el texto de un botón no modifica esa conexión.

## Condiciones asociadas a las elecciones

Una condición asocia una regla con una arista. En este ejemplo, el siguiente registro controla la opción de práctica:

```json
{
  "conditions": [
    {
      "edge_id": 102,
      "rule": "context_value",
      "params": {
        "key": "practiceEnabled",
        "operator": "==",
        "value": true
      }
    }
  ]
}
```

`edge_id` vincula la condición con la arista `102`. La regla `context_value` comprueba un valor del contexto de la sesión; sus parámetros indican la clave, la comparación y el valor esperado. Aquí, `true` es un booleano JSON.

Tu aplicación determina si la práctica en el navegador está disponible y aporta ese booleano a la ejecución. El motor evalúa la condición al decidir si se puede recorrer la arista. La definición contiene la regla; la sesión aporta el valor que se comprueba. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla esa evaluación.

## Descripciones asociadas a la estructura

La estructura identifica la elección. Los **metadatos de nodo** describen el paso a la persona que utiliza tu aplicación, y una **etiqueta de arista** da nombre visible a una opción:

```json
{
  "metadata": [
    {
      "node_id": 10,
      "lang": "es",
      "title": "¿Cómo quieres aprender?"
    }
  ],
  "labels": [
    { "edge_id": 101, "lang": "es", "text": "Leer la guía" },
    { "edge_id": 102, "lang": "es", "text": "Practicar en el navegador" }
  ]
}
```

`node_id` y `edge_id` conectan estos registros con la estructura ya declarada. `lang` identifica el idioma de cada registro. El ejemplo completo añade descripciones, datos propios de la aplicación y registros en inglés para esos mismos IDs.

Cuando la aplicación solicita un payload, ExecKernel selecciona los datos de presentación correspondientes. La aplicación puede utilizar el título como encabezado y las etiquetas como texto de sus controles. [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) muestra cómo configurar esa presentación.

## Resultados asociados a los terminales

Una **salida** proporciona información que la aplicación puede utilizar después de llegar a un terminal. El terminal de la guía tiene un mensaje y un enlace:

```json
{
  "outputs": [
    {
      "node_id": 20,
      "type": "content",
      "lang": "es",
      "content": "Lee la guía a tu ritmo."
    },
    {
      "node_id": 20,
      "type": "url",
      "lang": "es",
      "url": "https://example.org/learning/guide",
      "label": "Abrir la guía"
    }
  ]
}
```

Las dos salidas hacen referencia al terminal `20`. La aplicación puede mostrar el mensaje seguido de un enlace «Abrir la guía». El terminal `30` declara, en cambio, una salida `redirect` con el destino de práctica. Tu aplicación realiza la navegación utilizando esos datos devueltos.

Los destinos de example.org son ilustrativos; sustitúyelos por destinos de tu aplicación. [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica los tipos disponibles, su selección por idioma y cómo utilizarlos.

## Leer la definición en conjunto

Los IDs conectan las partes: la raíz señala un nodo; las aristas conectan nodos; las condiciones y las etiquetas señalan aristas; los metadatos y las salidas señalan nodos. Una referencia como `to: 30` tiene sentido porque el nodo `30` existe en esa misma definición.

Esto permite cambiar un texto de presentación sin reconstruir el recorrido, o cambiar una condición conservando la misma elección visible. Los cambios estructurales siguen necesitando referencias válidas: si eliminas un nodo, debes revisar las aristas y los registros que lo utilizan. [Validación y diagnóstico de grafos](https://docs.execkernel.org/es/graphs/validation-diagnostics/) muestra cómo identificar esos problemas.

Para crear esta definición, elige el camino que encaje con tu proyecto: [objetos PHP](https://docs.execkernel.org/es/graphs/programmatic-php/), [JSON o YAML](https://docs.execkernel.org/es/graphs/json-yaml/), o [FlowDSL](https://docs.execkernel.org/es/graphs/flowdsl/). El [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/) contiene la referencia completa de campos.
