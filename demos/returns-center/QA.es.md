# Returns Center — examen de aceptación

[English](QA.md)

La demo utiliza el SDK PHP instalado, el grafo estricto returns-center revisión 1.0.0 y los pedidos sintéticos incluidos. Evergreen es una marca ficticia. La fecha de simulación es fija y se muestra en la UI; no hay pagos, inventario, envíos, reparaciones ni revisión humana real.

## Recorridos reproducibles

| Pedido / artículo | Motivo | Resultado esperado al seleccionar las aristas disponibles |
|---|---|---|
| RC-1042 / auriculares | Ordinario | Devolución o sustitución |
| RC-1042 / auriculares | Defecto | Sustitución, reparación o revisión |
| RC-1042 / teclado | Ordinario | Devolución; sustitución bloqueada |
| RC-1042 / teclado | Defecto | Revisión manual |
| RC-1031 / hervidor | Ordinario | Fuera de plazo, rechazo |
| RC-1028 / mochila | Ordinario | Revisión de excepción |
| RC-1040 / taza | Ordinario | Restricción, rechazo |
| RC-1015 / monitor | Defecto | Reparación o revisión; sustitución bloqueada |
| RC-1003 / hub | Defecto | Revisión fuera de plazo |

El grafo, no esta tabla ni la interfaz, determina la disponibilidad. El candidato del motivo se evalúa sin persistir; el inspector lee exclusivamente el estado consolidado. El copy de bloqueos traduce el motivo informado, con explicaciones específicas solo para aristas de condición única de la revisión 1.0.0. Motivos desconocidos reciben texto genérico sin inferir causa. El inspector mantiene la razón técnica original.

## Ejecución de pruebas

Desde demos, con artefactos/imágenes verificados: SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api. Se levantan cuatro contenedores, se prueban ambos SDK, diseño del grafo, inyección de fallos, API, UI y reinicios, y se elimina únicamente el proyecto desechable. Las pruebas de UI verifican todos los resultados terminales y aristas del grafo entre los escenarios; incluyen idioma, recuperación sin replay, expiración, teclado, viewport 320/390 y diálogos. Axe se usa solo en el harness (WCAG A/AA y 2.1 A/AA en vistas seleccionadas). No equivale a una auditoría manual exhaustiva o certificación de accesibilidad. La prueba de expiración visual simula el error HTTP; TTL real se prueba con reloj inyectado exclusivamente en el test de servicio.

## Límites

Una solicitud por workspace; caducidad real de una hora, limpieza oportunista, estado local con lock de aplicación. Reiniciar con confirmación elimina únicamente la solicitud propia. No garantías distribuidas ni atomicidad entre SQLite y filesystem. El gateway se enlaza por defecto a loopback; configura su origen explícitamente si utilizas otra dirección accesible.
