---
title: "Modelo de ejecución basado en grafos"
description: "Comprende cómo un grafo define los recorridos posibles y cada sesión conserva sus propias elecciones y su progreso."
---

Un grafo describe los recorridos que permite un proceso. Una sesión sigue uno de esos recorridos, elección a elección. ExecKernel separa la definición del proceso del progreso de cada ejecución, de modo que muchas sesiones pueden utilizar el mismo grafo sin modificarlo.

El grafo contiene **nodos**, que representan posiciones del proceso, y **aristas**, que conectan esas posiciones en una dirección determinada. Para avanzar una sesión, tu aplicación elige una arista que sale de su nodo actual. El motor comprueba esa elección y, si la acepta, lleva la sesión al destino de la arista.

## Una definición, distintos recorridos

Pensemos en una aplicación que ayuda a elegir cómo asistir a un taller. La persona puede asistir en línea o de forma presencial. El recorrido presencial también le pide elegir una sede; este pequeño ejemplo ofrece Valencia.

El diagrama muestra el grafo completo y dos sesiones que han seguido recorridos distintos. Los nodos terminales marcan el final de este proceso de selección.

![Un mismo grafo de asistencia a un taller con dos recorridos. La sesión A elige asistencia presencial, después Valencia y termina en el nodo 300. La sesión B elige asistencia en línea y termina en el nodo 400. Ambas empiezan en el nodo 100.](../../assets/concepts/cards-02/workshop-paths-es.svg)

La sesión A eligió la arista presencial y después la de Valencia. Su recorrido registrado incluye el paso de selección de sede. La sesión B eligió asistir en línea y llegó directamente a su terminal. Cada sesión tiene su propio nodo actual, sus datos y su historial.

Las dos utilizaron la misma definición. Elegir la modalidad en línea no eliminó el paso de selección de sede, y elegir Valencia no lo añadió. Esas posibilidades ya formaban parte del grafo; cada sesión registra cuáles recorrió.

Esta separación permite definir un proceso una vez y utilizarlo para muchos casos concretos. Una sesión nueva empieza en el nodo designado como inicio del grafo, su **raíz**, con independencia de cuánto haya avanzado otra sesión.

## Tu aplicación realiza cada elección

ExecKernel avanza cuando tu aplicación le pide recorrer una arista concreta. En una aplicación interactiva, esa petición puede proceder de un botón que pulsa el usuario. La propia lógica de tu aplicación también puede realizar la elección.

En el ejemplo del taller, seleccionar «Presencial» solicita recorrer la arista que conecta el paso de modalidad con el de sede. Tras aceptarla, el motor devuelve la sesión situada en el nodo de selección de sede. Tu aplicación puede utilizar los datos recibidos para mostrar las sedes disponibles.

Llegar a ese nodo no selecciona Valencia automáticamente, aunque sea la única sede del ejemplo. Tu aplicación debe solicitar esa arista como una elección independiente. Así queda explícito en qué momento avanza el proceso.

## Los datos influyen en los caminos que se pueden recorrer

Una arista puede tener condiciones que deban cumplirse para que el motor la acepte. Tu aplicación proporciona los valores pertinentes en el **contexto** de la sesión, los datos utilizados durante la ejecución.

Por ejemplo, la arista de Valencia podría exigir que el valor `placesAvailable` fuera verdadero. Esa misma arista se podría recorrer en una sesión cuyo contexto cumpliera la condición y estaría bloqueada en otra que no la cumpliera. El grafo seguiría conteniendo el camino a Valencia en ambos casos.

Tu aplicación obtiene ese valor y se lo proporciona a ExecKernel. El motor evalúa la condición con los datos que recibe. Cuando la aplicación solicita después una arista, el motor vuelve a comprobar la elección; una opción mostrada anteriormente no garantiza que una petición posterior vaya a aceptarse.

Las condiciones permiten así que un mismo proceso responda a datos distintos sin reconstruir su estructura. [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) desarrolla cómo se realiza esa evaluación.

## Explorar el modelo en el Showcase

La demo [Graph basics](https://showcase.execkernel.org/graph-basics/) presenta un grafo pequeño con nodos y aristas numerados. Si aparece en inglés, selecciona **ES** en la cabecera. Recorre la arista `101` y después la `201`, observa el recorrido completado y pulsa **Reiniciar**. En la nueva ejecución, elige la arista `102`.

Las dos ejecuciones terminan en terminales distintos. Fíjate en cómo cambia el recorrido registrado mientras el grafo permanece igual. También puedes detenerte en el nodo intermedio: espera tu siguiente elección, aunque sólo falte recorrer una arista para llegar a un terminal.

Para conocer con más detalle cada elemento de la estructura, continúa con [Nodos, aristas y terminales](https://docs.execkernel.org/es/concepts/nodes-edges-terminals/).
