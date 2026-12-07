---
title: "¿Qué es ExecKernel?"
description: "Qué hace el motor, cuándo utilizarlo y qué inicio rápido seguir."
---

ExecKernel es un motor de flujos de trabajo basado en grafos para PHP. Está pensado para procesos en los que un usuario o un sistema avanza por una serie de pasos y no todos están permitidos en cualquier momento: un asistente de soporte, un proceso de devolución, una reserva o un configurador de productos.

En lugar de repartir esa lógica entre controladores y condiciones, describes el proceso una sola vez como un **grafo**. Sus **nodos** son los pasos, sus **aristas** son las posibles transiciones y las **condiciones** de cada arista indican cuándo se puede recorrer. Cada ejecución del grafo es una **sesión**, que recuerda en qué punto se encuentra y cómo ha llegado hasta allí.

![Un grafo de entrega se bifurca en recogida en tienda y entrega a domicilio. La aplicación proporciona una elección y datos de confianza; el motor devuelve las opciones disponibles y el estado de la sesión.](https://docs.execkernel.org/docs-assets/getting-started/execution-model-es.svg)

## Qué hace el motor y qué corresponde a tu aplicación

Tu aplicación proporciona los datos que conoce, como si es posible realizar una entrega en una dirección. El motor los utiliza para indicarte qué opciones están disponibles, rechaza las que no lo están y devuelve el contenido del nuevo paso. Con el mismo grafo, estado, entrada, instante de tiempo y comportamiento de las reglas, toma la misma decisión.

No actúa por ti. Llegar al final de un grafo indica a tu aplicación qué resultado se ha seleccionado, pero crear el envío o actualizar el pedido sigue siendo responsabilidad de tu código.

## Cuándo utilizarlo

ExecKernel resulta útil cuando un proceso tiene bifurcaciones reales y reglas que debes hacer cumplir, especialmente si varios clientes (PHP, HTTP, JavaScript) deben seguir el mismo proceso. Para un formulario fijo o una única condición, el código convencional es más sencillo. Ten en cuenta también que una arista no puede recorrerse dos veces en la misma sesión, algo importante si tu proceso necesita reintentos ilimitados.

## Por dónde empezar

Lee [Tu primer grafo](first-graph.md) después de [instalar ExecKernel](installation.md) y elige el inicio rápido que corresponda a tu proyecto. Todos utilizan el mismo ejemplo de entrega.

| Quiero... | Inicio rápido |
| --- | --- |
| Ejecutar grafos dentro de mi aplicación PHP | [PHP local](local-php-quickstart.md) |
| Conservar sesiones entre peticiones | [Sesiones persistentes](persistent-sessions-quickstart.md) |
| Ejecutar el motor como servicio | [API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) |
| Llamar a ese servicio desde PHP | [PHP remoto](remote-php-quickstart.md) |
| Llamar al servicio desde JavaScript o TypeScript | [JavaScript y TypeScript](javascript-typescript-quickstart.md) |

¿Quieres ver una aplicación funcionando antes de escribir código? Explora el [Showcase](https://showcase.execkernel.org/).
