# Booking Assistant — diseño funcional

[English](DESIGN.md)

## Producto y frontera

**Milepost Motorworks** (marca ficticia): asistente de citas de taller mecánico, con elección de servicio, calendario de cuatro días, franjas, revisión, confirmación, reanudación y cancelación preterminal. No es un taller real ni una agenda de producción. No hay reservas reales, datos personales, matrículas, pagos, exclusión de inventario, notificaciones, ni garantía de ocupación entre visitantes. Dos sesiones independientes pueden elegir la misma franja sintética. Una confirmación terminal no se modifica ni cancela; reset inicia otra simulación.

React → BFF Fastify de booking → SDK JS/TS RC2 real → API privada. Cuatro contenedores del Showcase, sin servicios ni dependencias nuevos. El motor decide transiciones y resultados; la app aporta hechos de catálogo, reloj de servidor para calcular antelación y persistencia de negocio. No preview remoto, replay, reloj remoto manipulable ni nuevas capacidades del motor.

## Agenda y política ficticias

fixtures/agenda.v1.json: tres servicios bilingües, con duración informativa, no cálculo de capacidad:

| Servicio | Duración |
|---|---:|
| Aceite y filtros | 45 min |
| Revisión del vehículo (no ITV oficial) | 60 min |
| Diagnóstico de averías | 90 min |

El visitante elige un servicio e inicia explícitamente un expediente (una sesión por workspace); el servicio queda fijado. El calendario se ancla a la fecha UTC de created_at de la sesión remota, de D0 a D3, tres horas por día: 09:00, 11:00 y 15:00 UTC. Las fechas se materializan por desplazamiento de día UTC y hora del fixture, nunca fecha enviada por cliente ni nueva fecha en cada restore. Mostrar zona UTC visible y fechas reales calculadas, no representar localización real. D0 ofrece ejemplos con antelación insuficiente (pueden estar ya pasados); D2/D3 siempre contienen alternativas con más de 24 h al iniciar. En cada franja, available_services es un hecho sintético de la agenda, independiente del reloj; D2-1100 no se ofrece para ningún servicio, D3-1500 no se ofrece para aceite, por ejemplo. Duración es información de servicio, no inventar cálculo de capacidad. No cambiar inventario al confirmar.

Política: mínimo **24 h (86.400 segundos) de antelación, inclusive**, al seleccionar y al confirmar. BFF deriva lead_seconds = slot_start_epoch - floor(Date.now()/1000) en cada intento autorizado; el motor compara el número con el umbral. No booleano de elegibilidad calculado por BFF. La franja debe ofrecer ese servicio según fixture. No se ofrece preview remoto de una franja candidata: se selecciona una tarjeta y se solicita explícitamente al motor que la compruebe, incluso si se quiere demostrar rechazo. La disponibilidad sintética de agenda no equivale a disponibilidad de una arista.

Vigencia de la simulación **120 s inclusive desde creación de sesión**, mediante regla real session_age max=120; desde 121 s existe una arista explícita para cerrar como caducada. La vigencia no se reinicia al elegir otra franja, refrescar, cambiar idioma ni recuperar sesión. Es una ventana de confirmación de demostración, no una retención de plaza. Cancelación preterminal siempre disponible, incluso después de agotarse la ventana. El tiempo no mueve el nodo automáticamente: el SDK vuelve a evaluar disponibilidad en restore y next. Si se agota, se ofrece cerrar caducada o cancelar. El terminal confirmado sigue siendo terminal tras transcurrir la ventana. El TTL de store API (3600 s en Compose común) y el TTL de workspace son independientes; no se confunde sesión ausente con un terminal caducado. No tocar configuración de las demás demos. B examinará TTL de store en perfil/entorno aislado si procede y recuperación real sin prometer GC global.

## Grafo real

graphs/booking-assistant.v1.json, code booking-assistant, id 62005, revisión 1.0.0, DSL/schema 1.0, estricto EN/ES. Siete nodos, trece aristas, tres terminales. Contexto plano: service_code inmutable, slot_id, slot_start_epoch, slot_service_available, lead_seconds y slot_reselected. Inicio con slot_id vacío, timestamp 0, disponibilidad false, lead -1 y slot_reselected false. Sólo BFF resuelve estos hechos. No aceptar contexto libre del navegador.

| Nodo | Aristas y destino |
|---|---|
| 10 Selección | 101 seleccionar candidata válida →20; 102 cancelar →92; 103 cerrar caducada →91 |
| 20 Revisión | 201 confirmar →90; 202 volver a elegir →30; 203 cancelar →92; 204 cerrar caducada →91 |
| 30 Nueva elección | 301 seleccionar candidata modificada →40; 302 cancelar →92; 303 cerrar caducada →91 |
| 40 Revisión modificada | 401 confirmar →90; 402 cancelar →92; 403 cerrar caducada →91 |
| 90 / 91 / 92 | Confirmada / caducada / cancelada |

101/301 con candidato de franja, 201/401 con lead_seconds actualizado de franja consolidada; context_value (slot no vacío, epoch positivo, servicio disponible, lead >=86400), más session_age max120. 301/401 requieren slot_reselected=true, escrito sólo en 301. 202 no altera los hechos previos; al volver a elegir se muestra selección anterior como última confirmada en contexto, no plaza reservada. Elegir de nuevo exige candidato explícito (puede ser la misma franja); no hay segundo cambio tras llegar a 40. Todos los pasos de selección, confirmación y cambio 202 están sujetos a ventana de edad; cierres 103/204/303/403 requieren session_age min121. No hay contador externo, Cycle Breaker artificial ni aristas paralelas entre mismo par de nodos. Terminals con outputs bilingües.

**Distinción clave para B/C:** payload de confirmación después de seleccionar usa lead_seconds consolidado, que puede quedar desfasado. Al confirmar BFF recalcula sólo el hecho temporal desde el epoch del slot (y resuelve facts de fixture autorizados); selectEdge evalúa las condiciones reales, no confiar en disponibilidad pasada. Si rechaza, verificar restore y estado intacto, devolver código contractual y explicar rechazo sin atribuir un predicado específico no informado. UI puede mostrar cuenta atrás orientativa a partir de created_at y hora de servidor observada, pero jamás habilitar una arista por su propia comparación de tiempo; refresco explícito y lectura al vencer/recuperar foco, sin autoavanzar ni renovar sesión. La prueba verifica límites exactos de antelación con hechos numéricos de prueba inyectados mediante SDK; no se altera reloj del API. La caducidad de session_age se comprueba esperando tiempo real y consultando availability de SDK.

## Identidad visual

Agenda de un taller moderno ficticio, no dashboard empresarial ni chat. Fondo marfil/arena, tinta azul oscuro, acento cobre/naranja quemado, tipografía de servicio y números horarios tabulares. Cabecera Milepost Motorworks / Service appointments, Simulación, idioma y Showcase. Servicio como tarjetas compactas de duración, calendario horizontal de cuatro fechas con rejilla de franjas y ficha de hora seleccionada; en revisión, resumen de servicio, día, hora UTC, duración, estado de cita y ventana informativa. El paso vigente y el historial se derivan del motor; no inventar estado de reserva o retención.

```text
MILEPOST MOTORWORKS             Service appointments   EN | ES
[Service: Oil & filter · 45 min]       [Demo window 01:48]
┌──────────────────────────────────────┬─────────────────────┐
│ Choose a day · all times UTC         │ Your appointment    │
│ [Thu 26] [Fri 27] [Sat 28] [Sun 29] │ Oil & filter        │
│                                      │ Sat · 09:00 UTC     │
│ [09:00] [11:00] [15:00]              │ 45 min              │
│ Synthetic agenda facts               │ Not confirmed       │
│ [Check selected time]                │ [Cancel booking]    │
└──────────────────────────────────────┴─────────────────────┘
      No real booking · technical inspector (optional)
```

Boceto de fechas ilustrativas, no fechas fijas en código. En móvil, servicio/días/franjas y resumen en una sola columna con teclado y foco restaurados; evitar tabla mensual sobredimensionada. Separar agenda de fixture y candidato de contexto consolidado. No mostrar una cuenta atrás como reserva garantizada ni un rechazo por antelación deducido de un código genérico. Inspector compartido lazy, muestra grafo/payload/estado/historial reales, bloqueos reportados y datos autorizados; sin preview/replay/diagnóstico inventados.

## Contrato del backend

Los endpoints, payloads y reglas de recuperación implementados se describen en [API.es.md](API.es.md).

## Comprobaciones

Los recorridos y comandos de validación se mantienen en [QA.es.md](QA.es.md).
