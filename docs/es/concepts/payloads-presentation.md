---
title: "Payloads y presentación"
description: "Relaciona los metadatos de los nodos, las etiquetas de las aristas y las salidas terminales con lo que presenta tu aplicación."
---

Un **payload** es el conjunto de datos que ExecKernel prepara para que tu aplicación presente la posición actual de la sesión. Reúne la descripción del nodo, las etiquetas de sus opciones y, en un terminal, las salidas asociadas al resultado.

El estado de la sesión registra el progreso por el grafo. El payload describe esa posición para la aplicación: de qué paso se trata, qué opciones puede mostrar o qué resultado puede presentar. Tu aplicación utiliza esos datos para construir su propia interfaz.

## Describir el paso y dar nombre a sus opciones

Los **metadatos de un nodo** describen una posición del proceso. Un título puede identificar el paso, mientras que un subtítulo o una descripción pueden explicar qué necesita decidir el usuario. Esas descripciones pertenecen a los nodos del grafo.

La **etiqueta de una arista** da nombre a una elección. Proporciona un texto legible para mostrar una conexión cuyo ID enviará la aplicación cuando se elija. La pregunta «¿Cómo quieres asistir?» describe un nodo; «Presencial» y «En línea» dan nombre a dos aristas que salen de él.

Añadiremos datos de presentación al grafo del taller introducido en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/). Su raíz es el nodo `100`: la arista `101` lleva a la selección de sede, mientras que la `102` elige asistencia en línea y termina en el nodo `400`. Este fragmento añade un título y unas etiquetas en español a esa definición existente:

```json
{
  "metadata": [
    {
      "node_id": 100,
      "lang": "es",
      "title": "¿Cómo quieres asistir?"
    }
  ],
  "labels": [
    { "edge_id": 101, "lang": "es", "text": "Presencial" },
    { "edge_id": 102, "lang": "es", "text": "En línea" }
  ]
}
```

El campo `node_id` asocia el título con el paso. Cada `edge_id` asocia su texto con una elección. Cambiar la redacción no modifica esas conexiones ni los IDs de arista utilizados para navegar.

## De las descripciones del grafo a una pantalla

Cuando tu aplicación solicita un payload en español en el nodo `100`, el motor selecciona los metadatos y las etiquetas correspondientes. Estos son algunos de los campos resultantes:

```json
{
  "type": "node",
  "node_id": 100,
  "title": "¿Cómo quieres asistir?",
  "edges": [
    { "id": 101, "labels": [{ "text": "Presencial" }] },
    { "id": 102, "labels": [{ "text": "En línea" }] }
  ]
}
```

El extracto se centra en los textos y los IDs; el payload completo también incluye información sobre la disponibilidad de cada arista. En este paso del ejemplo, las dos opciones están disponibles.

Tu aplicación puede utilizar `title` como encabezado y el `labels[0].text` de cada arista como texto de un botón. Conserva el `id` de esa arista como valor que enviará cuando se elija el botón. Esta es una interfaz posible construida con esos campos:

![Interfaz ilustrativa en el nodo 100: title aporta el encabezado Cómo quieres asistir, las etiquetas aportan los textos Presencial y En línea, y los botones envían los IDs de arista 101 y 102.](../../assets/concepts/cards-02b/presentation-node-es.svg)

ExecKernel proporciona los datos. Tu aplicación decide si los presenta mediante botones, enlaces, un selector u otra interfaz adecuada, y cómo representa una elección no disponible. La imagen ilustra una vista de aplicación; no es una pantalla generada por el motor.

## Presentar el resultado de un terminal

Un terminal también puede tener metadatos de nodo. Su título puede describir el resultado, mientras que las **salidas** opcionales proporcionan contenido asociado a él, como un mensaje o un enlace.

Para esta página, damos un título al terminal en línea del taller y le añadimos una salida de tipo `content` con un mensaje. También añadimos `extras.attendance: "online"` a sus metadatos. `extras` contiene datos definidos por tu aplicación; aquí identifica la modalidad elegida con independencia del texto visible.

Después de elegir la arista `102`, estos campos aparecen en el payload del terminal:

```json
{
  "type": "terminal",
  "node_id": 400,
  "title": "Asistencia en línea seleccionada",
  "extras": { "attendance": "online" },
  "outputs": [
    {
      "type": "content",
      "content": "Para asistir, prepara un navegador y una conexión a internet."
    }
  ]
}
```

La aplicación puede reconocer el terminal mediante `type`, mostrar su título y utilizar la salida de contenido como mensaje. El payload terminal contiene salidas en lugar de elecciones para continuar.

![Vista terminal ilustrativa: los metadatos del terminal proporcionan el título Asistencia en línea seleccionada y la salida de contenido proporciona el mensaje Para asistir, prepara un navegador y una conexión a internet.](../../assets/concepts/cards-02b/presentation-terminal-es.svg)

El título y la salida tienen funciones distintas: uno describe el nodo terminal y la otra contiene información del resultado. Un terminal puede tener título y ninguna salida, o no tener datos de presentación. Sigue marcando el final de la navegación.

## La misma posición en otro idioma

Para ofrecer inglés, añade registros de metadatos y etiquetas en inglés con los mismos IDs de nodo y arista. Por ejemplo, el título del nodo `100` pasa a ser «How will you attend?» y la etiqueta de la arista `102`, «Online». La salida de contenido en inglés dice «To attend, have a browser and an internet connection ready.»

Al solicitar un payload en inglés, se seleccionan esos textos declarados. ExecKernel no los traduce automáticamente. Cambiar el idioma solicitado no desplaza la sesión ni modifica su recorrido; elegir «En línea» u «Online» sigue enviando la arista `102`.

Mantén coherentes entre traducciones los valores definidos por tu aplicación que necesiten un significado estable. En este ejemplo, `extras.attendance` sigue siendo `"online"` en ambos idiomas.

## Explorar la presentación en el Showcase

En [Labels and metadata](https://showcase.execkernel.org/labels-metadata/), cambia entre **EN** y **ES** en la cabecera sin reiniciar la sesión. Observa cómo cambian el título, la descripción y los textos de las opciones mientras el nodo actual y el recorrido registrado permanecen iguales.

Esta demo presenta una visita introductoria. Complétala y observa el terminal: tiene su propia descripción aunque no tenga salidas terminales configuradas.

[Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) explica cómo definir estos registros, y [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) desarrolla los tipos de salida disponibles. Para consultar todos los campos devueltos, utiliza [Payloads de nodo y terminal](https://docs.execkernel.org/es/reference/node-terminal-payloads/).
