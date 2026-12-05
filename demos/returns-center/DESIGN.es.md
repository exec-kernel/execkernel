# Returns Center — diseño funcional

[English](DESIGN.md)

## Objetivo y alcance

Centro de devoluciones de un comercio ficticio, no un servicio real ni una exposición de derechos legales. SDK PHP local instalado de ExecKernel v0.2.0. Una solicitud simulada de un artículo (cantidad uno) por workspace anónimo. El catálogo, los pedidos, los importes y la disponibilidad son fixtures. No pagos, reservas de inventario, envíos, etiquetas, agenda de reparaciones, correos ni aprobaciones humanas reales. Un resultado terminal es una solicitud simulada; la revisión manual no equivale a aprobación. No IA, RBAC ni servicios adicionales.

## Datos y política de demostración

- Catálogo: fixtures/orders.v1.json, 6 pedidos entregados, 7 líneas, precios EUR en céntimos enteros, etiquetas EN/ES. El reloj de simulación fijo del servidor es 2026-11-20T12:00:00Z. Se muestra explícitamente en la UI. Fechas de entrega originales del fixture; no introducir fechas desde navegador ni presentar la simulación como fecha actual.
- El grafo graphs/returns-center.v1.json (graph_code returns-center, graph_id 62002, revisión 1.0.0, DSL/schema 1.0, validación estricta) es la única fuente de las decisiones. Contexto de arranque: order_id, item_id, delivered_at (Unix segundos UTC), ordinary_returnable, replacement_available, repair_supported, exception_available. El servidor obtiene los hechos exclusivamente de los fixtures; el único input de contexto del usuario es reason (changed_mind o defective), mediante candidate preview y transición confirmada. No admitir context arbitrario, precios, flags, timestamp, graphCode, sessionId ni snapshot proporcionados por el navegador.
- Política inventada: devolución ordinaria dentro de 30 días de entrega inclusive si ordinary_returnable=true. Opciones: solicitar devolución/reembolso o sustitución si disponible. Fuera de plazo: revisión de excepción si el fixture habilita exception_available; si no, rechazo. Un artículo excluido de la devolución ordinaria se rechaza en ese camino aunque sea reciente; la incidencia por defecto es independiente.
- Incidencia por defecto dentro de 90 días inclusive: sustitución si disponible, reparación si soportada, revisión manual siempre disponible. Fuera de plazo: revisión manual, sin aprobación automática.
- El motor compara el instante de entrega con su reloj mediante time(source=context[delivered_at], operator=younger_than/older_than). A nivel de segundos enteros, <=30d se expresa con younger_than 2592001; >30d con older_than 2592000; análogamente <=90d 7776001 y >90d 7776000. Así no hay hueco exactamente en el límite. Las comparaciones de flags son context_value. El backend no calcula elegibilidad y JS no evalúa predicados. Cálculo de presentación de antigüedad/precio permitido; no es autoridad.
- Reloj fijo para la simulación de negocio, independiente del TTL de workspace y de la limpieza, que usan reloj real. No llamar al reloj fijo TTL real. El servidor conserva la fecha de simulación y el grafo/revisión en el caso; no se reevalúa una solicitud contra otra fecha durante una reanudación.

## Grafo y acciones

| Nodo | Acción/decisión | Aristas |
|---|---|---|
| 10 | Motivo; preview del candidato antes de confirmar | 101 ordinaria ->20; 102 defecto ->30 |
| 20 | Comprobación ordinaria | 201 dentro de plazo ->40; 202 fuera ->50; 203 restricción ->95 |
| 30 | Comprobación incidencia | 301 dentro de plazo ->60; 302 fuera ->70 |
| 40 | Resolución ordinaria | 401 devolución ->90; 402 sustitución ->91 |
| 50 | Excepción tardía | 501 revisión ->93; 502 rechazo ->95 |
| 60 | Resolución incidencia | 601 sustitución ->91; 602 reparación ->92; 603 revisión ->93 |
| 70 | Incidencia tardía | 701 revisión ->93 |
| 90/91/92/93/95 | Terminales: devolución, sustitución, reparación, revisión, no elegible | Ninguna |

El grafo es acíclico. Una vez confirmada la razón, no hay botón que deshaga una transición: para cambiar pedido o razón se inicia otra simulación tras confirmación de reset. Al presentar una evaluación con una única arista disponible, la UI puede rotular la acción como continuar/ver opciones, pero debe enviar esa arista real; no inventar navegación ni transiciones automáticas. Las opciones bloqueadas son visibles y deshabilitadas, con motivo real cuando se informe; si falta explicación mostrar únicamente que está bloqueada. El inspector puede representar todo el grafo, pero no interpreta aristas futuras como disponibles.

## UX y dirección visual

Ecommerce cálido y editorial, no dashboard técnico. Fondo marfil, superficies blancas, verde pino para acciones, tipografía de sistema con encabezados de carácter (serif de sistema opcional para el título), contraste accesible y espaciado generoso; pictogramas originales SVG por artículo, sin fotos ni recursos externos. Los tokens son propios de Returns Center, no globales. Reutilizar idioma, primitivos y panel InspectorBody de shared de forma optativa. No usar PreparationApp como UI final.

1. Entrada de marca ligera con enlace Showcase, título «Centro de devoluciones», idioma y fecha de simulación. Sección de pedidos: cada pedido muestra fecha, líneas y precios; el visitante elige una línea, con un CTA «Iniciar solicitud». Estado activo/terminal restaurado al recargar; banner «Continuar solicitud» o resultado anterior, no sustituir automáticamente una solicitud existente.
2. Solicitud: panel principal (motivo, comprobación de elegibilidad, resolución, resultado) y resumen fijo/pegajoso del pedido y producto a la derecha en escritorio. En móvil, resumen compacto sobre el contenido, flujo de una columna y controles táctiles. Indicador de etapa derivado del nodo/estado, no de una ruta inventada. Las dos tarjetas de motivo muestran descripción local y candidate preview; mientras se carga, deshabilitar confirmación; solo al confirmar se persiste. Inspector separado con botón discreto, inicialmente cerrado.
3. Evaluación y resolución: decisiones procedentes del payload. No usar edad o flags JS para ocultar acciones; las aristas bloqueadas se presentan como tales. Acciones simples con una descripción y, si aplica, importe de ejemplo de la línea (sin prometer reembolso). El payload del motor gobierna qué se puede seleccionar.
4. Resultado: iconografía/título/explicación según nodo terminal y output real EN/ES; referencia de caso opaca, producto, solicitud simulada y botón «Nueva simulación» con confirmación. La revisión manual es estado final de la demo, no promesa de respuesta posterior. Reset destruye la sesión de ese visitante y crea nuevo workspace; ninguna operación sobre otros pedidos, visitantes o apps.

Boceto escritorio (conceptual, no captura de UI implementada):

```
← Showcase            RETURNS CENTER                 EN | ES
Centro de devoluciones                       Fecha simulada
[1. Pedido] — [2. Motivo] — [3. Resolución] — [4. Resultado]
+-------------------------------------+-----------------------+
| Título de la etapa                  | TU PEDIDO             |
| Texto breve / decisión del motor    | RC-1042               |
|                                     | [imagen] Auriculares  |
| [ Opción disponible              ]  | Entregado 12/11/2026  |
| [ Opción bloqueada · motivo real ]  | 89,00 €               |
|                                     |                       |
| [Continuar]            [Inspector]  | Simulación, no envío  |
+-------------------------------------+-----------------------+
```

## Contrato del backend

Los endpoints, payloads y reglas de recuperación implementados se describen en [API.es.md](API.es.md).

## Comprobaciones

Los recorridos y comandos de validación se mantienen en [QA.es.md](QA.es.md).
