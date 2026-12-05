# API QR Pass

Prefijo /qr-pass/api/. GET healthz, definition, source, workspace y run?lang=en|es. Run devuelve {"run":null} antes de start. Definition ofrece topología/metadatos/checksum reales, extensionChecksum, identidad de extensión declarada, outputPath fijo y outputOrigin confiable. Source devuelve JSON exacto instalado, FlowDSL canónico SDK (sin output terminal declarado) y cinco archivos fijos de manifest/extensión, sin selector de ruta arbitrario.

POST run/start {workspaceId,lang}, idempotente para run propio existente. POST run/choose {workspaceId,runId,revision,lang,edgeId,values:{name}}, sólo arista 101 y exactamente un nombre. POST run/reset {workspaceId,runId,revision,lang}, nuevo run con contexto y output vacíos. Rechaza campos/selectores extra, requiere Origin exacto y objeto JSON <=4096 bytes. Cookie ek_qr_pass_v; Path /qr-pass/; HttpOnly; SameSite Strict; TTL 3600; Secure condicional. SQLite independiente, ownership/revisión y procedencia de definición/extensión/origen. State contiene nodeId/isTerminal/history/context; raíz [] es contexto vacío del SDK. Outputs [] en raíz.

En terminal el hook real registrado devuelve exactamente una salida:
```json
{"node_id":90,"type":"qr-pass","url":"http://127.0.0.1:4330/qr-pass/pass/%C3%81lvaro","label":"Abrir acreditación","open_behavior":"new_tab","lang":"es","content":"Álvaro"}
```
Ejemplo; origen configurado y nombre del estado confirmado. Sin imagen QR ni mutación extras. Registro valida el output completo y acotado. Snapshot terminal guardado antes de publicar eventos diferidos; hook puro, sin listener o efecto externo. Lecturas reconstruyen presentación, no cambian revisión/estado; locale cambia label/lang, no URL/nombre. Cambio de grafo, extensión u origen falla cerrado al resume; reset explícito ligado a revisión crea nuevo run.

GET/HEAD /qr-pass/pass/<nombre percent-encoded canónico>: bienvenida EN/ES, sin query, slash extra, alias no canónico ni doble decode. Sin cookie, sesión ni operación de base de datos; URL no es credencial y sigue siendo página de demostración tras reset. HTTP no-store, no-referrer, noindex, sin recursos externos. Destino inválido 404 (HTTP malformado puede ser rechazado antes con 400 por Nginx); otros métodos 405. Configurar SHOWCASE_QR_ORIGIN para acceso real. Loopback por defecto no accesible desde móvil. UI directa en /qr-pass/ y entrada A04 del catálogo.
