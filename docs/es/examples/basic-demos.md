---
title: "Demos básicas"
description: "Explora las cuatro demos básicas y relaciona elecciones, textos, salidas y contexto con lo que recibe y presenta tu aplicación."
---

Las demos básicas permiten seguir una relación concreta entre una acción en pantalla y una respuesta del motor. Las cuatro utilizan grafos pequeños: puedes reconocer qué cambia al elegir una arista, cambiar de idioma, llegar a un terminal o probar otros datos.

Abre cada demo en el navegador y selecciona **ES** si quieres seguir los nombres de controles en español. Si la demo conserva una ejecución anterior, pulsa **Reiniciar** antes de empezar. También puedes reiniciar para comparar otro resultado. Los pasos siguientes también explican qué debes observar, de modo que puedas entender la relación sin ejecutar las demos.

## Graph basics: elegir una arista cambia la posición

Un grafo define las conexiones posibles de un proceso. La sesión ocupa un nodo y avanza cuando tu aplicación pide recorrer una arista que sale de él. El grafo conserva su estructura mientras el estado registra la nueva posición.

Retomamos [Graph basics](https://showcase.execkernel.org/graph-basics/), presentado en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/). Este ejemplo tiene una raíz, el nodo `10`; un paso intermedio, el `20`; y dos terminales, `90` y `91`. Los números identifican elementos de esta demo.

1. En el nodo `10`, elige **Ir al nodo 20**, la arista `101`.
2. Observa que el nodo actual pasa a `20` y aparecen sus opciones. La raíz sigue siendo `10`.
3. Elige **Ir al terminal 90**, la arista `201`. El recorrido registra los nodos `10`, `20` y `90`, unidos por las elecciones `101` y `201`.
4. Pulsa **Reiniciar** y elige **Ir al terminal 91**, la arista `102` de la raíz. Esta ejecución termina con una sola transición.

La comparación muestra que llegar a un terminal depende del camino elegido. El motor no tiene que recorrer todos los nodos ni tomar automáticamente la primera opción disponible. La aplicación envía el ID de la arista elegida y utiliza la respuesta para sustituir las acciones de la pantalla.

En los terminales de esta demo desaparecen las elecciones para continuar, aunque no hay salidas terminales configuradas. El fin del recorrido lo determina el nodo terminal. Una salida puede añadir datos al resultado, como verás más abajo.

**Graph JSON** permite contrastar los botones con los campos `from` y `to` de cada arista. Para profundizar en el papel de cada elemento, consulta [Nodos, aristas y terminales](https://docs.execkernel.org/es/concepts/nodes-edges-terminals/).

## Labels and metadata: presentar la misma posición de otra manera

Los metadatos describen un nodo para la interfaz; las etiquetas dan nombre a sus aristas. La aplicación utiliza esos datos para explicar el paso actual y presentar sus acciones.

Volvemos a [Labels and metadata](https://showcase.execkernel.org/labels-metadata/), la visita introductoria utilizada en [Payloads y presentación](https://docs.execkernel.org/es/concepts/payloads-presentation/). El nodo `10` da la bienvenida, el `20` contiene la introducción y el `90` termina la visita.

Elige **Ver introducción** para pasar al nodo `20`. Después cambia **ES** por **EN** en la cabecera. El título pasa de «Introducción» a «Introduction», y también cambian el subtítulo, la descripción y el texto de la acción. El nodo actual y el recorrido conservan sus IDs: estás leyendo la misma posición en otro idioma.

Abre **Show field provenance** en la tarjeta didáctica (**Mostrar procedencia de los campos** si vuelves a ES). El visor relaciona lo mostrado con `title`, `subtitle`, `description` y `extras` del nodo, y con los campos de la etiqueta de cada arista. Por ejemplo, `extras.icon: "book-open"` identifica un icono que el frontend sabe dibujar. El motor entrega ese valor; la aplicación decide qué gráfico le corresponde.

Esta separación permite cambiar textos o adaptar una interfaz sin renumerar el grafo. También explica por qué cambiar EN/ES no añade una transición. Los textos de ambos idiomas están declarados en la definición: [Etiquetas, metadatos e idiomas](https://docs.execkernel.org/es/graphs/labels-metadata-languages/) explica cómo escribirlos y seleccionarlos.

## Terminal outputs: recibir datos y actuar sobre ellos

Una salida terminal aporta datos asociados al final del proceso. Tu aplicación interpreta su tipo y decide cómo presentar el contenido o utilizar un destino.

Retomamos [Terminal outputs](https://showcase.execkernel.org/terminal-outputs/), la demo enlazada en [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/). Su raíz ofrece cuatro elecciones, cada una conectada a un terminal diferente.

| Acción en la raíz | Qué aparece al llegar al terminal | Qué hace la aplicación |
| --- | --- | --- |
| **Probar redirect** | Un destino, una etiqueta y `open_behavior: "same_tab"`. | Muestra un botón que abre ese destino en la misma pestaña cuando lo pulsas. |
| **Probar URL** | Una URL con `open_behavior: "new_tab"` y sin etiqueta declarada. | Aporta su propio texto al enlace y permite abrirlo en otra pestaña. |
| **Probar content** | Un mensaje en `content`. | Representa ese contenido como texto dentro de la pantalla. |
| **Probar mixed** | Contenido y URL en la misma salida. | Presenta el mensaje junto a un enlace que puedes abrir. |

Empieza por **Probar redirect**. La sesión llega al terminal `90`, pero el navegador permanece en la demo. Compara los campos del payload que aparecen debajo del resultado con el botón **Probar la redirección**. Solo al pulsar ese segundo botón la aplicación abre el destino.

Después reinicia y prueba **URL**. Su salida tiene `label: null`; el enlace sigue siendo comprensible porque la aplicación proporciona un texto de sustitución. Al cambiar EN/ES, la salida de esta ruta permanece igual porque su declaración es neutral respecto al idioma, mientras que los textos de la interfaz sí pueden cambiar.

Esta demo permite distinguir dos momentos: terminar la navegación por el grafo y utilizar el resultado. Abrir el enlace de una salida es una acción de la aplicación; no añade otra arista al recorrido.

## Context and conditions: probar datos antes de confirmarlos

Las condiciones utilizan datos de la ejecución para determinar qué caminos se pueden intentar. Un **contexto candidato** contiene los valores que la aplicación propone para una operación; una preview permite evaluarlos antes de confirmar una transición.

Volvemos a [Context and conditions](https://showcase.execkernel.org/context-conditions/), recomendada en [Actualizaciones de contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/). Esta demo comienza en el nodo `10`, con `score: 0` y `bonus: false`. Ofrece una ruta básica sin condiciones, una avanzada que exige `score >= 10` y una bonus que exige `score >= 20` junto con `bonus == true`.

Cambia los valores en **Contexto candidato**, sin elegir todavía una ruta:

| `score` | `bonus` | Rutas disponibles en la preview |
| --- | --- | --- |
| `0` | `false` | Básica. |
| `10` | `false` | Básica y avanzada. |
| `20` | `false` | Básica y avanzada; falta activar el bonus. |
| `20` | `true` | Básica, avanzada y bonus. |

Las opciones cambian, pero **Contexto confirmado** continúa mostrando los valores iniciales y **Recorrido** sigue en `10`. En esta captura real ya se ha evaluado el candidato `20 / true` sin confirmar una elección:

![Contexto confirmado con score 0 y bonus false junto a contexto candidato con score 20 y bonus true. El candidato sigue sin confirmar.](../../assets/examples/cards-10/basic-context-candidate-es.png)

Ahora elige la **Ruta bonus**, arista `103`. El motor vuelve a evaluar el candidato para la elección y, si la acepta, la sesión llega al terminal `92`. Los valores `20 / true` pasan a **Contexto confirmado** y el recorrido incorpora esa arista. Tener tres opciones disponibles no había seleccionado ninguna de ellas.

Observa también las condiciones de la ruta bonus cuando `score` es menor que `20`. La primera falla y la segunda puede figurar como **No evaluada**: la evaluación se detiene después del primer fallo. Esa indicación explica qué se comprobó; no afirma que `bonus` haya dado falso.

Tu aplicación puede usar esta separación para ofrecer formularios que muestran las consecuencias de una edición antes de guardarla. Debe enviar los valores con la elección y tratar su resultado, porque la preview no confirma la transición. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla los estados de disponibilidad y sus consecuencias.

## Qué probar después

Si quieres ver decisiones y presentación aportadas por código adicional, continúa con las [demos avanzadas](https://docs.execkernel.org/es/examples/advanced-demos/). Si prefieres reunir estos fundamentos en una aplicación pequeña, sigue [Construir un proceso guiado de varios pasos](https://docs.execkernel.org/es/examples/guided-multi-step-process/).
