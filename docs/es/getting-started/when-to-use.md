---
title: "Cuándo utilizar ExecKernel"
description: "Valora si la ejecución mediante grafos encaja con los procesos y las necesidades de tu aplicación."
---

ExecKernel resulta especialmente útil cuando una aplicación necesita guiar a un usuario o a otro sistema a través de un proceso con distintos recorridos posibles. La ventaja de utilizar un grafo no consiste en sustituir las sentencias condicionales de un programa. Consiste en poder describir el proceso en su conjunto, separar su ejecución del resto de la aplicación y evaluar cada transición conforme a las mismas reglas de navegación.

## Cuándo merece la pena modelar un proceso

Pensemos en un formulario de alta de proveedores. Si todos los proveedores deben rellenar los mismos datos, revisarlos y enviar la solicitud, probablemente baste con una secuencia sencilla de pantallas.

Ahora supongamos que la aplicación admite proveedores nacionales e internacionales y que algunas solicitudes requieren documentación adicional antes de poder revisarse y enviarse. Los pasos que siguen a una decisión dependen de la información facilitada hasta ese momento. Además, la aplicación necesita recordar en qué punto se ha quedado cada proveedor si abandona el proceso y vuelve más tarde.

![Comparación de dos procesos de alta de proveedores. La secuencia fija pasa de Datos a Revisión y Envío. El proceso con ramificaciones pasa de Datos a Tipo de proveedor y después por Datos nacionales o Documentación adicional, antes de confluir en Revisión y Envío.](../../assets/getting-started/process-comparison-es.svg)

*Los ejemplos ilustran distintos grados de complejidad en la navegación; no representan una validación de proveedores incluida en la librería.*

Aquí es donde puede ayudar un grafo. Cada posible paso se representa mediante un nodo y las conexiones entre nodos describen las transiciones permitidas. Las condiciones de esas conexiones indican cuándo está disponible un determinado camino. El motor puede evaluarlas utilizando los datos asociados a cada ejecución, de modo que la aplicación no tiene que reconstruir la lógica del recorrido cada vez que muestra una pantalla o recibe una petición de navegación.

Sigues teniendo que decidir qué debe hacer el proceso y cómo obtener la información que necesita. Un grafo puede dirigir una solicitud a un paso de revisión, pero no realizará esa revisión por ti. ExecKernel también ofrece mecanismos para guardar y recuperar sesiones, lo que permite retomar un proceso cuando se ha configurado la persistencia.

El número de pantallas no es un buen criterio por sí solo para decidir si necesitas el motor. Un proceso con muchos pasos previsibles puede ser sencillo de mantener, mientras que otro con pocos pasos y varias condiciones que interactúan entre sí puede beneficiarse de una navegación explícita mediante grafos.

## En qué casos puede ayudarte

Fíjate en la parte de tu aplicación que determina cómo avanza un proceso. Si varias de las siguientes necesidades son importantes, merece la pena considerar ExecKernel.

- **Ramificaciones:** el siguiente paso depende de las elecciones, de los datos de entrada o de la información recopilada anteriormente.
- **Coherencia:** distintas interfaces o endpoints deben aplicar las mismas reglas de navegación, sin duplicarlas.
- **Continuidad:** es necesario retomar un proceso conservando su estado y su historial.
- **Evolución:** el orden de los pasos, las condiciones o los posibles resultados deben poder cambiar sin repartir las modificaciones entre la interfaz y los controladores.

En el Showcase puedes explorar tres aplicaciones diferentes de este planteamiento:

| Aplicación | Qué observar |
| --- | --- |
| [Asistente de soporte técnico](https://showcase.execkernel.org/support/) | Cómo las respuestas guían al usuario por distintos caminos de diagnóstico. |
| [Centro de devoluciones](https://showcase.execkernel.org/returns/) | Cómo un proceso de devolución presenta distintos recorridos y resultados. |
| [Configurador de productos](https://showcase.execkernel.org/configurator/) | Cómo un proceso de configuración guiada conduce a un resultado de producto. |

Estas aplicaciones muestran el motor como parte de una solución más amplia. Puedes interactuar con ellas sin instalar ExecKernel.

## Cuándo elegir otra solución

Para un formulario fijo o una operación sencilla con un par de condiciones, introducir una definición de grafo, una sesión y un componente de ejecución independiente puede suponer más trabajo del que ahorra. El código convencional de una aplicación puede ser una opción más clara.

Si tu principal necesidad es programar tareas, gestionar una cola distribuida o coordinar servicios con reintentos y compensaciones automáticas, conviene utilizar una herramienta de orquestación diseñada para esas responsabilidades. ExecKernel admite eventos, integraciones y webhooks, pero su función principal es la navegación por grafos, no la orquestación distribuida de propósito general. Tampoco sustituye el control de acceso de la aplicación ni las operaciones transaccionales de negocio.

No necesitas sustituir toda la arquitectura de una aplicación para utilizar ExecKernel. Un buen punto de partida es identificar un proceso acotado cuya navegación sea difícil de mantener, modelarlo mediante un grafo y dejar intacto el resto de la aplicación.

Si este planteamiento encaja con tus necesidades, [elige una modalidad de instalación](installation.md) y prueba el motor con un grafo pequeño.
