# Technical Support Assistant — aceptación

[English](QA.md) · [Diseño](DESIGN.es.md) · [API](API.es.md)

Northline Connect es una operadora ficticia. Las observaciones son de fixtures, no mediciones de la conexión del usuario. El SDK JS instalado de ExecKernel consume el API privado y ejecuta el grafo estricto technical-support v1.0.0. No se modifica ningún dispositivo ni se envía un ticket real.

## Recorridos reproducibles

| Escenario | Aristas que se pueden confirmar | Resultado |
|---|---|---|
| Portátil sin Wi-Fi | 101,201,211,501 | Conexión restablecida |
| Las webs no cargan | 101,202,401,411,501 | Conexión restablecida |
| Red doméstica sin conexión | 102,302,321,501 | Conexión restablecida |
| Incidencia del operador | 102,301,311 | Incidencia identificada |
| Incidencia persistente de dispositivo | 101,201,211,502,203 | Repetición 201 bloqueada; escalado |
| Incidencia persistente de red | 102,302,321,503,304 | Repetición 302 bloqueada; escalado |
| DNS responde correctamente | 102,303,402,501 | Conexión restablecida |
| Incidencia persistente de dispositivo (alternativa) | 101,201,211,504 | Escalado directo |

La tabla describe escenarios de prueba, no autoridad de elegibilidad. La interfaz selecciona solo las aristas disponibles del payload; el Cycle Breaker se comprueba también intentando reutilizar la arista directamente con el SDK (EK-SEC-CYC-001, estado intacto). El inspector muestra datos reales y el panel de diagnóstico deriva únicamente observaciones confirmadas de las aristas recorridas; no presenta estado en directo. En móvil el panel se puede desplegar.

## Recuperación

El BFF persiste sus intenciones en SQLite. Además, el frontend registra antes de cada mutación una intención local en sessionStorage (workspaceId público, operación y huella de caso/revisión, sin credenciales). Una recarga de la misma pestaña conserva la incertidumbre del navegador. El estado inicial sin cambios no confirma un inicio o una transición; una lectura vacía no confirma un reset. Una respuesta de reset validada o una identidad nueva de workspace sí permite retirar el bloqueo. El recovery durable del BFF es autoridad para sus operaciones. Si no puede registrar la intención, no envía una mutación. Esta protección de UX no sustituye al ownership, ni es un lock distribuido o entre pestañas, ni garantiza persistencia después de cerrar la pestaña o borrar el almacenamiento.

El inicio cuyo ID remoto no se conoce no puede reconciliarse; el reset requiere reconocimiento explícito del posible huérfano. Se mantiene el límite de 20 inicios inciertos por volumen, TTL de workspace de una hora y limpieza oportunista. Sin retry automático de start/next ni promesas de GC global.

## Examen

Desde demos, con artefactos/imágenes verificados, ejecutar SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api. Incluye SDK remoto real (8 recorridos, 19 aristas, 3 terminales), pruebas de transporte aisladas, API BFF, UI, reinicio y aislamiento de cuatro contenedores, y regresiones del resto del Showcase. La UI cubre las 19 aristas entre los recorridos, ambos ciclos, idioma, recarga, incertidumbre de navegador (intercepción de respuestas por Playwright), teclado y viewports 320/390 px. Axe realiza comprobaciones automatizadas WCAG 2/2.1 A/AA en seis vistas representativas; no certificación de accesibilidad ni revisión manual exhaustiva. Los fallos de transporte del SDK se ejercitan contra el API real en el test de servicio separado.
