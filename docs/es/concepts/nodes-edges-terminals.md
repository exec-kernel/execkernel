---
title: "Nodos, aristas y terminales"
description: "Interpreta los nodos y las aristas de un grafo, distingue su raíz del nodo actual y reconoce cuándo termina una sesión."
---

Un **nodo** representa una posición dentro de un proceso: por ejemplo, elegir una opción o alcanzar un resultado. Una **arista** es una conexión dirigida desde un nodo hacia otro. Cuando tu aplicación elige una arista y el motor la acepta, la sesión pasa del nodo de origen al nodo de destino de esa arista.

El grafo también identifica dónde empieza la ejecución y dónde puede terminar. Su **raíz** es el nodo en el que empiezan las sesiones nuevas. Sus **nodos terminales** son puntos finales declarados expresamente. Comprender estas funciones permite saber dónde está una sesión y si ha terminado.

## Leer la estructura y la posición actual

Retomamos el grafo del taller presentado en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/). Permite elegir asistencia en línea o asistencia presencial con selección de sede. Aquí, la sesión ya ha elegido el recorrido presencial y está esperando en el paso de selección de sede.

![Grafo del taller anotado: el nodo 100 es la raíz, el nodo 200 es la posición actual de la sesión, la arista 201 lo conecta con el terminal 300 y el recorrido en línea conduce al terminal 400.](../../assets/concepts/cards-02/workshop-structure-es.svg)

El grafo contiene cuatro nodos. Los nodos `100` y `200` son pasos desde los que la sesión puede continuar. Los nodos `300` y `400` son terminales: llegar a cualquiera de ellos completa este proceso de selección.

Cada flecha representa una arista independiente. La arista `101` conecta el nodo `100` con el `200`; la arista `201` conecta el nodo `200` con el terminal `300`. Para seleccionar Valencia desde la posición actual, tu aplicación solicita **la arista `201`**. El nodo de destino forma parte de la definición de esa arista.

La dirección importa. Definir una arista desde `100` hasta `200` permite ese movimiento; no crea también un camino de vuelta.

## La raíz pertenece al grafo; el nodo actual, a una sesión

El grafo declara su raíz expresamente mediante `rootNodeId`. En este ejemplo es el nodo `100`. El motor no deduce la raíz a partir del ID más bajo ni del orden en el que se hayan declarado los nodos. La raíz debe ser un nodo no terminal.

Al iniciar una sesión, su nodo actual es la raíz. Después de recorrer la arista `101`, su nodo actual pasa a ser `200`, mientras que la raíz del grafo sigue siendo `100`. Otra sesión que utilice el mismo grafo puede seguir en la raíz o haber llegado ya a un terminal.

Por eso, la marca de posición actual en una vista del grafo describe la sesión que estás consultando. Desplazar esa marca no cambia el punto de inicio del grafo.

## Un terminal marca un recorrido completado

Un nodo es terminal porque el grafo lo declara con `isTerminal: true`. Los nodos terminales no tienen aristas salientes. Una vez que la sesión alcanza uno, no hay otra arista que elegir desde esa posición.

Un terminal también puede proporcionar **salidas**, como un mensaje o un enlace que tu aplicación pueda presentar. Esas salidas son opcionales: un terminal sin salidas completa igualmente el recorrido. [Salidas terminales](https://docs.execkernel.org/es/graphs/terminal-outputs/) explica cómo añadirlas y utilizarlas.

No tener ninguna opción utilizable en un momento determinado significa otra cosa. La sesión del taller puede encontrarse en el nodo `200` con la arista de Valencia bloqueada porque no quedan plazas. Esa sesión no ha llegado a un terminal.

| Situación | Qué significa |
| --- | --- |
| La sesión está en el nodo `300` o `400`, declarado terminal. | El recorrido ha terminado, tenga o no salidas ese terminal. |
| La sesión está en el nodo `200`, pero la arista de Valencia está bloqueada. | Sigue en un nodo no terminal y no puede realizar esa elección con los datos actuales. |
| Un nodo no terminal no tiene ninguna arista saliente definida. | La definición del grafo no es válida; no es una forma de declarar un punto final. |

Por tanto, tu aplicación debe reconocer la finalización a partir del resultado terminal, en lugar de deducirla de una lista vacía de opciones utilizables.

## Los IDs identifican elementos con independencia de su texto

Los nodos y las aristas tienen identificadores enteros. Los IDs de nodo deben ser únicos entre los nodos del grafo, y los de arista, entre sus aristas. El origen y el destino de cada arista hacen referencia a IDs de nodo; la posición actual de la sesión también hace referencia a un ID de nodo.

Estas referencias permiten que tu aplicación identifique un elemento sin depender del texto que aparece en pantalla. Cambiar «Presencial» por «Asistir de forma presencial» no obliga a cambiar el ID de la arista. Cuando tu aplicación solicita un avance, envía el ID de la arista, no su etiqueta visible ni el ID del nodo de destino.

## Reconocer los elementos en el Showcase

Abre [Graph basics](https://showcase.execkernel.org/graph-basics/) para observar estas funciones en un grafo interactivo. Si aparece en inglés, selecciona **ES** en la cabecera. Su raíz es el nodo `10`. Recorre la arista `101` y observa cómo la posición actual pasa al nodo `20`; la raíz sigue en el `10`. Después, recorre la arista `201` para llegar al terminal `90`.

Los terminales de esta demo no tienen salidas configuradas. Aun así, puedes ver que la navegación ha terminado: la finalización depende de haber alcanzado el nodo terminal.
