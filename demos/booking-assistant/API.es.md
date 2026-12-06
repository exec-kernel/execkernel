# Booking Assistant — contrato BFF

[English](API.md) · [Diseño](DESIGN.es.md)

Rutas relativas a /booking/api. JSON sin caché, SDK JS RC2 real mediante API privada, una sesión por workspace. Agenda ficticia; no reservas, pagos, datos personales ni exclusión de inventario.

| Método | Ruta | Entrada | Respuesta |
|---|---|---|---|
| GET | /healthz | — | status, app, mode |
| GET | /workspace | cookie si existe | app, workspaceId, expiresAt |
| GET | /services | — | timezone, services, policy |
| GET | /case | lang=en/es opcional | {case,recovery,serverNow} |
| POST | /case | {serviceId,lang} | 201 {case,recovery,serverNow} |
| POST | /case/next | {caseId,revision,edgeId,lang,slotId?} | {case,recovery,serverNow} |
| GET | /inspection | lang=en/es opcional | grafo, provenance, recovery, serverNow; state/payload si disponible |
| POST | /workspace/reset | vacío o {acknowledgeUnknown?:boolean} | nuevo workspace y cookie tras completar |

La vista de inspección del fixture acepta sample=root en /inspection; consulta el grafo real Booking, no el smoke graph ni una sesión de prueba inventada. No admite flow, sessionId o sample=terminal.

Cookie opaca ek_booking_assistant_v, Path=/booking/, HttpOnly, SameSite Strict, Secure si configurado. Origin exacto en POST; JSON y allowlist estricta. Identificadores de servicio y franja del fixture; handle de 32 hex y revisión 64 hex. No aceptar fecha, epoch, clock, facts, contexto, graphCode, sessionId o snapshot del navegador. Ownership por workspace, handle y grafo. No exponer ID remoto ni credencial.

## DTOs

/services: timezone UTC, tres servicios con id, name y description EN/ES, duration_minutes; policy {minimumLeadSeconds:86400,windowSeconds:120} informativa, no predicado frontend.

CaseView: caseId, revision, graphCode, service, createdAt (created_at remoto, segundos Unix), agenda {timezone,anchorDate,slots:[{id,dayOffset,date,timeUtc,startEpoch,offered}]}, state {nodeId,isTerminal,graphVersion,context,history:{nodes,edges}}, payload real de nodo/terminal proyectado (id/from/to/label/labels/availability/enabled/disabledReason u outputs). Contexto plano autorizado: service_code, slot_id, slot_start_epoch, slot_service_available, lead_seconds, slot_reselected. offered sólo significa oferta del servicio según fixture; no significa arista disponible. Fechas ISO UTC, anchorDate fija desde inicio remoto, doce franjas D0–D3; startEpoch en segundos Unix. No recalcular ancla al recuperar. serverNow, fuera de case, es observación del reloj BFF en segundos Unix, no timestamp de evaluación del motor. La revisión SHA-256 opaca depende del handle y estado remoto completo canónico, no del idioma, payload temporal ni serverNow.

slotId obligatorio sólo para 101/301. BFF resuelve slot del catálogo y hechos escalares, calcula lead_seconds = startEpoch - serverNow en el intento y envía selectEdge con candidato. En 201/401 actualiza sólo lead_seconds de franja consolidada, no admite otra franja. El motor decide umbral, oferta, sesión temporal y navegación; BFF valida identidad/integridad, no replica predicados. No preview remoto: 101/301 pueden figurar bloqueadas con contexto consolidado hasta un intento explícito con candidato. El lead consolidado puede quedar obsoleto antes de confirmar; no inferir elegibilidad de una lectura anterior. 202 conserva selección anterior, no hold. Cancel/cierre/reelección 202 sin patch. Confirmar no reserva inventario. Terminal no mutable.

La edad de sesión se evalúa con reloj real API: hasta 120 segundos inclusive; desde 121 el motor ofrece cierre explícito caducado. Lectura puede cambiar availability con misma revisión y sin cambiar nodo. UI debe leer estado real, no autoavanzar, renovar ni habilitar aristas por contador local. Candidato vs consolidado diferenciados. El error remoto EK-SEC-NAV-002 puede corresponder a varias reglas; no atribuir causa específica sin evidencia.

## Persistencia y recuperación

SQLite del backend booking: visitors/owned_sessions, booking_cases con service_id, fase, confirmed_revision, intent; índice único de caso por owner y contador booking_unknown_starts. Un runtime Node serializa operaciones, admisión 2 s y timeout remoto 2,5 s por petición, sin transacción SQL durante I/O. TTL workspace 3600 s separado de TTL API 3600 s del Compose común. Limpieza oportunista de como máximo un mapping vencido por apertura/inicio. No lock distribuido ni promesa GC global.

- Start guarda intención/handle antes de invocar SDK y persiste ID en cuanto se conoce. Respuesta perdida sin ID => start_uncertain, no retry ni búsqueda; reset exige ack de posible huérfana. Cap 20 inicios inciertos pendientes/abandonados por volumen, contador persistente.
- Next recupera estado fresco y valida revisión, registra intención previa con arista, destino de payload real, historia exacta, contexto candidato esperado y createdAt. Tras pérdida de respuesta sólo se confirma por mismo ID, mismo inicio, historia exacta + arista/destino y contexto completo esperado; no recalcular lead de intento anterior. Progreso distinto o sesión ausente => case_reconciliation_required. Revisión igual, aunque cambie disponibilidad temporal => transition_uncertain, bloquea nuevas mutaciones hasta reconciliar o reset. Rechazo contractual con restore intacto => 422, fase activa sin mutación. No retry automático.
- Delete marca fase deleting antes de destroy; si falla conserva mapping y propiedad; reset explícito reintenta destroy idempotente. Rotar cookie tras confirmación o abandono explícito. Nunca deducir éxito de sesión ausente ni recrearla automáticamente.

GET devuelve {case:null,recovery:null} si no hay caso autorizado (incluido workspace vencido); con mapping e ID ausente o fallo de lectura, recovery:case_reconciliation_required, no caso caducado ni no iniciado. start_uncertain/delete_uncertain tienen case:null; transition_uncertain conserva vista real anterior (availability actual); no confundir con permiso de mutar. Inspector de sólo lectura muestra graph-only cuando no hay sesión proyectable y recovery explícita. Errores JSON {error,ekCode?}: 400 campos/lenguaje/ID/arista/franja inválidos, 403 origin_required, 404 service_not_found/slot_not_found/case_not_found, 409 workspace_required/case_exists/start_uncertain/stale_revision/case_terminal/transition_uncertain/delete_uncertain, 415 json_required, 422 transition_rejected con código remoto, 503 workspace_busy/workspace_unavailable/start_uncertain/start_capacity_reached/case_reconciliation_required. C debe recuperar por GET y proteger intención local, no repetir mutación.

## Pruebas

La comprobación check-prep.sh incluye el grafo real, pruebas de servicio con transporte inyectado sólo en tests, frontera exacta de lead con observación factual controlada (no reloj motor), caducidad de ventana por tiempo real, HTTP Playwright y persistencia de caso/agenda tras reinicio integral. check-booking-ttl.sh examina TTL de API real corto sólo en proyecto Compose desechable separado; no cambia configuración de producción ni de la comprobación común. No switches de fallo/clock en rutas públicas. La interfaz ofrece agenda, reloj informativo, recuperación e inspector.
