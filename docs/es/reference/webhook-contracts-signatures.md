---
title: "Contratos y firmas de webhooks"
description: "Suscripciones webhook, campos de payload, identidades de entrega, verificación HMAC de bytes exactos y clasificación de respuestas."
---

`WebhookDispatcherInterface::dispatch(array $webhookConfig, array $payload): void` recibe por separado la configuración y los datos del evento. La entrega HTTP firma el cuerpo JSON exacto del POST. Consulta [Webhooks](https://docs.execkernel.org/es/extending/webhooks/) para ver una integración ejecutable.

## Configuración de suscripción y adaptador

Suscripción de grafo, nodo o arista: `WebhookConfig`.

| Campo | Tipo | Requisito |
|---|---|---|
| `url` | `string` | URL HTTP o HTTPS requerida, con host. Se rechazan espacios, caracteres de control, credenciales en la URL y fragmentos. |
| `events` | `list<string>` | Lista no vacía requerida. Cada nombre de evento debe ser no vacío y no tener espacios al principio ni al final. La coincidencia es exacta y distingue mayúsculas de minúsculas. |
| `secret` | `?string` | Opcional. `null` significa que no hay firma. Una cadena vacía no es válida. |

`WebhookConfig::fromArray()` rechaza campos adicionales. En particular, los `headers` HTTP arbitrarios no son un campo persistido de la suscripción del grafo. La configuración de entrega directa que recibe `WebhookDelivery` puede contener un mapa `headers` de cadenas a cadenas; el adaptador valida los nombres y valores de las cabeceras y rechaza duplicados sin distinguir mayúsculas de minúsculas.

Orden de resolución: arista → nodo de origen → grafo, o nodo → grafo. Se seleccionan todas las suscripciones coincidentes del primer ámbito que tenga coincidencias; no se añaden ámbitos más amplios. Las referencias no válidas no producen entrega.

Los eventos de suscripción son cadenas no vacías. `WebhookRuntimeListener` solo proyecta los cinco nombres que aparecen a continuación.

## Catálogo de eventos webhook

| Evento webhook | Origen en la ejecución | Campos específicos del evento |
|---|---|---|
| `execkernel.node.enter` | `runtime.session_started` o `runtime.node_visited` | `node_id: int` |
| `execkernel.edge.traverse` | `navigation.session.updated` | `edge_id: int`, `from: int`, `to: int` |
| `execkernel.session.update` | `runtime.session_started` o `navigation.session.updated` | `node_id: int` |
| `execkernel.node.terminal` | `terminal.reached` | `node_id: int`, `outputs: array` |
| `execkernel.rule.block` | `navigation.condition.fail` durante `choose` o `navigate` | `edge_id: int`, `rule: string`, `reason: ?string`, `ek_code: ?string`, `rule_context: array` |

Los cuatro primeros son notificaciones de resultado. `execkernel.rule.block` informa de una evaluación diagnóstica sobre el contexto candidato, incluidas las actualizaciones propuestas; no afirma que una transición o escritura de estado se haya realizado correctamente. Reanudar una sesión no produce un nuevo webhook de entrada en nodo o de nodo terminal.

El listener verifica el código y la revisión del grafo, la estructura de la sesión, las identidades de operación y evento, y la fase del evento. Consulta [Eventos de ejecución](https://docs.execkernel.org/es/reference/events-catalogue/).

### Campos comunes del payload

| Campo | Tipo | Significado |
|---|---|---|
| `event` | `string` | Uno de los nombres de evento webhook proyectados. |
| `version` | `string` | Formato del payload webhook, actualmente `"1.0"`. |
| `graph` | `string` | Código canónico del grafo. |
| `graph_version` | `?string` | Revisión a la que está asociado el listener. |
| `event_id` | `string` | Identidad de la ocurrencia del evento webhook proyectado. |
| `runtime_event_id` | `string` | Identidad de la ocurrencia de ejecución de origen. |
| `operation_id` | `string` | Operación que produjo la ocurrencia. |
| `timestamp` | `string` | Timestamp de operación con formato UTC `YYYY-MM-DDTHH:MM:SSZ`. |
| `session_id` | `string` | Sesión correlacionada con la operación. |
| `context_scope` | `"result"` o `"candidate"` | Indica si el contexto describe un resultado completado o una evaluación de regla candidata. |
| `context` | `array` | Contexto de sesión copiado para este evento. |
| `subscription_id` | `string` | Identidad de la suscripción seleccionada. |
| `delivery_id` | `string` | Identidad de la entrega de este evento a esa suscripción. |

El secreto y las cabeceras de transporte pertenecen a la configuración, no al payload.

## Identidad e idempotencia

| Valor | Ámbito de identidad |
|---|---|
| `runtime_event_id` de ejecución | Una ocurrencia de ejecución, distinta de otra ocurrencia de la misma operación. Los alias de ejecución comparten su ocurrencia de origen. |
| `event_id` del webhook | El listener de ejecución calcula un hash de la ocurrencia de ejecución y el nombre del evento webhook. Varias suscripciones pueden recibir este mismo evento. |
| `subscription_id` | El resolver calcula un hash del código de grafo, la revisión, el ámbito, la posición y la URL de destino. |
| `delivery_id` | El listener de ejecución calcula un hash de `event_id` más `subscription_id`. Identifica un par evento/suscripción. |
| Cabecera de idempotencia | El generador predeterminado calcula un hash de `delivery_id` más la URL de destino. Es una clave de entrega HTTP, no otro nombre de `event_id`. |

Una llamada directa al adaptador puede proporcionar sus propios `event_id` y `delivery_id` no vacíos. `WebhookDelivery::prepare()` crea la identidad de evento ausente con bytes aleatorios y deriva un ID de entrega ausente del ID de evento, el ID de suscripción opcional y la URL. Los adaptadores de cola deben preparar la identidad antes de encolar y conservar el payload resultante para otro intento.

`WebhookIdempotencyConfig` controla la cabecera opcional. El receptor es responsable de la deduplicación duradera; los ID estables no garantizan un procesamiento exactamente una vez.

## Petición HTTP y firma

`WebhookDelivery::request()` codifica el cuerpo con estos flags JSON:

```php
JSON_UNESCAPED_UNICODE
| JSON_UNESCAPED_SLASHES
| JSON_PRESERVE_ZERO_FRACTION
| JSON_THROW_ON_ERROR
```

| Cabecera | Contrato |
|---|---|
| `Content-Type` | Se establece en `application/json`, sustituyendo cualquier variante configurada sin distinguir mayúsculas de minúsculas. |
| `Accept` | Valor predeterminado `application/json` cuando no se proporciona. |
| Cabecera de idempotencia configurada | Se añade cuando está habilitada, utilizando el generador configurado. Su nombre no puede ser `Content-Type`, `Accept` ni `X-ExecKernel-Signature`. |
| `X-ExecKernel-Signature` | Con un secreto de tipo cadena: `sha256=` seguido del HMAC SHA-256 hexadecimal en minúsculas de los **bytes del cuerpo sin procesar**. Sin secreto, está ausente. Se elimina cualquier cabecera de firma proporcionada por quien llama y nunca se confía en ella. |

Entrada del HMAC: solo el cuerpo sin procesar. Sin timestamp, URL, ID de evento ni cabeceras; sin recodificación, eliminación de espacios, normalización de saltos de línea ni salto de línea añadido.

### Verificación en el receptor

Verifica la cabecera esperada completa sobre el cuerpo sin procesar:

```php
function verifyWebhookSignature(
    string $rawBody,
    string $signatureHeader,
    string $secret,
): bool {
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);

    return hash_equals($expected, $signatureHeader);
}
```

[Descarga el verificador](https://docs.execkernel.org/examples/reference/webhook-signature-verify.php). Lee `php://input` antes de decodificar, obtén la cabecera de firma, verifica y después analiza el contenido.

El fixture se verifica correctamente; cambiar `R-42` por `R-43` u omitir la cabecera provoca un fallo. La clave publicada es un valor de prueba, no un secreto de producción.

### Vector de prueba de firma

Vector de prueba: clave pública `reference-test-key`, 393 bytes UTF-8, sin salto de línea final.

```http
POST /webhook HTTP/1.1
Host: receiver.example.test
Content-Type: application/json
Accept: application/json
Idempotency-Key: bb568b03c79fcdc495479d93e49654a610a7b31e8010e8bed8e2c2a5a51a020d
X-ExecKernel-Signature: sha256=2a9d28567b2a4a84389afab592de301ba6d25007a056bf4f017d734b762360da
Content-Length: 393

{"event":"execkernel.node.terminal","version":"1.0","graph":"signature-contract","graph_version":"1.0.0","event_id":"event-42","runtime_event_id":"runtime-42","operation_id":"choose-42","timestamp":"2026-01-01T00:00:02Z","session_id":"session-42","context_scope":"result","context":{"reference":"R-42"},"node_id":30,"outputs":[],"subscription_id":"subscription-42","delivery_id":"delivery-42"}
```

[Cuerpo exacto](https://docs.execkernel.org/examples/reference/webhook-signature-body.json), [fixture de petición](https://docs.execkernel.org/examples/reference/webhook-signature-request.http), [vector de prueba](https://docs.execkernel.org/examples/reference/webhook-signature-vector.json). SHA-256 del cuerpo: `84c00ab1dd5f6db4fc6f6ee5276b052167f2950054883fb52f135cce2d2467e4`. No envíes el fixture a su host de ejemplo.

## Contrato de timeout, reintento y circuito

El dispatcher resiliente recibe un `ResilientWebhookDispatcherConfig` requerido. Estos valores pertenecen al adaptador, no a la suscripción del grafo; su constructor no proporciona valores predeterminados universales de timeout o reintento.

| Configuración | Tipo y restricción |
|---|---|
| `timeoutMs` | Entero mayor que cero; se utiliza para los timeouts de petición y conexión de cURL, en milisegundos. |
| `WebhookRetryPolicy.maxAttempts` | Entero de al menos uno, incluido el primer envío. |
| `baseDelayMs` / `maxDelayMs` | Milisegundos enteros no negativos. Un máximo de cero significa que no hay límite configurado por debajo de `PHP_INT_MAX`. |
| `multiplier` | Float finito de al menos `1.0`. El retraso después del intento `n` es `baseDelayMs × multiplier^(n - 1)` redondeado y limitado. |
| `WebhookCircuitBreakerConfig.failureThreshold` | Entero de al menos uno; cuenta las entregas fallidas después de terminar sus intentos. |
| `recoveryTimeoutMs` | Milisegundos enteros no negativos antes de que la siguiente petición pueda probar un circuito abierto. |
| `successThreshold` | Entero de al menos uno; pruebas de recuperación satisfactorias necesarias para cerrarlo. |
| `WebhookIdempotencyConfig` | `enabled`, `headerName` e implementación de `WebhookIdempotencyKeyGeneratorInterface` explícitos. |

| Resultado del transporte | Comportamiento del dispatcher |
|---|---|
| HTTP `200–299` | Éxito; el cuerpo de respuesta no determina la aceptación. |
| HTTP `408`, `429` o `500–599` | Reintenta mientras queden intentos. |
| Timeout o `WebhookTransportException` | Reintenta mientras queden intentos. |
| Otro estado HTTP, incluidas redirecciones | No reintenta; lanza `WebhookRetryExceededException`. cURL no sigue redirecciones. |
| Los fallos reintentables agotan los intentos | Lanza `WebhookRetryExceededException`, conservando el último fallo como excepción anterior. |
| Circuito abierto | Lanza `WebhookCircuitOpenException` antes de enviar. Una llamada de recuperación en estado semiabierto dispone de un intento. |

Los reintentos reutilizan el mismo objeto de petición, cuerpo, firma y clave de idempotencia. La política no consume `Retry-After` ni añade jitter. El estado del circuito se mantiene por URL dentro del objeto dispatcher; no es un registro duradero compartido.

Quien llama directamente a `dispatch()` recibe los fallos de entrega. `WebhookRuntimeListener` aísla una entrega fallida, continúa con otras suscripciones y puede notificar a su observador de fallos con `delivery_id`, `event` y la clase de excepción. Ese observador no es una confirmación HTTP. `AsyncWebhookDispatcher` solo prepara y encola; la durabilidad, los workers, las confirmaciones y la recuperación pertenecen a la integración de cola.
