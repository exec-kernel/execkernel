---
title: "Ejemplos y Showcase"
description: "Elige entre las doce demos del Showcase y relaciona lo que haces en pantalla con el grafo, los datos del motor y el trabajo de tu aplicación."
---

El Showcase permite observar ExecKernel dentro de aplicaciones que puedes utilizar en el navegador. Eliges una opción, cambias un dato o completas un proceso y ves cómo responde la ejecución. Las doce demos se agrupan en fundamentos, extensiones y aplicaciones: cada grupo responde a preguntas distintas sobre cómo integrar el motor.

Puedes explorarlas sin instalar ExecKernel. Conviene empezar por una pregunta concreta —por qué cambia una opción, de dónde sale un texto o quién produce un resultado— y comparar la pantalla con los datos que la explican.

## Elige una demo según lo que quieras entender

### Fundamentos: una relación cada vez

Estas cuatro demos aíslan los elementos que tu aplicación utiliza para guiar un proceso.

| Demo | Pregunta que ayuda a responder | Qué cambiar y observar |
| --- | --- | --- |
| [Graph basics](https://showcase.execkernel.org/graph-basics/) | ¿Cómo se pasa de un nodo a otro? | Elige una arista y compara el nodo actual con el recorrido acumulado. |
| [Labels and metadata](https://showcase.execkernel.org/labels-metadata/) | ¿Cómo se convierte el grafo en textos y acciones de una interfaz? | Cambia EN/ES: los textos se actualizan y la posición se conserva. |
| [Terminal outputs](https://showcase.execkernel.org/terminal-outputs/) | ¿Qué recibe la aplicación al terminar? | Elige un tipo de salida y compara sus campos con el mensaje o enlace presentado. |
| [Context and conditions](https://showcase.execkernel.org/context-conditions/) | ¿Por qué una opción está disponible con unos datos y bloqueada con otros? | Cambia `score` y `bonus`; compara la evaluación provisional con el contexto confirmado. |

La [guía de demos básicas](https://docs.execkernel.org/es/examples/basic-demos/) propone un recorrido breve para cada una y explica qué conclusión trasladar a tu aplicación.

### Extensiones: añadir una capacidad concreta

Estas demos permiten observar código que amplía el comportamiento del motor y el código de aplicación que utiliza esa ampliación.

| Demo | Pregunta que ayuda a responder | Qué cambiar y observar |
| --- | --- | --- |
| [Custom rules](https://showcase.execkernel.org/custom-rules/) | ¿Cómo interviene una comprobación escrita por mi aplicación? | Compara cantidades que completan cajas de seis con cantidades que dejan resto. |
| [Chart Lab](https://showcase.execkernel.org/chart-lab/) | ¿Qué cambia al cargar un plugin de presentación? | Introduce las mismas cantidades con y sin plugin y compara los resultados. |
| [Webhook Lab](https://showcase.execkernel.org/webhook-lab/) | ¿Cómo se relaciona un terminal con una notificación HTTP? | Confirma los dos pasos y examina el estado de recepción y el JSON recibido. |
| [QR Pass](https://showcase.execkernel.org/qr-pass/) | ¿Cómo utiliza la aplicación un tipo de salida propio? | Introduce un nombre ficticio y relaciona la salida terminal con el QR y su enlace. |

La [guía de demos avanzadas](https://docs.execkernel.org/es/examples/advanced-demos/) indica también qué archivo abrir en **Source code** para conectar cada resultado con su implementación.

### Aplicaciones: reunir navegación, datos y negocio

Los casos de estudio siguen una experiencia completa y explican cómo se coordinan sus partes. Los datos y las operaciones de negocio pertenecen a la demostración: permiten estudiar la integración sin convertir el resultado mostrado en una devolución, una reserva o una intervención de soporte real.

| Demo | Pregunta central | Caso de estudio |
| --- | --- | --- |
| [Technical Support](https://showcase.execkernel.org/support/) | ¿Cómo convierte la aplicación sus observaciones en un recorrido de diagnóstico? | [Diagnóstico e integración remota](https://docs.execkernel.org/es/examples/technical-support/) |
| [Returns Center](https://showcase.execkernel.org/returns/) | ¿Cómo influyen los datos del pedido en la solución ofrecida y en el expediente? | [Decisiones y estado de negocio](https://docs.execkernel.org/es/examples/returns-center/) |
| [Booking Assistant](https://showcase.execkernel.org/booking/) | ¿Cómo se combinan la agenda, una elección y el plazo para confirmarla? | [Interacción y tiempo](https://docs.execkernel.org/es/examples/booking-assistant/) |
| [Product Configurator](https://showcase.execkernel.org/configurator/) | ¿Cómo afecta una selección a las opciones siguientes y al presupuesto? | [Selecciones dependientes y contexto candidato](https://docs.execkernel.org/es/examples/product-configurator/) |

## Relaciona los controles con la ejecución

En las demos básicas y avanzadas, empieza por **Qué puedes probar**. Esa tarjeta propone una acción sobre los controles de **Ejecución** o sobre el formulario de la demo. Después compara estas vistas:

| Vista o control | Qué te permite comprobar |
| --- | --- |
| **Grafo** | Las conexiones definidas, el nodo actual y la información de disponibilidad que la demo está mostrando. La leyenda distingue esos estados. |
| **Recorrido** | Los nodos y las aristas de las transiciones confirmadas. Cambiar un borrador o consultar una preview no añade un paso. |
| **Actividad** | Una explicación del recorrido reconstruida con el historial confirmado y los datos de la demo. No es un registro completo de callbacks ni de eventos con marcas de tiempo. |
| **Graph JSON** y **FlowDSL** | La definición que utiliza la demo y su representación en ambos formatos. Puedes localizar el nodo, la arista o la condición que explica la pantalla. |
| **Source code**, en las avanzadas | Los archivos de la extensión o integración mostrada. Selecciona un archivo en el visor para leerlo o copiarlo. |
| **EN / ES** | La presentación en cada idioma. En estas demos, cambiar el idioma vuelve a presentar la misma ejecución. |
| **Reiniciar** | Una ejecución nueva para comparar otro recorrido. Cuando aparece una confirmación, acéptala para sustituir el recorrido de esa demo. |

Lee la indicación situada junto al grafo. En **Context and conditions**, por ejemplo, el nodo y el recorrido pueden seguir confirmados mientras las aristas muestran la evaluación de unos datos candidatos. Un cambio de color en una arista no significa que la sesión ya la haya recorrido.

Las aplicaciones de soporte, devoluciones, reservas y configuración tienen sus propios formularios y acciones. Sus casos de estudio explican qué observar en cada interfaz; no necesitas buscar en ellas exactamente la misma disposición de controles.

## Lleva la observación a tu aplicación

En todas estas experiencias hay una conexión que interesa reconocer. La aplicación obtiene o valida datos, pide una operación al motor y utiliza la respuesta para continuar la interacción. El motor evalúa la navegación y devuelve el estado y el **payload**, los datos con los que la aplicación presenta el paso o su resultado.

El detalle que cambia entre demos es qué aporta la aplicación alrededor de esa operación. En **Labels and metadata**, interpreta los textos y los valores de `extras`. En **Chart Lab**, dibuja las series que añade el plugin. En **Webhook Lab**, configura la entrega y muestra lo que ha observado del receptor. Los [límites y responsabilidades de la aplicación](https://docs.execkernel.org/es/concepts/application-responsibilities/) desarrollan esta separación.

Para construir una experiencia pequeña de principio a fin, continúa con [Construir un proceso guiado de varios pasos](https://docs.execkernel.org/es/examples/guided-multi-step-process/). Ese tutorial reúne un formulario, un grafo, el SDK PHP local, la recuperación de la sesión y el registro de una solicitud de préstamo de material.
