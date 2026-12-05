# frontera local de extensión fija

BFF privado /custom-rules/api; SDK PHP RC2; grafo estricto custom-rules ID 62105, versión 1.0.0. SQLite independiente custom-rules-state, cookie ek_custom_rules_v (HttpOnly, SameSite=Strict, Path=/custom-rules/, Secure opcional, TTL 3600s). Una ejecución por visitante. Digest persistido vincula JSON exacto, fuente del handler y registro. extensionChecksum identifica ambas fuentes instaladas, aparte del checksum del grafo.

| Método | Ruta | Entrada |
|---|---|---|
| GET | /healthz | Ninguna |
| GET | /definition | Ninguna |
| GET | /source | Ninguna |
| GET | /workspace | Ninguna |
| GET | /run | lang=en/es opcional |
| POST | /run/start | workspaceId, lang |
| POST | /run/preview | workspaceId, runId, revision, lang, candidate |
| POST | /run/trial | workspaceId, runId, revision, lang, candidate |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang, candidate |
| POST | /run/reset | workspaceId, runId, revision, lang |

Candidato: exactamente objeto JSON con quantity entero 1..24, sin coerción/claves extra. Sin código, handler, args, grafo ni debug seleccionables por visitante. Origin y propiedad verificados, JSON acotado, respuestas no-store.

Definition: identidad, checksum, extensionChecksum, nodes/edges/labels de inspect SDK, proyección de metadata/conditions del grafo cargado, initialContext y descriptor fijo de extensión. Source: JSON instalado, FlowDSL canónico, handler y registro reales, identidad/checksums. Sin selector arbitrario de fichero. Run: estado/payload SDK reales, graphCode/graphRevision/definitionChecksum/extensionChecksum, workspace/run/revision opacos, lang efectivo. Raíz quantity=1; terminal candidato confirmado. Outputs vacíos.

Preview: getPayload(contextUpdates) RC2 real, snapshot propio verificado, semántica lectura, POST por entrada estructurada. Envelope incluye identidad grafo/extensión, ejecución/revisión/idioma, nodo/historial, confirmedContext, candidateContext, provenance=candidate-preview, aristas y observaciones reales. Available/blocked/pending intactos. Pending allowed=null, enabled=true del SDK no significa que la regla custom se haya cumplido. En #103 con quantity>=6, trazas reales context_value/pass y custom_rule/pending, pendingReason=evaluation_deferred. Por debajo de seis falla la primera condición y se omite custom. Diagnóstico de fallo built-in sólo operandos observados. No inferir pass/fail custom del preview.

Trial: navigate SDK explícito de #103 sobre almacén en memoria desechable restaurado del run propio. Mismo envelope y contexto/historial de raíz confirmada; provenance=isolated-trial-navigation, edgeId=103, outcome accepted/rejected. Aceptada: observed nodeId/context/history de la navegación descartada, rejection=null. Rechazada: observed=null, rechazo real ekCode, rule, reason, blockedEkCode y details acotados del error SDK. Sólo EK-SEC-NAV-002 con context_value_failed o custom_rule_failed esperado y estado temporal intacto cuenta como rechazo. Otros resultados del driver/runtime fallan cerrado (503), no se inventa booleano. Trial no persiste historial ni candidato; no atribuir terminal de prueba al run real. Relectura tras evaluar. Sin código cliente ni edge de trial arbitrario. La UI debe vincular observaciones a identidad grafo/extensión, run/revision, idioma y candidato exacto, descartar tardías y mantener preview pendiente aunque trial tenga resultado. Trial sólo para handler fijo puro; no generalizar a plugins/efectos arbitrarios.

Choose: navigate SDK real reevalúa independientemente candidato recibido con revisión vigente. Éxito consolida contexto y snapshot atómicamente. Trial no es permiso ni token de autorización. Rechazo 422 transition_rejected EK-SEC-NAV-002 sin mutación; incertidumbre exige lectura/reconciliación explícita, no replay. Reset crea run nuevo con quantity inicial.

Registro usa FiberTimeoutDriver real sólo código propio fijo de confianza, cooperativo, no aislamiento fuerte de código no confiable. Reloj monotónico real y presupuesto RC2 de 2ms conservados, sin desactivar presupuesto ni inventar tiempos. Handler aritmético acotado, tipos/args fijos verificados en aplicación.

Las dependencias fijas del driver se cargan al configurar el runtime, antes de evaluar. No se ejecutan ni cachean resultados del handler y no se modifica cronómetro/presupuesto RC2.

El comando PHP-FPM del Showcase de preparación fija pcre.jit=0 para evitar el coste frío de compilación JIT de las expresiones regulares. PCRE y todas las validaciones del driver siguen activos. Es una configuración del runtime de las demos, no un cambio de la librería, CLI, PHP global ni del presupuesto real.
