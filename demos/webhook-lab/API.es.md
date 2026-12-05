# API Webhook Lab

Prefijo `/webhook-lab/api/`. GET healthz, definition, source, workspace y run?lang=en|es. run devuelve {"run":null} antes de iniciar. Definition expone topología del grafo de dominio real, labels/metadata bilingües, checksum y suscripción única terminal. Source devuelve JSON exacto instalado y FlowDSL canónico SDK; sin selector de grafo, archivo o plugin.

POST run/start: workspaceId, lang; idempotente para ejecución propia existente. POST run/choose: workspaceId, runId, revision, lang, edgeId, values (objeto JSON). Arista 101 acepta sólo product (monitor-27|keyboard|mouse) y quantity (entero 1..100). Arista 201 sólo warehouse (valencia|madrid|barcelona) y priority (standard|urgent). POST run/reset: workspaceId, runId, revision, lang. Reset crea ejecución nueva y borra su acuse sin envío. Rechaza campos extra. Mutaciones Origin exacto, application/json <=4096 bytes; cookie ek_webhook_lab_v Path /webhook-lab/, HttpOnly, SameSite Strict, TTL 3600, Secure condicional. SQLite independiente y limitado para estado/revisión. Estado/payload SDK reales; contexto vacío raíz es array vacío del SDK.

Run incluye graphCode/graphRevision/definitionChecksum/lang, workspaceId/runId/revision, state (nodeId/isTerminal/history/context), payload (metadata/edges/outputs) y delivery:
- not_triggered: antes del terminal, attemptsObserved=0 y request/httpStatus/receivedBody null.
- unconfirmed: terminal confirmado sin acuse verificado. attemptsObserved=null si no consta observación del transporte; 1 si consta intento. No inferir recepción de preparación o timeout.
- received: attemptsObserved=1, request {method,url,contentType,body} con cuerpo SDK exacto, httpStatus=200, receivedBody igual a los bytes del acuse real.
- rejected: un intento observado con estado HTTP no-2xx, sin receivedBody. Sin replay automático. Eco no coincidente/error transporte queda unconfirmed.

Estado final se guarda antes de publicar eventos; actualización condicional independiente del acuse ligada a misma ejecución/revisión. Acuse tardío no contamina una ejecución nueva. Fallo entre commit y acuse puede dejar terminal sin confirmar entrega. La revisión identifica estado de ejecución, no cambia al observar entrega. No interpretar ausencia de acuse como transición fallida ni repetirla. Mostrar/copiar el cuerpo como texto, no markup ejecutable.

Receptor privado POST http://showcase-webhook-http:8082/webhook/receive (listener Nginx sólo php-app, ruta Node fija). Sin acceso público, cookies, credenciales, query, redirecciones o destino arbitrario. Máximo 8192 bytes; devuelve bytes crudos sólo para evento/contexto esperado y JSON válido. Un intento de transporte SDK nativo, timeout 3s; sin reintentos ni garantía de entrega duradera.
