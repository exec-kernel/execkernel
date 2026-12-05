# contrato de ejecución local

BFF privado del Showcase en /context-conditions/api, no API pública del motor. SDK PHP RC2 fijado, grafo estricto context-conditions ID 62104, versión 1.0.0. Volumen SQLite independiente context-conditions-state, cookie ek_context_conditions_v HttpOnly, SameSite=Strict, Path=/context-conditions/, Secure opcional; TTL visitante 3600s. Una ejecución por visitante.

| Método | Ruta | Entrada |
|---|---|---|
| GET | /healthz | Ninguna |
| GET | /definition | Ninguna |
| GET | /source | Ninguna |
| GET | /workspace | Ninguna |
| GET | /run | lang=en/es opcional |
| POST | /run/start | workspaceId, lang |
| POST | /run/preview | workspaceId, runId, revision, lang, candidate |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang, candidate |
| POST | /run/reset | workspaceId, runId, revision, lang |

Definition: graphCode, graphRevision, checksum, rootNodeId, nodes/edges/labels del inspect real del SDK, metadata y conditions (proyecciones explícitas de lectura del mismo grafo cargado estrictamente, condiciones en orden de evaluación), initialContext. Cada condición contiene edgeId, rule, params y version opcional de la declaración. Source devuelve JSON exacto y FlowDSL canónico RC2, asociados a identidad/checksum. Contexto inicial es parámetro de arranque de la aplicación, no una regla adicional inventada del grafo.

Run: workspaceId, runId opaco, revision, graphCode, graphRevision, definitionChecksum, lang efectivo SDK, state (nodeId, isTerminal, historial con overflow_policy, context), payload (metadata, type, aristas y outputs reales del SDK). Contexto CONFIRMADO. Disponibilidad de raíz según contexto confirmado; outputs terminales vacíos. GET run devuelve null antes del inicio. Start idempotente y lectura EN/ES no consolidan candidato.

Preview: POST por entrada estructurada acotada; semántica de lectura de ejecución. Usa ExecKernel::getPayload sobre el mismo snapshot local hidratado, con debug:true y contextUpdates, no un supuesto método preview del SDK. Identidad, ownership y revisión comprobados, incluida relectura tras evaluación. Devuelve preview con workspaceId, runId, revision, graphCode, graphRevision, definitionChecksum, lang, provenance=candidate-preview, nodeId, history, confirmedContext, candidateContext, aristas reales y observations. Cada observación expone edgeId, availability, allowed, conditions (sólo trazas evaluadas en orden), blocked (null o type/rule/reason/ek_code reales y contexto de operandos sintéticos). Traza fallida incluye reason, ek_code y contexto limitado a key/operator/value/actual/has_key; las exitosas sólo rule/result, no inventar campos. Asociar posición de traza con orden de declaración; posteriores omitidas por fallo son no evaluadas. Sólo diagnóstico context_value de score/bonus del fixture sintético; diagnóstico inesperado falla cerrado. Sin debug global, IDs internos, reglas arbitrarias ni evaluador duplicado.

Candidate debe ser objeto JSON con exactamente score (entero 0..30) y bonus (booleano), sin coerción, claves extras o contexto arbitrario. La UI debe habilitar elección únicamente con respuesta que coincida con candidato, revisión, ejecución e idioma vigentes; descartar respuestas tardías. Preview no es un token de autorización: choose reevalúa independientemente el candidato recibido mediante navigate real del SDK, revisión verificada y transacción SQLite atómica. Rechazo real 422/transition_rejected/EK-SEC-NAV-002 sólo si estado comprobado intacto. Preview no persiste candidato ni historial ni autoriza otro candidato. Ante mutación incierta, leer y contrastar estado incluido contexto; nunca replay automático.

POST con Origin exacto, JSON acotado y campos permitidos. Candidato/input/idioma/arista inválidos 400; workspace inválido/caducado 409; run ajeno/antiguo 404; revisión obsoleta 409; preview/elección en terminal 409; corrupción/definición cambiada o incertidumbre 503. Reset explícito sustituye ejecución propia. Todas las respuestas JSON no-store. Frontend e índice pendientes.
