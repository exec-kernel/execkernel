# interfaz de ejecución local

BFF privado del Showcase en /graph-basics/api, no API pública del motor. Respuestas JSON no-store; el SDK PHP RC2 embebido gobierna la ejecución.

| Método | Ruta | Entrada | Resultado |
|---|---|---|---|
| GET | /healthz | ninguna | salud, modo local |
| GET | /definition | ninguna | inspect SDK, raíz, código/revisión/checksum del grafo |
| GET | /workspace | ninguna | workspaceId y expiresAt; cookie HttpOnly SameSite=Strict acotada |
| GET | /run | lang=en/es opcional | ejecución actual o null; workspace válido |
| POST | /run/start | workspaceId, lang | nueva ejecución en raíz o existente (idempotente) |
| POST | /run/choose | workspaceId, runId, revision, edgeId, lang | resultado real SDK |
| POST | /run/reset | workspaceId, runId, revision, lang | nueva ejecución en raíz con otro runId/revision |

Éxito 200. Respuestas de ejecución {run: ...}: workspaceId, runId (handle público opaco), revision (hash de estado, distinto de la versión del grafo), graphCode, graphRevision, definitionChecksum, state (nodeId, isTerminal, history real con nodos y aristas) y payload (nodeId, título localizado, type, aristas reales SDK con disponibilidad y labels, outputs vacío). No interpretar aristas ausentes como bloqueadas. Los terminales no tienen output ni siguiente arista.

POST requiere Origin exacto, application/json, límite 4096 bytes, campos exactos y edgeId entero. No aceptar grafo, snapshot, contexto, ID interno ni rutas arbitrarias del cliente. Propiedad por cookie e identidad de workspace; revisión obsoleta 409, handle ajeno/antiguo 404, arista desconocida 400, arista fuera del nodo actual 422 real SDK (EK-SEC-NAV-001), terminal 409. Workspace inválido/caducado 409, sin mutación automática bajo identidad distinta. Error inesperado o snapshot corrupto: fallo cerrado 503. El reset explícito con handle/revision actuales permite recuperar una ejecución propia dañada.

Persistencia: volumen SQLite separado, VisitorStore compartido (TTL visitante 3600s, capacidad acotada), una ejecución por visitante, FK en cascada. Estado SDK en memoria rehidratado mediante serializador público RC2 y consolidado junto con propiedad y revisión en una transacción SQLite. Sin efectos remotos ni promesas de locking distribuido. Las escrituras concurrentes se serializan, las obsoletas no sobrescriben. Ante respuesta incierta leer y comprobar identidad/historial reales; no reenviar choose/reset automáticamente. Start idempotente con workspace verificado. Lectura EN/ES no cambia historial ni revisión.
