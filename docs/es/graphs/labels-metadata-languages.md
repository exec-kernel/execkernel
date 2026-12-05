---
title: "Etiquetas, metadatos e idiomas"
description: "Define los textos y los datos de aplicación de nodos y elecciones, y solicita después el mismo paso en otro idioma."
---

Tu aplicación necesita información legible para presentar un grafo: un encabezado para el paso actual, instrucciones y nombres para las opciones. Los **metadatos de nodo** describen el paso; las **etiquetas de arista** describen las elecciones que salen de él. ExecKernel selecciona esos registros al preparar el payload con el que tu aplicación construye su interfaz.

[Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/) explica esa relación. Aquí configuraremos los registros y sus idiomas utilizando el grafo de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/): el nodo `10` ofrece una guía mediante la arista `101` y práctica en el navegador mediante la `102`. Los IDs y los destinos se conservan en ambos idiomas.

La [definición JSON completa](../../examples/graphs/learning-path.json) contiene los registros siguientes, además de los terminales y sus salidas. Cada fragmento selecciona la parte que estamos explicando.

## Describir el paso y sus opciones

Empecemos por la presentación en inglés del nodo `10`:

```json
{
  "metadata": [
    {
      "node_id": 10,
      "lang": "en",
      "title": "How would you like to learn?",
      "description": "Choose a guide to read or an exercise to try.",
      "extras": { "screen": "learning-choice" }
    }
  ],
  "labels": [
    { "edge_id": 101, "lang": "en", "text": "Read the guide" },
    { "edge_id": 102, "lang": "en", "text": "Practise in the browser" }
  ]
}
```

`node_id` asocia los metadatos con el paso, mientras que cada `edge_id` asocia una etiqueta con una elección. La aplicación puede presentar el título, colocar la descripción debajo y utilizar el texto de las etiquetas en sus botones.

Los campos de metadatos aportan distintos tipos de información:

| Campo | Para qué puede utilizarlo tu aplicación |
| --- | --- |
| `title` | Identificar el paso o el resultado terminal. |
| `subtitle` | Añadir un encabezado secundario breve cuando el paso lo necesite. |
| `description` | Explicar qué debe decidir la persona o qué significa el resultado. |
| `extras` | Transportar datos definidos por tu aplicación junto a la descripción. |

En este ejemplo, `extras.screen` proporciona un valor estable con el que la aplicación puede seleccionar un componente de vista. El nombre `learning-choice` es una convención de esta aplicación; ExecKernel lo transporta en el payload. Una etiqueta también puede incluir su propia `description` y sus `extras` cuando una elección concreta necesite información adicional.

## Añadir un segundo idioma

Añade los registros en español a las mismas colecciones `metadata` y `labels`, conservando los registros en inglés ya declarados:

```json
{
  "metadata": [
    {
      "node_id": 10,
      "lang": "es",
      "title": "¿Cómo quieres aprender?",
      "description": "Elige una guía para leer o un ejercicio para practicar.",
      "extras": { "screen": "learning-choice" }
    }
  ],
  "labels": [
    { "edge_id": 101, "lang": "es", "text": "Leer la guía" },
    { "edge_id": 102, "lang": "es", "text": "Practicar en el navegador" }
  ]
}
```

Los metadatos se seleccionan por nodo e idioma; una etiqueta se selecciona por arista e idioma. Así, la etiqueta en español de la arista `102` es otra descripción de la misma elección. El grafo sigue teniendo dos aristas, no cuatro.

Mantén coherentes los valores propios de la aplicación cuando tengan el mismo significado. Los dos registros de metadatos utilizan `"screen": "learning-choice"` para que la aplicación pueda seleccionar la misma vista con independencia del texto visible. ExecKernel no traduce los valores de `extras` ni el contexto de la sesión.

El grafo también declara su configuración de idiomas:

```json
{
  "default_lang": "en",
  "allowed_langs": ["en", "es"]
}
```

`default_lang` proporciona una alternativa cuando falta una traducción solicitada. `allowed_langs` declara los idiomas admitidos por el grafo. La petición también debe cumplir la política de idiomas del motor. Con esta definición, solicitar `fr` produce `UnknownLanguageException`; no selecciona el inglés como alternativa por el mero hecho de que falte francés.

## Solicitar el paso traducido

Una vez cargada la definición en `$graph` y disponible el motor en `$engine`, inicia una sesión en español:

```php
use ExecKernel\Domain\Session\Context;

$result = $engine->start(
    $graph,
    'es',
    new Context(['practiceEnabled' => true])
);
```

El argumento de idioma selecciona los textos de presentación. El valor de contexto satisface la condición independiente de la práctica en el navegador, por lo que las dos opciones están disponibles. Estos campos aparecen en `$result->payload`:

```json
{
  "type": "node",
  "node_id": 10,
  "title": "¿Cómo quieres aprender?",
  "description": "Elige una guía para leer o un ejercicio para practicar.",
  "extras": { "screen": "learning-choice" },
  "edges": [
    { "id": 101, "labels": [{ "text": "Leer la guía" }] },
    { "id": 102, "labels": [{ "text": "Practicar en el navegador" }] }
  ]
}
```

El extracto omite los campos de disponibilidad y otros campos de presentación. Tu aplicación utiliza los IDs para solicitar una arista y los textos seleccionados para presentarla.

Para mostrar la misma sesión en inglés, solicita otro payload con su estado existente:

```php
$englishPayload = $engine->getPayload($graph, $result->state, 'en');
```

Esa consulta conserva la posición y el recorrido registrado. Las dos vistas siguientes ilustran cómo podría presentar tu aplicación los textos resultantes:

![Dos vistas ilustrativas del nodo 10, una en inglés y otra en español. Cambian el encabezado, las instrucciones y los textos de las opciones. Se conservan el nodo, los IDs de arista 101 y 102 y el valor learning-choice de extras.screen.](../../assets/graphs/cards-03/localized-step-es.svg)

## Cuando falta una traducción

Para los metadatos de cada nodo y la etiqueta de cada arista, el payload selecciona un registro en este orden:

1. El idioma solicitado, si existe.
2. El idioma predeterminado del grafo, si existe para ese registro.
3. El primer idioma disponible para ese registro.

Si no hay ningún metadato, el payload tiene un título vacío; si no hay ninguna etiqueta, esa arista tiene una lista de etiquetas vacía. Completa las descripciones que necesita tu aplicación y [valida la definición](https://docs.execkernel.org/es/graphs/validation-diagnostics/) antes de utilizarla.

Por ejemplo, elimina únicamente la etiqueta en español de la arista `102` de la definición completa y solicita español. El encabezado y la opción de la guía siguen en español, mientras que la opción de práctica utiliza la etiqueta inglesa «Practise in the browser». La selección se realiza de forma independiente para cada registro, por lo que un grafo parcialmente traducido puede producir una pantalla con ambos idiomas.

Proporciona el conjunto completo de textos de cada idioma que quieras ofrecer. El registro de metadatos seleccionado aporta sus propios campos; una descripción omitida en ese registro no se completa con la de otra traducción.

## Explorar la misma posición en el Showcase

Abre [Labels and metadata](https://showcase.execkernel.org/labels-metadata/), avanza por su visita introductoria y cambia **EN/ES** en la cabecera. Observa el título, la descripción y las opciones, y comprueba que se conservan el nodo actual y el recorrido.

Para los mensajes y enlaces asociados al final de la navegación, continúa con [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/). El [esquema de definición de grafos](https://docs.execkernel.org/es/reference/graph-schema/) y la [referencia del payload](https://docs.execkernel.org/es/reference/node-terminal-payloads/) contienen todos los campos.
