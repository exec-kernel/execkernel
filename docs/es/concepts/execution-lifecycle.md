---
title: "Ciclo de ejecución y estado confirmado"
description: "Sigue una sesión desde su primer nodo hasta un terminal y comprende cuándo se puede confirmar un avance."
---

Una sesión empieza en la raíz de un grafo. Tu aplicación obtiene el paso actual, solicita una elección y recibe su resultado. Una vez guardado el estado nuevo, puede presentar el avance confirmado y repetir el ciclo hasta que la sesión llegue a un terminal.

Este ciclo permite continuar un proceso a lo largo de varias interacciones. La persona que utiliza tu aplicación puede realizar una elección ahora y otra más tarde; el estado conservado de la sesión indica al motor desde dónde continuar.

## Del primer paso a un terminal

Al iniciar una sesión se crea su estado inicial en la raíz del grafo, con el contexto aportado y un historial que contiene ese nodo de inicio. El resultado también describe qué puede presentar la aplicación en esa posición: por ejemplo, un título y unas opciones.

Tu aplicación utiliza ese resultado para mostrar el paso actual o decidir su próxima acción. Consultar las opciones no desplaza la sesión. El avance se produce cuando la aplicación solicita una arista concreta, aportando datos nuevos para esa elección si los necesita.

El motor comprueba entonces la petición con el grafo y la sesión. Si acepta la elección, devuelve el nuevo estado y un payload correspondiente al destino. La integración guarda ese estado para que la siguiente interacción pueda continuar desde esa posición.

Tu aplicación ya puede presentar el resultado aceptado. En un nodo ordinario, puede mostrar las siguientes opciones y esperar otra petición. En un terminal, la navegación ha finalizado y puede presentar las salidas asociadas a él. Un terminal sin salidas completa igualmente el recorrido.

El ciclo es el mismo tanto si las elecciones proceden de una persona como si las realiza la lógica de tu aplicación. Cada avance se solicita expresamente.

## Cuándo queda confirmado un avance

Evaluar una elección y conservar su resultado son dos partes de la operación. Un cálculo que acepta una arista indica cuál debe ser el siguiente estado. Para contar con ese progreso en una interacción posterior, el estado también debe quedar registrado en el almacén de sesiones configurado.

Quién coordina ese trabajo depende de la integración descrita en [Arquitectura y componentes](https://docs.execkernel.org/es/concepts/architecture/):

| Integración | ¿Quién conserva el estado? | ¿Qué confirma una operación completada con éxito? |
| --- | --- | --- |
| Motor PHP directo | Tu aplicación guarda el estado que devuelve el motor. | El motor ha aceptado la elección. Tu aplicación todavía debe confirmar su propia operación de almacenamiento. |
| SDK PHP local | El SDK coordina la ejecución y el almacén de sesiones configurado. | Al crear y avanzar sesiones, el guardado queda confirmado antes de que el SDK devuelva el resultado. |
| API HTTP con sesiones guardadas | La API coordina la ejecución y el almacenamiento de sesiones en el servidor. | Al crear y avanzar sesiones, la API confirma el guardado antes de preparar la respuesta de éxito. |

Tu aplicación debe utilizar ese resultado confirmado cuando presente un paso como completado. Si integra el motor directamente, recibir su resultado todavía no confirma que se haya guardado el estado.

El almacén elegido determina cómo se conserva ese estado. La confirmación significa que el almacén configurado ha aceptado la operación; [Almacenes de sesiones](https://docs.execkernel.org/es/state/session-stores/) desarrolla las opciones de almacenamiento.

## Continuar desde el progreso conservado

En una interacción posterior, la integración recupera el estado conservado y el grafo correspondiente. El nodo actual, el contexto y el historial permiten continuar la misma sesión en lugar de comenzar de nuevo en la raíz.

Si una operación falla o tu aplicación no recibe respuesta, debe comprobar el estado actual de la sesión antes de presentar un resultado supuesto. Un error, por sí solo, no demuestra que no se haya guardado nada. [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) trata esas situaciones.

Para conocer las llamadas con las que se inicia, consulta y avanza una sesión, continúa con [Inicio y navegación de sesiones](https://docs.execkernel.org/es/execution/session-navigation/).
