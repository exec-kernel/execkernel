# contrato de ejecución local

BFF privado del Showcase en /labels-metadata/api, no API pública del motor. SDK PHP RC2 fijado y loader estricto, un grafo fijo labels-metadata, ID 62102, versión 1.0.0. Volumen SQLite separado, cookie ek_labels_metadata_v, HttpOnly, SameSite=Strict, Path=/labels-metadata/, Secure opcional, TTL 3600s. Patrón transaccional, propiedad y recuperación de B01, sin compartir identidad de visitante entre demos.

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

Definition devuelve graphCode, graphRevision, checksum, rootNodeId, nodes, edges, labels y metadata. Nodos/aristas/labels proceden del inspect del SDK RC2. Como ese DTO no contiene metadata de nodos, se añade una proyección de solo lectura del mismo grafo validado (nodeId, lang, title, subtitle, description, extras), con ambas variantes lingüísticas. No atribuir a payloads históricos información procedente de la definición.

Source devuelve identidad y checksum, texto JSON exacto del fichero y FlowDSL canónico. No acepta selección de grafo ni ruta de fichero.

Run devuelve run: null o proyección verificada: workspaceId, runId opaco, revision, graphCode, graphRevision, definitionChecksum, lang efectivo del SDK, state (nodeId, isTerminal, historial SDK completo con overflow_policy, context vacío), payload (nodeId, type, title, subtitle, description, extras, aristas reales con disponibilidad y labels resueltos, outputs vacío). El payload actual procede del SDK, no se reconstruye desde definición. Labels con text, description y extras.

GET run localiza la presentación sin persistir cambios; start idempotente para workspace propio. Nuevo run en raíz; reset sustituye atómicamente solo ese run. POST exige Origin exacto, application/json, campos permitidos, edgeId entero, cuerpo acotado e identidad/revisión vigentes. No editar metadata, contexto, grafo, código ni aceptar IDs internos.

Revisión obsoleta 409, run ajeno/antiguo 404, campos/idioma/arista inválidos 400, rechazo SDK real por arista de otro nodo 422, elección en terminal 409, workspace inválido/caducado 409. Corrupción/cambio de definición falla cerrado 503; reset explícito con identidad actual propia puede recuperar. Ante mutación incierta leer y contrastar identidad/historial, sin retry automático. No presentar avance concurrente de otra pestaña como simple cambio de idioma. Respuestas JSON no-store.
