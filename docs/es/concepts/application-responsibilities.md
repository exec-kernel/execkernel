---
title: "Responsabilidades y límites de la aplicación"
description: "Distingue las decisiones del grafo de la identidad, los datos, la interfaz y las operaciones de negocio que gestiona tu aplicación."
---

ExecKernel gestiona el progreso por un grafo: comprueba la arista solicitada con la sesión actual, evalúa las reglas pertinentes y devuelve el estado y el payload resultantes. Tu aplicación conecta esa ejecución con las personas, los datos y las operaciones del proceso que estás construyendo.

Por ejemplo, el motor puede aceptar una elección utilizando un valor de disponibilidad que proporciona tu aplicación. Tu aplicación determina de dónde sale ese valor, quién puede realizar la elección y qué debe ocurrir en el sistema que administra el recurso.

## Una selección completada y una reserva real

El grafo del taller presentado en [Modelo de ejecución basado en grafos](https://docs.execkernel.org/es/concepts/graph-execution/) ayuda a elegir cómo asistir. Para la asistencia presencial, la arista `201` selecciona Valencia y lleva del nodo `200` al terminal `300`. En el ejemplo de disponibilidad, esa arista exige `placesAvailable: true`.

Llegar al terminal `300` registra una selección completada en la sesión. Para convertir esa selección en una reserva, tu aplicación necesita además que el sistema que administra las plazas del taller registre esa reserva. Son informaciones distintas: una describe la ejecución del grafo y la otra asigna una plaza a una persona.

El valor del contexto no reserva nada por sí mismo. Una condición comprueba el valor que recibe. Tu aplicación debe obtener datos fiables de disponibilidad y coordinar la operación de reserva con el sistema responsable de esas plazas.

## Qué ocurre alrededor de una elección

Cuando alguien selecciona Valencia, tu aplicación necesita primero saber quién está actuando y si esa persona puede utilizar la sesión y realizar la operación. Un identificador de sesión identifica una ejecución; conocerlo no acredita, por sí solo, el permiso del usuario.

La aplicación también obtiene los datos necesarios para decidir. Para disponer de un valor de disponibilidad fiable, utiliza el sistema que administra las plazas. No debe tratar un valor sin verificar enviado por el navegador como prueba de que existe una plaza.

ExecKernel se ocupa entonces de la decisión del grafo. Comprueba que la arista solicitada sale del nodo actual, aplica las políticas de ejecución configuradas y evalúa las condiciones con los datos pertinentes. Una elección aceptada produce el nuevo estado y un payload correspondiente al destino.

Tu aplicación coordina la operación de reserva con el progreso de la sesión y gestiona su resultado.

## Repartir las responsabilidades

| Necesidad | ExecKernel o su integración | Tu aplicación |
| --- | --- | --- |
| Decidir si se puede recorrer una arista | Evalúa la arista solicitada con el grafo, la sesión, las reglas y las políticas de ejecución. | Elige qué arista solicitar y aporta los datos pertinentes. |
| Establecer la identidad y los permisos de negocio | Utiliza los datos y las políticas disponibles durante la ejecución. | Identifica al usuario y decide si puede acceder a la sesión y realizar la operación de negocio. |
| Obtener datos fiables para decidir | Evalúa condiciones con el contexto aportado o las dependencias configuradas de las reglas. | Elige fuentes fiables y proporciona los valores que necesitan esas condiciones. |
| Conservar el progreso de la sesión | Devuelve un estado nuevo; el SDK local o la API pueden coordinar su almacenamiento. | Configura el almacén, o coordina el guardado si utiliza directamente el motor. |
| Presentar el paso actual o el resultado | Prepara el payload con el grafo y la sesión. | Construye la interfaz y gestiona la interacción del usuario. |
| Reservar una plaza o realizar otra acción de negocio | Proporciona resultados del grafo y mecanismos de extensión que puede utilizar una aplicación. | Realiza la acción en el sistema responsable y determina si se ha completado correctamente. |

El motor tiene protecciones de ejecución, cuyo alcance es el grafo y las políticas configuradas. La autenticación del usuario, la propiedad de una sesión y el permiso para reservar una plaza necesitan las decisiones y los datos de la aplicación.

## Relacionar el estado de sesión y los registros de negocio

El almacén de sesiones conserva la posición de la ejecución, su contexto y su historial. Guardar ese estado no guarda también una reserva en un sistema de reservas independiente. Tu aplicación debe definir cómo se relacionan ambos registros y qué considera una operación completada.

Un evento, una extensión o un webhook pueden conectar una operación del grafo con código de la aplicación o con un servicio externo. Esa conexión sigue necesitando una definición de éxito y de fallo. Obtener un resultado del grafo o enviar una notificación no demuestra, por sí solo, que la operación externa haya terminado correctamente.

[Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/) explica cuándo queda confirmado el progreso de la sesión. Aplica la misma claridad al resultado de negocio que muestras: en un proceso de reserva, presenta la confirmación cuando el sistema que administra las plazas haya confirmado esa reserva.
