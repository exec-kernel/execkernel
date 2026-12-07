# contrato de ejecución local

BFF privado del Showcase en /terminal-outputs/api, no API pública del motor. SDK PHP fijado, grafo estricto terminal-outputs ID 62103, versión 1.0.0. SQLite en volumen propio terminal-outputs-state y cookie ek_terminal_outputs_v (HttpOnly, SameSite=Strict, Path=/terminal-outputs/, Secure opcional, TTL visitante 3600s). Un run por visitante; patrón transaccional, propiedad y recuperación de B02.

| Método | Ruta | Entrada |
|---|---|---|
| GET | /healthz | Ninguna |
| GET | /definition | Ninguna |
| GET | /source | Ninguna |
| GET | /workspace | Ninguna |
| GET | /run | lang=en/es opcional |
| POST | /run/start | workspaceId, lang |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang |
| POST | /run/reset | workspaceId, runId, revision, lang |

Definition: graphCode, graphRevision, checksum, rootNodeId, nodes, edges, labels (inspect SDK real), metadata y outputDefinitions (proyecciones explícitas de solo lectura del mismo grafo validado, no payloads efectivos o históricos). Las declaraciones contienen nodeId y los seis campos del output.

Source: graphCode, graphRevision, checksum, JSON exacto cargado y FlowDSL canónico SDK. No selecciona fichero/grafo arbitrario.

Run: run:null o workspaceId, runId opaco, revision, graphCode, graphRevision, definitionChecksum, lang efectivo SDK, state (nodeId, isTerminal, historial con overflow_policy, contexto vacío), payload (nodeId, title, subtitle, description, extras, type, edges, outputs). Outputs reales del SDK sin modificar: type, url, label, open_behavior, lang, content; se conservan nulos. Lista vacía en raíz, una fila efectiva por terminal. Resolución de idioma de ExecKernel, no del BFF. URL neutro; content/mixed y label redirect localizados. GET run y start idempotente no alteran estado/revisión/historial/snapshot SQLite. Reset crea run nuevo en raíz y limpia outputs.

El BFF no ejecuta redirección HTTP ni llamadas externas. Los tres outputs con URL apuntan al mismo destino local fijo. La UI limita el destino a una lista cerrada e interpreta open_behavior explícitamente; sin URLs o HTML arbitrarios. Sin outputs/contexto editables ni IDs internos del motor.

Escrituras con Origin exacto, JSON objeto, cuerpo acotado, campos permitidos, propietario/run/revisión válidos y edgeId entero. Revisión obsoleta 409; run ajeno/antiguo 404; idioma/entrada/arista inválidos 400; elección terminal 409; workspace caducado 409; corrupción/cambio definición 503; reset explícito propio puede recuperar. Sin replay automático. JSON no-store.
