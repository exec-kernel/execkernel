# Returns Center — contrato del backend

[English](API.md) · [Diseño](DESIGN.es.md)

Rutas relativas a /returns/api. Respuestas JSON sin caché. Simulación de comercio ficticio.

| Método | Ruta | Entrada | Respuesta correcta |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie si existe | app, workspaceId, expiresAt; crea cookie si procede |
| GET | /orders | — | simulationClock, currency, orders |
| GET | /case | lang=en/es opcional | {case: CaseView o null} |
| POST | /case | orderId, itemId, lang | 201 {case: CaseView} |
| POST | /case/preview | caseId, revision, reason, lang | {caseId, revision, candidate, provenance, payload} |
| POST | /case/next | caseId, revision, edgeId, lang; reason solo nodo 10 | {case: CaseView} |
| GET | /inspection | lang=en/es opcional | mode, graphCode, provenance, graph; state/payload si hay caso |
| POST | /workspace/reset | vacío o {} | nuevo workspace; rota cookie |

Abrir workspace antes de iniciar caso. Todos los POST requieren Origin exacto. JSON objeto con campos permitidos; reset admite cuerpo vacío. Cookie opaca HttpOnly/SameSite Strict, ruta /returns/, Secure si configurado. Handle público no concede autoridad: se comprueba propiedad con cookie válida. Las mutaciones no crean automáticamente una sesión nueva al caducar.

CaseView: caseId (32 hex), revision (64 hex, precondición de estado, no graphVersion), graphCode, simulationClock, currency, order {id,deliveredAt}, item {id,name:{en,es},sku,price_minor,quantity,artwork}, state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, payload. Payload: type, nodeId, title, subtitle, description; edges con id/from/to/labels/availability/enabled/disabled_reason según respuesta real, u outputs terminales. La UI usa disponibilidad real, sin duplicar predicados. Preview solo nodo 10, reason changed_mind/defective; candidato no persistido. Cambio de idioma no altera revision. Inspector devuelve sdk-inspect sin caso y active-session para estado consolidado, también terminal.

Errores: 400 validación, 403 origen, 404 caso/pedido ajeno o inexistente, 409 workspace_required/case_exists/stale_revision/case_terminal/preview_not_available, 415 JSON requerido, 422 transition_rejected con EK-SEC-NAV-002 confirmado sin mutación, 503 workspace_busy/workspace_unavailable/case_reconciliation_required. ekCode conserva código real del SDK cuando existe; no detalles internos. Ante resultado incierto o revisión antigua recuperar GET /case, no reintentar a ciegas.

## Persistencia y límites

Lock flock acotado a dos segundos por aplicación en volumen existente; serializa operaciones de Returns entre dos workers FPM. FilesystemSessionStore del SDK y SQLite de ownership/metadata, un caso por propietario. Intención de inicio durable con ID interno preasignado; tras fallo comprobar store y recuperar estado persistido o eliminar intención ausente confirmada. Intención de borrado previa a destroy; retirar mapping solo tras confirmar ausencia. Estado activo perdido: error explícito hasta reset. Revisión hash de estado real con salt del handle. No hay garantía distribuida ni atomicidad entre SQLite y archivos.

TTL real de una hora independiente del reloj simulado. Limpieza oportunista al abrir workspace/iniciar/resetear, hasta ocho casos caducados y 32 visitantes vacíos por pase, más poda de visitantes vacíos del VisitorStore. Fallos de borrado conservan mapping para posterior reconciliación; si persisten pueden retener recursos y requerir mantenimiento. Sin scheduler, contenedor adicional ni efectos externos.

## Pruebas

SHOWCASE_RELEASE_E2E=1 bash infrastructure/scripts/check-release.sh /ruta/checkout-api desde demos con artefactos/imágenes preparados ejecuta grafo, inyección aislada de fallos (reloj de prueba sin ruta HTTP), escenarios HTTP, concurrencia, ownership y persistencia tras reinicio. La UI de ecommerce y su inspector consumen el backend real y muestran la sesión consolidada.
