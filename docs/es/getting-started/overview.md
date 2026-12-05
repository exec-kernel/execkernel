---
title: "¿Qué es ExecKernel?"
description: "Comprende cómo ejecuta ExecKernel un grafo y cómo utiliza sus decisiones una aplicación."
---

ExecKernel es una librería PHP para ejecutar procesos que pueden seguir distintos caminos en función de las decisiones que se tomen y de la información disponible en cada paso. Está pensada para integrarse en aplicaciones: puedes utilizarla para construir un formulario guiado, un configurador de productos o cualquier otro proceso en el que el siguiente paso no venga dado por una secuencia fija de pantallas.

En lugar de distribuir las reglas que gobiernan todo el recorrido entre los controladores y la interfaz de tu aplicación, describes los posibles caminos mediante un grafo. ExecKernel tiene en cuenta en qué punto se encuentra cada ejecución, evalúa las condiciones de las posibles transiciones y comprueba si se puede realizar la transición solicitada.

## Un proceso representado mediante un grafo

Imagina una tienda online en la que el cliente debe elegir cómo recibir su pedido. Puede recogerlo en tienda o solicitar la entrega a domicilio, pero esta última solo está disponible en determinadas zonas. Una vez que el cliente ha elegido una opción válida, la aplicación debe mostrarle las instrucciones de recogida o de entrega correspondientes.

En ExecKernel, cada paso o resultado de este proceso es un **nodo**. Una **arista** es una conexión dirigida entre dos nodos y representa una transición que la aplicación puede solicitar. El grafo define el nodo inicial (la **raíz**) y los nodos en los que finaliza la navegación (los **terminales**). Las condiciones asociadas a las aristas pueden restringir los caminos disponibles.

![Un grafo parte de Elegir forma de entrega y se bifurca hacia Recogida y Entrega a domicilio. La segunda requiere una dirección dentro de la zona de reparto. El motor recibe los datos y la selección de la aplicación y devuelve el estado y las opciones; cuando la dirección está fuera de zona, la aplicación muestra disponible la recogida y no disponible la entrega.](../../assets/getting-started/execution-model-es.svg)

*Representación de un grafo y de una posible interfaz de aplicación. La interfaz no forma parte del motor.*

Un mismo grafo puede describir el proceso para muchos clientes. Para ejecutarlo con un cliente concreto, la aplicación inicia una **sesión**, que representa un recorrido individual por el grafo. La sesión registra el nodo actual, las transiciones realizadas y el **contexto**: los datos asociados a esa ejecución, como si la dirección del cliente pertenece a la zona de reparto.

Cuando el cliente elige una opción, la aplicación solicita a ExecKernel que recorra la arista correspondiente. El motor comprueba la transición utilizando la sesión y las condiciones del grafo. Si es válida, devuelve el nuevo estado y los datos necesarios para que la aplicación pueda continuar. Un terminal también puede contener datos de salida, como un mensaje con las instrucciones de recogida.

## Qué hace el motor y qué hace tu aplicación

ExecKernel se ocupa de la navegación por el grafo. Tu aplicación sigue siendo responsable de las operaciones propias de su negocio. En el ejemplo de la tienda, es la aplicación la que comprueba si se puede repartir en una dirección, muestra las opciones disponibles y organiza el envío o la recogida. Alcanzar un terminal no crea por sí solo un envío ni actualiza un pedido en tu base de datos.

Esta separación permite utilizar una misma definición del proceso desde diferentes interfaces. Una aplicación web podría mostrar botones para las transiciones disponibles, mientras que otro consumidor podría presentar las opciones como una serie de preguntas. Ambos utilizarían las mismas reglas del grafo sin tener que duplicar la lógica de navegación en cada interfaz.

ExecKernel admite extensiones para situaciones en las que las condiciones o los tipos de salida incorporados no sean suficientes, pero no necesitas implementar ninguna para empezar a utilizarlo.

## Cómo utilizar ExecKernel

Puedes integrar el motor directamente en una aplicación PHP. El paquete PHP incluye un cliente local para trabajar con grafos y sesiones sin realizar peticiones HTTP. Como alternativa, la API HTTP independiente ejecuta el motor como servicio y permite que otras aplicaciones se comuniquen con él mediante HTTP, el cliente PHP remoto o el SDK de JavaScript y TypeScript.

Estas modalidades de integración comparten el mismo modelo de ejecución. Elige la que mejor encaje con el despliegue de tu aplicación; utilizar PHP en local no requiere la API HTTP.

Si quieres ver un grafo en funcionamiento antes de instalar nada, abre la demo [Conceptos básicos del grafo](https://showcase.execkernel.org/graph-basics/). Recorre distintas aristas y observa cómo cambia el nodo actual hasta alcanzar un terminal.

Para valorar si este planteamiento encaja en tu aplicación, continúa con [Cuándo utilizar ExecKernel](when-to-use.md). Si ya quieres probarlo, consulta [Instalación y requisitos](installation.md).
