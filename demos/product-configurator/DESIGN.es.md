# Product Configurator — diseño funcional

[English](DESIGN.md)

## Propósito y límites

Configurador de estaciones de trabajo de una tienda ficticia, marca **Vector Workstations**. SDK PHP local de ExecKernel instalado. El visitante selecciona un perfil de uso, presupuesto y componentes. El grafo determina compatibilidad, disponibilidad de transiciones y resultado de presupuesto; catálogo y aritmética de precios pertenecen a la aplicación. No es asesoramiento de hardware real: plataformas L4/A5, nombres, especificaciones, precios, requisitos de perfil y mínimos de fuente son inventados, deliberadamente simplificados. No stock, compra, pago, envío ni promesa de rendimiento o compatibilidad de equipos comerciales.

## Catálogo

fixtures/catalog.v1.json: 13 opciones seleccionables en 5 categorías, más un pack fijo de caja, refrigeración y SSD 1 TB (240 EUR). Precios minor units EUR, cantidad uno por categoría. Dos plataformas: CPU L4 8 núcleos (160 EUR), CPU A5 12 núcleos (280 EUR); placas L4 DDR4 (110), A5 DDR5 (180); DDR4 32/64 GB (70/150), DDR5 32/64 GB (110/190); GPU Vector 8/12/16 GB (250/420/700); PSU 650/850 W (90/140). El requisito mínimo de fuente representa la estación completa ficticia con esa GPU, no una estimación eléctrica real. El presupuesto elegible es 1.000, 1.500 o 2.200 EUR.

| Perfil | Restricción adicional de ejemplo |
|---|---|
| Desarrollo | Ninguna |
| IA local | VRAM mínima 16 GB |
| Virtualización | RAM mínima 64 GB |
| Vídeo | VRAM mínima 12 GB |

Todas las demás restricciones se expresan en aristas de ExecKernel: socket CPU/placa, generación RAM/placa, perfil/GPU o RAM, potencia fuente requerida por GPU. Los perfiles son presets de demostración, no requisitos universales de esas aplicaciones.

## Contrato del grafo

graphs/product-configurator.v1.json: graph_code product-configurator, id 62003, revisión 1.0.0, DSL/schema 1.0, strict_validation, EN/ES. 27 nodos, 39 aristas y 42 condiciones context_value. ExecKernel no admite aristas paralelas entre mismo origen y destino; cada opción tiene su nodo de confirmación y una única continuación real. No se modifica el motor. No es necesario mostrar 27 etapas en la UI: son estados internos, no categorías distintas.

| Nodo | Opciones / destino |
|---|---|
| 10 CPU | 101/102 |
| 20 Placa | 201/202; socket de CPU |
| 30 RAM | 301-304; generación y perfil |
| 40 GPU | 401-403; perfil |
| 50 PSU | 501/502; mínimo de fuente |
| 60 Resumen | 601 dentro ->90; 602 excede ->91; 603 reconsiderar ->70 |
| 70 Reconsiderar GPU | 701-703 alternativa compatible con perfil y PSU ya seleccionada, distinta de initial_gpu_id; 704 mantener |
| 80 Resumen revisado | 801 dentro ->90; 802 excede ->91; no nueva reconsideración |
| 90/91 | Configuración compatible según simulación dentro/encima de presupuesto, sin compra |

Para cada arista de selección e de los nodos 10-50 y 70 se llega al nodo 1000+e, con continuación 2000+e a la siguiente categoría o resumen. Se confirma primero el candidato con una transición real; en ese nodo se muestra la selección consolidada y se pulsa continuar. No fingir progreso ni convertir dos transiciones en una operación atómica. El grafo es acíclico; reconsideración de una sola GPU (no deshacer historia ni modificar CPU/placa/RAM/PSU). Mantener GPU permite salir si no existe alternativa. Si se quiere cambiar cualquier otro componente o reconsiderar de nuevo, reset explícito. El resultado de presupuesto no rechaza una configuración compatible por precio; exige aceptación explícita de excederlo.

## Contexto y preview

Arranque con profile, budget_minor, total_minor del pack fijo, remaining_minor = budget - total. El servidor valida profile/budget en catálogo. En cada categoría solo permite un SKU de esa categoría, resuelve hechos desde fixture y obtiene el candidato: choice, identificador de categoría (cpu_id/board_id/ram_id/gpu_id/psu_id), cpu_socket, board_memory, ram_gb, gpu_vram_gb, gpu_min_psu_w, psu_w según corresponda. initial_gpu_id se fija solo al confirmar GPU inicial; reconsideración conserva initial_gpu_id y fuente y actualiza GPU. Recalcular total_minor sumando exactamente pack fijo más precios de IDs confirmados y candidato (sustituir, no sumar dos GPU), remaining_minor como resta. No calcular elegibilidad con PHP/JS. La arista contiene condición choice == SKU y restricciones sobre hechos previos; no aceptar par edge/SKU discordante. Para una opción, getPayload(graph,state,lang,contextUpdates: candidate) determina disponibilidad real de esa arista y no escribe estado. En nodo 70, mantener es una arista incondicional además de la alternativa disponible. Para mostrar tarjetas disponibles/bloqueadas se evalúa cada candidato independientemente contra el mismo estado/revisión, no se interpreta el payload sin candidato como incompatibilidad definitiva. La fuente de la disponibilidad es la respuesta del motor para cada candidato. El candidato muestra importe proyectado y delta, nunca se confunde con estado persistido. Al confirmar se reconstruye el mismo candidato desde datos de servidor y se usa SDK navigate; el motor revalida. No contexto, precio, socket, flags, presupuesto arbitrario, estado ni ID interno enviados por cliente. No prometer soporte de comparaciones contexto-a-contexto: umbrales de GPU, PSU y perfiles son literales del grafo coherentes con el catálogo; la app aporta solo aritmética y hechos.

## Dirección visual

Identidad diferenciada de las anteriores: configurador hardware premium de estética oscura, gris grafito/violeta, tipografía sans y monoespaciada para especificaciones, galería de piezas con ilustraciones SVG originales, panel de configuración y precio en vivo. No copiar checkout ni chat. Entrada: seleccionar perfil de uso y uno de tres presupuestos; descripción de presets sintéticos. Vista principal de escritorio: rail lateral de categorías, grid de productos con ficha técnica, filtro visual de opciones (bloqueadas permanecen visibles, sin ocultar), preview de pieza seleccionada y subtotal proyectado, configuración consolidada a la derecha. En móvil, una columna con resumen compacto y acciones accesibles. Selector EN/ES, inspector opcional real de grafo/estado, candidato separado, no inventar explicaciones que el motor no informe. Cada elección tiene confirmación y continuación real; el usuario ve el estado guardado. Resumen de cinco piezas + pack fijo con desglose, saldo, opción de aceptar exceso claramente rotulada o reconsiderar GPU una vez. Después de reconsiderar se muestra diferencia de precio y componentes; resultado terminal real y nueva simulación tras confirmación.

Boceto conceptual (no captura):
    VECTOR WORKSTATIONS                 EN | ES
    [Perfil IA local]   [Presupuesto 1.500 EUR]
    CPU         ┌─────────────────────────┬─────────────────┐
    Placa       │ GPU / opciones          │ CONFIGURACIÓN   │
    RAM         │ [Vector 8] [Vector 12]  │ CPU ✓           │
    GPU  >      │ bloqueada  bloqueada    │ Placa ✓         │
    Fuente      │ [Vector 16 · 16 GB]     │ RAM ✓           │
    Resumen     │ disponible · preview    │ GPU candidato   │
                │ [Confirmar selección]   │ Total / saldo   │
                └─────────────────────────┴─────────────────┘

## Contrato del backend

Los endpoints, payloads y reglas de recuperación implementados se describen en [API.es.md](API.es.md).

## Comprobaciones

Los recorridos y comandos de validación se mantienen en [QA.es.md](QA.es.md).
