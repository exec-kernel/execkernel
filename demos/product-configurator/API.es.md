# Product Configurator — contrato del backend (SDK PHP local)

[English](API.md) · [Diseño](DESIGN.es.md)

Rutas relativas a /configurator/api. JSON sin caché; catálogo, requisitos y precios ficticios. No se ejecuta ninguna compra.

| Método | Ruta | Entrada | Respuesta |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie si existe | app, workspaceId, expiresAt; cookie si procede |
| GET | /catalog | — | catálogo v1 completo, perfiles, presupuestos, componentes y pack fijo |
| GET | /case | lang=en/es opcional | {case: CaseView o null} |
| POST | /case | profileId, budgetMinor (entero), lang | 201 {case: CaseView} |
| POST | /case/preview | caseId, revision, lang; sku opcional | 200 PreviewView |
| POST | /case/next | caseId, revision, edgeId, lang; sku cuando corresponde | 200 {case: CaseView} |
| GET | /inspection | lang=en/es opcional | mode, graphCode, provenance, graph; state/payload consolidados si hay caso |
| POST | /workspace/reset | vacío o {} | nuevo workspace y cookie |

Abrir workspace antes de iniciar. POST exige Origin exacto, JSON objeto y campos permitidos, salvo reset con cuerpo vacío. Cookie HttpOnly/SameSite Strict, Secure si configurado, Path=/configurator/. Handle opaco no autoriza acceso sin cookie válida. Una configuración por visitante, sin creación implícita de autoridad en mutación caducada.

## CaseView y PreviewView

CaseView: caseId (32 hex), revision (64 hex, precondición del estado, no graphVersion), graphCode, currency, profileId, budgetMinor, configuration {selected: objeto por categoría, baseBundle, totalMinor, remainingMinor}, category (cpu/board/ram/gpu/psu o null), state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, payload real localizado (type,nodeId,title,subtitle,description y edges con id/from/to/labels/availability/enabled/disabledReason o disabled_reason según informe SDK, u outputs terminales).

PreviewView: caseId, revision, nodeId, category, provenance=candidate-preview, options. Cada opción contiene sku, edge real del motor, candidate (patch factual propuesto), projectedTotalMinor, projectedRemainingMinor y deltaMinor respecto al consolidado. No SKU significa evaluar todas las piezas de la categoría actual (máximo cuatro); con SKU solo esa pieza. Cada evaluación es independiente, contra el mismo estado y revisión bajo lock, sin escritura. Solo se permite preview en nodos de selección 10/20/30/40/50/70. La arista incondicional 704 de mantener GPU se ofrece en el payload consolidado, no es una pieza candidata. La UI no debe interpretar disponibilidad sin candidato como incompatibilidad definitiva.

Next reconstruye el candidato desde catálogo y estado real. Valida categoría y correspondencia de edge/SKU, requiere SKU en selección salvo 704, rechaza SKU en confirmaciones y resumen. Las reglas del grafo determinan compatibilidad y presupuesto; la aplicación solo proyecta hechos y calcula importes en céntimos enteros. Reconsiderar GPU reemplaza su precio, conserva fuente y initial_gpu_id. La elección y su continuación son dos transiciones confirmadas distintas. No aceptar hechos, precio, saldo, contexto, snapshot ni ID interno desde cliente. El inspector no muestra el candidato como estado consolidado.

## Persistencia y recuperación

FilesystemSessionStore instalado, SQLite de ownership/metadata, lock flock por app con espera acotada de 2 segundos. Intención durable de inicio con ID interno preasignado, reconciliación leyendo store después de error; intención de borrado conservada hasta ausencia confirmada. Estado activo perdido falla cerrado. Metadata fija la revisión del grafo y huella conjunta de archivos de catálogo/grafo; cambios de definición no reinterpretan una sesión existente. Revision de la app es hash de estado con salt handle; preview/lectura/idioma no cambian revisión. No atomicidad entre archivos y SQLite ni lock distribuido.

TTL real workspace 3600 s; cleanup oportunista acotado a 8 casos vencidos y 32 visitantes vacíos por pase, además de poda compartida. Fallos persistentes de borrado retienen ownership y pueden requerir mantenimiento. No scheduler ni servicios nuevos. Ante error de resultado incierto, leer GET /case antes de actuar; no repetir una mutación automáticamente.

Errores 400 inputs o edge/SKU discordante, 403 origen, 404 componente/caso, 409 workspace_required/case_exists/stale_revision/case_terminal/preview_not_available, 415 JSON requerido, 422 transition_rejected con EK-SEC-NAV-002 y estado confirmado intacto, 503 workspace_busy/workspace_unavailable/case_reconciliation_required. Código real ekCode cuando procede, no detalles crudos ni credenciales.

## Comprobaciones

SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api desde demos tras preparar la distribución según RELEASE.md. Incluye grafo, pruebas del servicio con fallos antes/después de guardar/borrar, pruebas HTTP, restart y aislamiento. El frontend consume previews por lote sin mutar la configuración guardada; confirmación y continuación son transiciones separadas. El inspector opcional muestra solo estado consolidado. Las intenciones locales por pestaña impiden repetir mutaciones a ciegas tras recarga.
