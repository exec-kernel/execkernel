# Product Configurator — aceptación

[English](QA.md) · [Diseño](DESIGN.es.md) · [API](API.es.md)

Vector Workstations es una tienda ficticia. Los componentes, precios y requisitos de perfil no representan asesoramiento técnico ni compatibilidad de equipos comerciales. El SDK PHP local instalado ejecuta el grafo product-configurator v1.0.0. No hay compra, pago, inventario ni envío.

## Recorridos reproducibles

| Perfil y presupuesto | CPU / placa / RAM / GPU / PSU | Acción final | Total EUR |
|---|---|---|---:|
| Virtualización 1000 | L4 / L4 / DDR4 64 / 8 / 650 | Dentro de presupuesto (601) | 1000 |
| Virtualización 1000 | L4 / L4 / DDR4 64 / 12 / 650 | Aceptar exceso (602) | 1170 |
| Vídeo 1500 | A5 / A5 / DDR5 64 / 16 / 850 | Cambiar a GPU 12 (702), finalizar 801 | 1450 |
| IA 1500 | A5 / A5 / DDR5 32 / 16 / 850 | Conservar GPU (704), aceptar exceso 802 | 1650 |
| Desarrollo 1000 | L4 / L4 / DDR4 32 / 12 / 650 | Cambiar a GPU 8 (701), finalizar 801 | 920 |
| Desarrollo 2200 | A5 / A5 / DDR5 32 / 8 / 850 | Cambiar a GPU 16 (703), finalizar 801 | 1650 |

Se confirma cada pieza y su continuación real. Las seis configuraciones de la prueba visual comprueban las aristas recorridas contra el grafo de inspección (39) y ambos resultados terminales. Los ocho recorridos del SDK verifican además 119 previews y 88 rechazos sin escritura. Solo el motor determina disponibilidad. En las tarjetas se explica la familia de restricciones de un bloqueo context_value_failed de la revisión 1.0.0; si la causa es desconocida se muestra un mensaje genérico, no se deduce una condición específica ni se reimplementan predicados. El motivo técnico original sigue en los datos de evaluación; el inspector muestra exclusivamente el estado consolidado.

## Persistencia y UI

Preview por lote contra la misma revisión, coste proyectado separado del consolidado. El perfil y presupuesto se fijan al inicio. El resumen móvil mantiene el total y el saldo visibles, con componentes guardados desplegables y el detalle del candidato junto a la confirmación. Una sola reconsideración de GPU; el resto de piezas se mantiene. Sin nueva compra ni modificación real de hardware.

Intención local no secreta en sessionStorage antes de mutar: mantiene el bloqueo de UX tras recarga de la misma pestaña si no se conoce el resultado. El backend sigue siendo la autoridad; no hay garantía de lock entre pestañas o tras borrar almacenamiento. Si se pierde una respuesta no se repite automáticamente. Un reset ambiguo exige confirmar la nueva identidad del workspace o reiniciar explícitamente; una lectura vacía no demuestra éxito. Ante caducidad de workspace informada, la renovación es explícita; leer el estado no desbloquea la mutación hasta renovar. Las pruebas de UI simulan pérdida/errores HTTP; la persistencia y TTL reales se comprueban por separado con inyección de fallos aislada en el store.

## Examen

Desde demos con artefactos/imágenes preparados, ejecutar SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api. Incluye pruebas del grafo, fallos de almacenamiento, API HTTP y navegador, reinicio real y aislamiento de los cuatro contenedores y regresiones del Showcase. QA de teclado y móvil 320/390 px y axe WCAG 2/2.1 A/AA en siete vistas representativas. Las comprobaciones automatizadas no constituyen certificación de accesibilidad ni auditoría manual exhaustiva. Los recursos de pruebas son desechables; no se modifica el despliegue histórico ni se publican artefactos.
