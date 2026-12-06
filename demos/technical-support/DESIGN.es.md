# Technical Support Assistant — diseño funcional

[English](DESIGN.md)

## Propósito

Asistente guiado de diagnóstico de conectividad para una operadora ficticia (marca **Northline Connect**). La aplicación simula una conversación de soporte y comprobaciones en un entorno controlado. No ejecuta comandos de red, no consulta la conexión real, no modifica DNS, router ni dispositivos, y no comunica incidencias reales. Los hechos son fixtures, no resultados de mediciones del visitante.

La aplicación es un ejemplo del SDK JavaScript sobre HTTP; React habla solo con su backend Fastify. El BFF habla con el API privado RC2 mediante el SDK instalado. No se exponen credenciales, IDs internos ni endpoints del motor al navegador. Cuatro contenedores compartidos del Showcase, sin servicios nuevos.

## Escenarios

Los siete escenarios de fixtures/scenarios.v1.json son bilingües. El visitante selecciona un caso, y el BFF construye el contexto autorizado a partir del fixture, incluyendo scenario_id y seis escalares: scope (device/network), wifi_connected, operator_incident, router_online, dns_ok, connection_restored. No se aceptan hechos arbitrarios del cliente. Cada escenario mantiene observaciones y resultado de verificación reproducibles; no se presentan como mediciones reales. La UI muestra solo las observaciones apropiadas al paso y el inspector puede mostrar el contexto técnico completo autorizado.

| Caso | Recorrido esperado |
|---|---|
| wifi-reconnect | Dispositivo → Wi-Fi desconectado → reconectar → verificar → resuelto |
| dns-refresh | Dispositivo → Wi-Fi conectado → DNS fallido → actualizar DNS → verificar → resuelto |
| router-restart | Red → router desconectado → reiniciar → verificar → resuelto |
| operator-incident | Red → incidencia del operador → identificar incidencia |
| device-persistent | Dispositivo → reconectar → verificar → repetir diagnóstico → arista usada bloqueada → derivar |
| network-persistent | Red → reiniciar router → verificar → repetir diagnóstico → arista usada bloqueada → derivar |
| dns-ok | Red → router conectado → DNS correcto → verificar → resuelto |

También puede derivarse directamente al soporte desde los nodos de diagnóstico o verificación cuando su arista se ofrece. No se reserva ni se promete una respuesta humana.

## Grafo

graphs/technical-support.v1.json: graph_code technical-support, graph_id 62001, revisión 1.0.0, DSL/schema 1.0, EN/ES, validación estricta. 12 nodos, 19 aristas, 3 terminales. Las condiciones context_value de los hechos deciden qué aristas están disponibles; la aplicación no las recalcula. El usuario confirma acciones devueltas por el motor. Las etiquetas reales se usan para las opciones; las descripciones de la aplicación son copy de presentación, no nuevas reglas.

| Nodo | Aristas y destinos |
|---|---|
| 10 Alcance | 101 dispositivo →20; 102 red →30 |
| 20 Dispositivo/Wi-Fi | 201 desconectado →21; 202 conectado →40; 203 derivar →93 |
| 21 Reconexión | 211 reconectar/comprobar →50 |
| 30 Red/router | 301 incidencia operador →31; 302 router offline →32; 303 online →40; 304 derivar →93 |
| 31 Incidencia | 311 confirmar →92 |
| 32 Reinicio router | 321 reiniciar/comprobar →50 |
| 40 DNS | 401 fallido →41; 402 correcto →50 |
| 41 Actualización DNS | 411 actualizar/comprobar →50 |
| 50 Verificación | 501 éxito →90; 502 repetir dispositivo →20; 503 repetir red →30; 504 derivar →93 |
| 90/92/93 | Terminales: conexión restablecida, incidencia identificada, soporte técnico |

Cycle Breaker: se permite volver a un nodo, pero no atravesar una arista que ya se utilizó durante la sesión. En los casos persistentes se vuelve a 20 o 30 y se recibe availability=blocked con disabledReason=cycle_blocked para 201 o 302. La arista de derivación queda disponible; la UI explica el bloqueo y conserva el detalle técnico en el inspector. La prueba negativa intenta una segunda selección directamente con SDK real, comprueba EK-SEC-CYC-001 (HTTP 409), restaura y verifica que no cambió el estado. No confundir con un botón Atrás, un límite de número de visitas o una regla de la aplicación. El grafo proporciona una salida; Cycle Breaker por sí solo no garantiza alcanzar un terminal.

## UX

Estética de operadora de telecomunicaciones, clara, azul eléctrico y blanco, tipografía sans-serif, tarjetas compactas de señales y una conversación de diagnóstico con transcript y acciones en el panel principal. Nada de la estética ecommerce ni del checkout por etapas de Returns Center. Cabecera de marca, caso simulado/idioma y enlace Showcase. Selector de siete escenarios con síntomas (no revelar la solución en la tarjeta). En el flujo, columna lateral de estado de diagnóstico (dispositivo, Wi-Fi, operador/router, DNS, verificación), únicamente pruebas realizadas según el historial real; los resultados futuros permanecen sin comprobar. Centro: mensajes guiados y botones de respuesta derivados del payload. Un botón de inspección opcional abre el InspectorBody con grafo/estado/historial reales; distinguir visitada de disponible y bloqueada. Mostrar un aviso específico al revisitar un paso con una arista bloqueada por ciclo, y salida explícita de escalado; no autoavanzar. Terminal con resultado real, resumen del recorrido, reset confirmado. Móvil: conversación de una columna y panel de señales compacto/expandible. Accesibilidad por teclado, EN/ES y responsive. No usar PreparationApp como UI final.

Boceto conceptual de escritorio:
    NORTHLINE CONNECT    Support / Simulated case     EN | ES
    ┌───────────────────┬──────────────────────────────────────┐
    │ Diagnostic status │ Support conversation                  │
    │ Device        ✓   │ Let's check the device and Wi-Fi.    │
    │ Wi-Fi         !   │ [Wi-Fi is disconnected]              │
    │ Router        —   │ [Check DNS · unavailable]            │
    │ DNS           —   │ [Escalate the device issue]          │
    │ Verification  —   │                                     │
    │ Technical inspector│ Latest confirmed step / actions     │
    └───────────────────┴──────────────────────────────────────┘
El transcript se reconstruye de historia/identidad del grafo y etiquetas realmente recorridas; no inventar eventos ni traces. Diferenciar resultado de fixture mostrado de estado ejecutado.

## Contrato del backend

Los endpoints, payloads y reglas de recuperación implementados se describen en [API.es.md](API.es.md).

## Comprobaciones

Los recorridos y comandos de validación se mantienen en [QA.es.md](QA.es.md).
