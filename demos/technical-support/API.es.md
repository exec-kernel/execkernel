# Technical Support Assistant — contrato BFF

[English](API.md) · [Diseño](DESIGN.es.md)

Rutas relativas a /support/api. JSON sin caché; diagnóstico simulado. React solo consume el BFF, nunca el motor directamente.

| Método | Ruta | Entrada | Respuesta |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie si existe | app, workspaceId, expiresAt; cookie si procede |
| GET | /scenarios | — | scenarios con id, name, description EN/ES |
| GET | /case | lang=en/es opcional | {case: CaseView o null, recovery} |
| POST | /case | scenarioId, lang | 201 {case: CaseView, recovery:null} |
| POST | /case/next | caseId, revision, edgeId, lang | {case: CaseView, recovery:null} |
| GET | /inspection | lang=en/es opcional | mode, graphCode, graph, recovery, provenance; state/payload si existe |
| POST | /workspace/reset | vacío o {}; acknowledgeUnknown?: boolean | nuevo workspace y cookie |

Abrir workspace antes de iniciar. Origin exacto en POST; solo campos JSON permitidos. Sin hechos, contexto, grafo, ID interno o snapshot del cliente. Cookie /support/, HttpOnly, SameSite Strict, Secure si configurado. Handle opaco no es credencial: comprobar ownership con cookie válida.

CaseView: caseId (32 hex), revision (64 hex, hash del estado remoto completo canónico con salt handle), graphCode, scenario {id,name,description}, state {nodeId,isTerminal,context,history:{nodes,edges},graphVersion}, payload (type,nodeId,title,subtitle,description; edges id/from/to/label/labels/availability/enabled/disabledReason u outputs terminales type/label/content/lang). No inventar campos ausentes. El motor decide disponibilidad y Cycle Breaker. Idioma solicitado por restore tras next si procede (next usa idioma inicial). Sin preview candidato remoto ni replay.

## Recuperación

SQLite en volumen existente, mapping y fase de operación durable. Una solicitud por workspace. Serialización por aplicación en proceso Node único, admisión acotada a dos segundos; sin transacción SQL durante I/O remoto. Fetch timeout cuatro segundos, sin retry automático. No lock distribuido.

- Start: guardar intención/handle antes de invocar. ExecKernel genera ID remoto, sin preasignación/idempotencia/búsqueda por correlación. Persistir ID recibido antes de proyectar. Si se pierde antes de conocerlo, GET case devuelve case:null y recovery:start_uncertain. No retry automático. Reset explícito exige acknowledgeUnknown:true y puede dejar una sesión remota huérfana. Contador durable de inicios abandonados o pendientes limitado a 20 en este volumen privado. Al alcanzar límite, 503 start_capacity_reached; revisar estado aislado antes de mantenimiento, no borrar contador a ciegas. TTL no garantiza GC global.
- Next: registrar advancing y revisión esperada antes de enviar. Si falla de forma incierta, restore del ID conocido. Revisión diferente confirma progreso; igual no demuestra que una petición retrasada no vaya a confirmarse. recovery:transition_uncertain con estado leído, bloquear nuevas transiciones hasta confirmar o reset explícito. Rechazo contractual de regla/ciclo/arista y estado leído sin cambio: 422 y ekCode real. Sin repetir mutación a ciegas.
- Destroy: intención deleting previa, conservar ownership hasta confirmación SDK. Borrado incierto: case:null y recovery:delete_uncertain; reset explícito puede repetir borrado idempotente, nunca una transición. Estado remoto ausente/no disponible: 503, no crear otra sesión automáticamente.
- Workspace vencido no autoriza mutación. Limpieza oportunista en apertura/inicio: hasta un mapping vencido por operación; fallo conserva ownership y puede requerir mantenimiento. TTL real workspace una hora y TTL API separado.

Errores: 400 validación, 403 origen, 404 escenario/caso ajeno o inexistente, 409 workspace_required/case_exists/start_uncertain/stale_revision/case_terminal/transition_uncertain/delete_uncertain, 415 JSON requerido, 422 transition_rejected (EK-SEC-NAV-002, EK-SEC-CYC-001 o EK-SEC-NAV-001 tras verificar estado intacto), 503 workspace_busy/workspace_unavailable/case_reconciliation_required/start_uncertain/start_capacity_reached. ekCode observado cuando procede; sin ID interno ni detalle crudo. Recuperar por GET case, no repetir automáticamente.

## Pruebas

Comprobación conjunta check-release.sh: SDK real, rutas HTTP BFF, Cycle Breaker, idiomas, concurrencia, ownership/reset, persistencia tras reinicio e inyección aislada de fallos del transporte real. Sin rutas de fallo ni reloj modificable en producción. El frontend Northline consume el contrato anterior. Reconstruye el historial con etiquetas reales del grafo y aristas consolidadas. Distingue incertidumbre de transporte del navegador de recovery del servidor y deshabilita nuevas acciones hasta recuperación explícita.
