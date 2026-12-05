---
title: "Booking Assistant · Caso de estudio"
description: "Sigue una reserva confirmada y otra cuyo plazo se agota, y relaciona la agenda de la aplicación con el contexto, las decisiones y la sesión remota."
---

Una reserva guiada necesita combinar datos de agenda con decisiones que cambian durante la interacción: qué franja se ha propuesto, si admite el servicio elegido y si todavía se puede confirmar. ExecKernel puede evaluar esas decisiones y conservar el recorrido. Tu aplicación prepara la agenda, recibe la elección y presenta el resultado.

[Booking Assistant](https://showcase.execkernel.org/booking/) aplica esa separación a una cita de taller simulada. La interfaz se llama **Milepost Motorworks** y permite seleccionar servicio y hora, revisar la cita, modificarla una vez y terminar confirmando, cancelando o cerrando una reserva cuyo plazo se ha agotado. El backend usa el SDK JavaScript para hablar con el motor mediante HTTP.

## Seguir una cita hasta la confirmación

Abre la demo y selecciona **Aceite y filtros**. Al pulsar **Iniciar reserva**, la aplicación crea una sesión en el nodo `10`, «Elige una cita», y muestra la agenda. Las fechas y horas de esta demo están expresadas en **UTC**.

Elige las **09:00 del segundo día posterior al inicio**. Esa franja se identifica como `D2-0900`: el identificador expresa un desplazamiento de dos días respecto de la fecha UTC de inicio, no una fecha fija del calendario.

Antes de enviar la elección, observa la diferencia entre **Cita propuesta** y el resumen **Tu cita**. La propuesta aparece en la zona de selección; la hora del resumen continúa vacía. Pulsar una franja todavía no guarda una decisión del motor.

Pulsa **Comprobar hora elegida**. La aplicación envía la selección por la arista `101`. Si el motor la acepta, aparece el nodo `20`, «Revisa tu cita», y las 09:00 pasan a la selección guardada. Ahora pulsa **Confirmar cita**: la arista `201` lleva al terminal `90`.

![Resultado de una reserva simulada confirmada: cita de Aceite y filtros a las nueve de la mañana, hora UTC, estado Confirmada e historial con Seleccionar cita y Confirmar cita.](../../assets/examples/cards-10/booking-confirmed-es.png)

El historial permite relacionar lo que has hecho con el grafo: `101` guardó la elección de hora y `201` confirmó el resultado del ejemplo. La aplicación muestra el servicio y la fecha junto al contenido terminal. No se ha creado una cita en un taller real.

## De la agenda al contexto que evalúa el motor

Aplicamos aquí la separación de [Contexto, estado de sesión e historial](https://docs.execkernel.org/es/concepts/context-state-history/): el contexto contiene los datos que intervienen en las decisiones; la sesión añade el nodo actual y el recorrido. La agenda completa sigue siendo un dato de la aplicación.

La [agenda del ejemplo](https://docs.execkernel.org/examples/showcase/booking-assistant/agenda.v1.json) define tres servicios y doce franjas relativas a cuatro días. El backend convierte cada franja en una fecha UTC a partir de `createdAt`, la fecha de creación de la sesión. También calcula si esa franja ofrece el servicio elegido. Así, recargar la página más tarde no desplaza la agenda a un nuevo día de referencia.

Cuando el navegador envía un `slotId`, el backend busca ese identificador en la agenda del caso. No acepta del navegador un supuesto tiempo restante ni un indicador de disponibilidad. La función `slotFacts()`, en `backend/src/agenda.ts`, prepara los valores que enviará al motor:

```ts
return {
  slot_id: slot.id,
  slot_start_epoch: slot.startEpoch,
  slot_service_available: slot.offered,
  lead_seconds: slot.startEpoch - now,
  slot_reselected: reselected,
};
```

`slot` es la franja encontrada por la aplicación; `now` es su observación actual del tiempo, en segundos. `lead_seconds` expresa cuánto falta para la cita. `reselected` indica si se está enviando la modificación permitida. Son hechos que la aplicación aporta; las condiciones del grafo deciden si permiten la transición.

En `BookingService.next()`, la sesión remota recuperada se llama `s`, `edgeId` identifica la acción solicitada y `updates` contiene esos valores:

```ts
await s.selectEdge(edgeId, updates);
```

Esta llamada aplica el patrón del [SDK JavaScript y TypeScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/): el backend conserva una sesión del SDK vinculada a la sesión remota y solicita una transición explícita. Después vuelve a leer el estado guardado y construye la respuesta de la aplicación.

Para elegir y confirmar, el grafo exige una franja no vacía, una fecha válida, disponibilidad para el servicio y al menos `86400` segundos de antelación. El backend recalcula `lead_seconds` al confirmar. Haber aceptado una franja unos segundos antes no evita esa nueva evaluación.

Puedes observar un rechazo sin preparar otra aplicación: al elegir **Aceite y filtros**, prueba las 11:00 del segundo día posterior. Esa franja no está ofertada. La interfaz permite proponerla, pero el motor rechaza la transición y la selección guardada no cambia. La aplicación muestra el rechazo; no deduce de un error general cuál de las condiciones fue la responsable.

## El plazo de la interacción es una decisión distinta

La antelación de la cita y el plazo para completar la interacción responden a preguntas diferentes:

| Dato o regla | Pregunta que responde | Política de esta demo |
| --- | --- | --- |
| `lead_seconds` | ¿Cuánto falta para la cita propuesta? | Al menos 24 horas al elegir y confirmar |
| `session_age` | ¿Cuánto tiempo ha pasado desde que comenzó esta reserva? | Elegir, modificar y confirmar con edad ≤ 120 segundos; cerrar por agotamiento con edad ≥ 121 segundos |
| Cancelación | ¿La persona quiere terminar sin confirmar? | Disponible en los cuatro nodos no terminales |

Retomamos la regla explicada en [Condiciones temporales y TimeDSL](https://docs.execkernel.org/es/execution/temporal-conditions/): `session_age` evalúa la edad de la sesión en la operación actual. El contador visible ayuda a orientarse, pero el motor vuelve a evaluar el plazo en cada operación.

![Línea temporal desde la creación de la sesión: seleccionar y confirmar hasta una edad de 120 segundos, y cerrar por agotamiento a partir de 121. El subgrafo muestra 10 a 20 por 101, 20 a 90 por 201 y 20 a 91 por 204.](../../assets/examples/cards-10/booking-window-es.svg)

Para comparar el resultado, pulsa **Reiniciar simulación**, inicia otra reserva y elige de nuevo `D2-0900`. Esta vez, permanece en «Revisa tu cita» hasta que el plazo se agote. La interfaz consulta el estado y muestra que la ventana ha terminado. Si necesitas actualizar esa observación, pulsa **Actualizar estado**.

Todavía sigues en el nodo `20`: consultar no ha recorrido ninguna arista. Pulsa **Cerrar reserva caducada**. Ahora la arista `204` conduce al terminal `91`, «Plazo de reserva agotado».

![Resultado después de cerrar una reserva cuyo plazo ha terminado: estado Caducada e historial con Seleccionar cita y Cerrar reserva caducada. La hora previamente elegida permanece visible.](../../assets/examples/cards-10/booking-expired-es.png)

La hora guardada sigue visible porque forma parte de lo que ocurrió en este caso. El cambio de resultado se debe al tiempo transcurrido, aunque la franja siga figurando en la misma agenda. El temporizador de la interfaz solo provoca lecturas: el cierre requiere la acción explícita de la persona.

Este plazo de negocio tampoco significa que el almacén haya eliminado la sesión. La demo necesita conservarla para mostrar el cierre. La diferencia entre condiciones temporales, expiración del estado y retención se desarrolla en [Expiración de sesiones, historial y retención](https://docs.execkernel.org/es/state/expiration-history-retention/).

## Modificar una vez, conservando lo ya elegido

Desde la primera revisión, **Volver a elegir cita** recorre la arista `202` hasta el nodo `30`. La interfaz conserva la hora anterior en el resumen y permite proponer otra. Solo cuando el motor acepta `301` pasa a la revisión final, nodo `40`, con `slot_reselected: true`.

| Etapa | Acción | Resultado |
| --- | --- | --- |
| Revisión inicial, `20` | `202`: volver a elegir | Nodo `30`; la selección anterior sigue guardada |
| Nueva elección, `30` | `301`: enviar otra franja | Nodo `40`; la nueva franja sustituye a la anterior |
| Revisión final, `40` | `401`: confirmar | Terminal `90` |
| Revisión final, `40` | `402`: cancelar / `403`: cerrar caducada | Terminal `92` / `91`, respectivamente |

No hay otra acción de modificación en `40`. La estructura del [grafo de Booking Assistant](https://docs.execkernel.org/examples/showcase/booking-assistant/booking-assistant.v1.json) expresa ese límite mediante dos etapas de revisión. Modificar no inicia otra sesión ni reinicia su plazo.

## Agenda, expediente y sesión remota

La demo reúne tres piezas con funciones distintas:

| Pieza | Qué conserva o calcula | Cómo participa en la pantalla |
| --- | --- | --- |
| Agenda de la aplicación | Servicios, franjas, fechas UTC y oferta por servicio | Alimenta el calendario y los datos de la cita |
| Expediente del backend | Identidad del caso, propietario, servicio y vínculo con la sesión remota; revisión e intención de una operación pendiente | Permite recuperar el caso del visitante y comprobar qué estado está confirmado |
| Sesión de ExecKernel | Nodo, contexto, historial y marcas temporales | Determina acciones disponibles y contenido del resultado |

Al recargar, el backend recupera la sesión remota y comprueba su correspondencia con el expediente. Cambiar de idioma vuelve a presentar ese mismo recorrido. El navegador no tiene que reconstruirlo repitiendo las elecciones.

Si una respuesta de escritura se pierde, la aplicación consulta el estado y trata de reconciliar el resultado. Mientras no pueda verificarlo, presenta la incertidumbre y bloquea nuevas acciones. La [guía de concurrencia y revisiones](https://docs.execkernel.org/es/state/concurrency-revisions/) desarrolla cómo distinguir una revisión guardada de una acción pendiente.

Esta coordinación protege la interacción de ese caso. Una reserva real también necesitaría que la aplicación gestionase la ocupación de plazas y confirmase el efecto en su agenda de negocio. En esta demo, visitantes independientes pueden elegir la misma franja sintética: el terminal confirma el recorrido simulado, sin reservar inventario compartido.
