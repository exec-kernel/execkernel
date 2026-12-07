# Milepost Motorworks — aceptación

[English](QA.md) · [Diseño](DESIGN.es.md) · [Contrato BFF](API.es.md) · [Interfaz](UI.es.md)

## Criterios de aceptación

- Recorrer las nueve aristas no destinadas al cierre por caducidad y los terminales confirmado/cancelado en seis rutas completas desde controles reales de la UI. Comparar los IDs recorridos y su historial persistido con el catálogo de inspección del SDK.
- Preparar cuatro sesiones independientes desde UI en nodos 10/20/30/40. Dejar transcurrir las ventanas reales simultáneamente; comprobar nueva disponibilidad, revisión/contexto/historial sin mutación, cero POST automático y cierre explícito por las cuatro aristas correspondientes a terminal 91. En conjunto 13/13 aristas y 3/3 terminales. Sin ajustar reloj, TTL común ni grafo.
- Mantener frontera 86399/86400, agenda UTC, separación de candidato, reelección acotada, rechazo sin cambio de estado, persistencia y traducción. La cuenta atrás es informativa; visualmente limitada a 02:00, conserva límite inclusivo del motor, hasta tres lecturas espaciadas al vencer (sólo si aún no se ha confirmado expiración); nunca autoavanza ni habilita acciones por cálculo local.
- Respuestas perdidas antes/después de escritura, reconciliación de candidato exacto, bloqueo de intento incierto aun tras error genérico de lectura/recarga, reset con identidad de workspace verificada y reconocimiento de posible inicio desconocido. Pérdida de cookie: rechazar mutación, renovar espacio explícitamente, conservar sesión anterior. El TTL del store se examina por separado mediante check-booking-ttl.sh (override temporal en proyecto de prueba). No confundir pérdida de almacenamiento con caducidad de ventana de negocio.
- Teclado a 320 px en español: enlace de salto visible sólo al foco, selección, inicio, cambio de día/franja, confirmación, cancelación con Escape y sin mutación, inspector y retorno de foco, terminal sin desbordamiento horizontal. Las capturas full-page no muestran el enlace de salto desenfocado.
- Axe WCAG 2 A/AA y 2.1 A/AA sobre nueve vistas representativas: servicios, candidato no ofertado, candidato rechazado, revisión, diálogo cancelar, inspector estado, terminal español, calendario móvil español y plazo agotado aún sin cerrar. Sin excluir reglas/elementos. Prueba automatizada parcial, no certificación WCAG ni auditoría manual exhaustiva.
- Comprobación conjunta de cuatro contenedores, SDK reales, todas las regresiones, persistencia al reiniciar y reset entre aplicaciones. Desmontar todos los entornos de prueba al terminar.

## Reproducción

Desde demos, tras preparar la distribución según [RELEASE.md](../RELEASE.md):

```bash
SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api
bash infrastructure/scripts/check-booking-ttl.sh /ruta/checkout-api
```

Ejecutar secuencialmente: cada script crea un proyecto desechable de cuatro contenedores, gateway loopback y elimina los recursos de prueba al terminar. El segundo usa TTL de almacenamiento API=10 s exclusivamente mediante override temporal. Se puede definir SHOWCASE_SCREENSHOT_DIR fuera del repositorio para guardar capturas y JSON de axe. Las pruebas E2E espacian acciones y lecturas para respetar el rate limit real.

Prueba dirigida dentro de un entorno de pruebas ya levantado en el puerto 14330:

```bash
cd infrastructure/testing
SHOWCASE_TEST_URL=http://127.0.0.1:14330 npx playwright test tests/booking-ui.spec.ts
```

Las pruebas de cobertura escriben sólo mediante la UI; las lecturas BFF son oráculo del estado persistido. Las inyecciones controladas de fallo sólo existen en tests. Sin switches de fallo ni reloj manipulable en producción.

## Límites

Agenda ficticia, sin reservas reales, pagos, datos personales ni exclusión de inventario. Sin preview/replay remoto ni atomicidad distribuida. No se deduce un predicado concreto de EK-SEC-NAV-002. Protección de pestaña y backend durable, no lock distribuido. El TTL de store, la edad de sesión y el requisito de antelación son conceptos distintos. La aceptación no autoriza publicación ni despliegue.
