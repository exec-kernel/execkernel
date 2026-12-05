---
title: "Contratos webhook y firmas"
description: "Suscripciones webhook, campos del payload, identidades de entrega, verificación HMAC sobre bytes exactos y clasificación de respuestas."
---

Un adaptador webhook recibe el payload de un evento y la configuración de entrega por separado mediante `WebhookDispatcherInterface::dispatch(array $webhookConfig, array $payload): void`. El adaptador HTTP serializa ese payload, firma exactamente los bytes que envía y realiza una petición POST con JSON.

Esta referencia distingue la suscripción del grafo, el evento webhook proyectado y la entrega HTTP. [Configurar webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/) desarrolla la configuración; [entrega, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/) desarrolla el procesamiento y la recuperación.

## Suscripción y configuración del adaptador

Una suscripción de grafo, nodo o arista utiliza `WebhookConfig`:

| Campo | Tipo | Requisito |
|---|---|---|
| `url` | `string` | URL HTTP o HTTPS obligatoria, con host. Rechaza espacios/caracteres de control, credenciales en la URL y fragmentos. |
| `events` | `list<string>` | Lista obligatoria y no vacía. Cada nombre debe ser no vacío y no tener espacios alrededor. La coincidencia es exacta y distingue mayúsculas. |
| `secret` | `?string` | Opcional. `null` significa sin firma. Un string vacío es inválido. |

`WebhookConfig::fromArray()` rechaza campos adicionales. En particular, las cabeceras HTTP arbitrarias `headers` no forman parte de la suscripción persistida del grafo. La configuración de entrega pasada directamente a `WebhookDelivery` puede contener un mapa `headers` de strings a strings; el adaptador valida nombres y valores y rechaza duplicados sin distinguir mayúsculas.

Para un evento de arista, la resolución consulta las suscripciones de la arista, después las de su nodo origen y después las del grafo. Para un evento de nodo, consulta ese nodo y después el grafo. En cada evento se seleccionan **todas las suscripciones coincidentes del primer nivel que tenga coincidencias**. Los niveles restantes no añaden destinatarios. Una referencia de nodo/arista inválida no produce entregas coincidentes.

El esquema de suscripción acepta strings de nombre de evento no vacíos. `WebhookRuntimeListener` sólo proyecta los cinco nombres siguientes; declarar otro nombre en una suscripción no hace que el listener lo emita.

## Catálogo de eventos webhook

| Evento webhook | Origen en el runtime | Campos específicos |
|---|---|---|
| `execkernel.node.enter` | `runtime.session_started` o `runtime.node_visited` | `node_id: int` |
| `execkernel.edge.traverse` | `navigation.session.updated` | `edge_id: int`, `from: int`, `to: int` |
| `execkernel.session.update` | `runtime.session_started` o `navigation.session.updated` | `node_id: int` |
| `execkernel.node.terminal` | `terminal.reached` | `node_id: int`, `outputs: array` |
| `execkernel.rule.block` | `navigation.condition.fail` durante `choose` o `navigate` | `edge_id: int`, `rule: string`, `reason: ?string`, `ek_code: ?string`, `rule_context: array` |

Los cuatro primeros son notificaciones de resultado. `execkernel.rule.block` informa de una evaluación diagnóstica sobre contexto candidato, incluidas las actualizaciones propuestas; no afirma que una transición o escritura de estado haya concluido. Reanudar una sesión no genera un nuevo webhook de entrada o llegada a terminal.

El listener comprueba código y revisión del grafo, forma de la sesión, identidades de operación/evento y fase esperada antes de proyectar el evento. No transforma cualquier array sin correlación en un webhook. El [catálogo de eventos](https://docs.execkernel.org/es/reference/events-catalogue/) describe esos campos del runtime.

### Campos comunes del payload

| Campo | Tipo | Significado |
|---|---|---|
| `event` | `string` | Uno de los nombres de evento webhook proyectados. |
| `version` | `string` | Formato del payload webhook, actualmente `"1.0"`. |
| `graph` | `string` | Código canónico del grafo. |
| `graph_version` | `?string` | Revisión a la que está conectado el listener. |
| `event_id` | `string` | Identidad de la ocurrencia del evento webhook proyectado. |
| `runtime_event_id` | `string` | Identidad de la ocurrencia de origen en el runtime. |
| `operation_id` | `string` | Operación que produjo la ocurrencia. |
| `timestamp` | `string` | Timestamp de la operación en UTC, con formato `YYYY-MM-DDTHH:MM:SSZ`. |
| `session_id` | `string` | Sesión correlacionada con la operación. |
| `context_scope` | `"result"` o `"candidate"` | Indica si el contexto describe un resultado completado o una evaluación de regla candidata. |
| `context` | `array` | Contexto de sesión copiado para este evento. |
| `subscription_id` | `string` | Identidad de la suscripción seleccionada. |
| `delivery_id` | `string` | Identidad de la entrega de este evento a esa suscripción. |

El secreto y las cabeceras de transporte permanecen en la configuración. No son campos del payload del evento.

## Identidad e idempotencia

| Valor | Qué identifica |
|---|---|
| `runtime_event_id` del runtime | Una ocurrencia del runtime, distinta de otra ocurrencia dentro de la misma operación. Los aliases comparten la ocurrencia de origen. |
| `event_id` webhook | El listener calcula un hash de la ocurrencia del runtime y del nombre del evento webhook. Varias suscripciones pueden recibir ese mismo evento. |
| `subscription_id` | El resolver calcula un hash del código de grafo, revisión, ámbito, posición y URL de destino. |
| `delivery_id` | El listener calcula un hash de `event_id` y `subscription_id`. Identifica una pareja evento/suscripción. |
| Cabecera de idempotencia | El generador predeterminado calcula un hash de `delivery_id` y la URL de destino. Es una clave de entrega HTTP, no otro nombre de `event_id`. |

Una llamada directa al adaptador puede aportar sus propios `event_id` y `delivery_id` no vacíos. `WebhookDelivery::prepare()` crea la identidad de evento ausente con bytes aleatorios y deriva un ID de entrega ausente a partir del ID de evento, el ID opcional de suscripción y la URL. Los adaptadores de cola deben preparar la identidad antes de encolar y conservar el payload resultante para otro intento.

La cabecera de idempotencia es opcional y la controla `WebhookIdempotencyConfig`. Tu receptor decide cómo registrar y deduplicar las claves aceptadas. Reutilizar identidad y clave entre intentos no establece por sí solo procesamiento exactly-once.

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
| `Content-Type` | Se fija a `application/json`, sustituyendo una variante configurada sin distinguir mayúsculas. |
| `Accept` | Por defecto `application/json` si no se ha suministrado. |
| Cabecera de idempotencia configurada | Se añade si está activa, con el generador configurado. No puede llamarse `Content-Type`, `Accept` o `X-ExecKernel-Signature`. |
| `X-ExecKernel-Signature` | Con secreto string: `sha256=` seguido del HMAC SHA-256 hexadecimal en minúsculas de los **bytes crudos del cuerpo**. Sin secreto, no aparece. La firma que pudiera aportar quien llama se elimina y nunca se da por válida. |

La entrada del HMAC es únicamente el cuerpo. No antepongas timestamp, ID de evento, URL ni cabeceras. No decodifiques y vuelvas a codificar el JSON, recortes espacios, normalices saltos de línea ni añadas un salto al final antes de verificar: cualquiera de esas acciones cambia los bytes autenticados.

Esta petición de prueba completa utiliza identidades explícitas de prueba y la clave pública de ejemplo `reference-test-key`. Se construye mediante el codificador real; su cuerpo ocupa 393 bytes UTF-8 y **no tiene salto de línea final**.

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

Utiliza el [cuerpo exacto](../../examples/reference/webhook-signature-body.json), la [petición completa](../../examples/reference/webhook-signature-request.http) y el [vector de prueba](../../examples/reference/webhook-signature-vector.json) para reproducir la comprobación. El SHA-256 del cuerpo es `84c00ab1dd5f6db4fc6f6ee5276b052167f2950054883fb52f135cce2d2467e4`. La representación HTTP es un fixture, no una indicación para contactar con el host de ejemplo.

### Verificación en el receptor

A partir del cuerpo crudo recibido, su cabecera de firma y tu secreto configurado, esta función comprueba el formato exacto de la cabecera comparándola con el valor esperado completo:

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

Descarga [webhook-signature-verify.php](../../examples/reference/webhook-signature-verify.php). En un manejador HTTP PHP, lee `php://input` antes de decodificar el cuerpo, obtén `X-ExecKernel-Signature` mediante tu framework HTTP y llama a esta función. Decodifica y procesa el evento sólo después de que devuelva `true`.

El vector anterior devuelve `true`. Sustituir `R-42` por `R-43` conservando la cabecera original devuelve `false`. Una cabecera ausente representada como string vacío también devuelve `false`. Configura el secreto del receptor desde tus propios ajustes; la clave publicada sólo permite reproducir la prueba.

## Contrato de timeout, reintentos y circuito

El dispatcher resiliente recibe una configuración obligatoria `ResilientWebhookDispatcherConfig`. Estos valores pertenecen al adaptador, no a la suscripción del grafo; su constructor no proporciona valores universales de timeout o reintentos.

| Configuración | Tipo y restricción |
|---|---|
| `timeoutMs` | Entero mayor que cero; se utiliza para los timeouts de petición y conexión de cURL, en milisegundos. |
| `WebhookRetryPolicy.maxAttempts` | Entero al menos uno, incluido el primer envío. |
| `baseDelayMs` / `maxDelayMs` | Enteros no negativos en milisegundos. Máximo cero significa que no hay un tope configurado por debajo de `PHP_INT_MAX`. |
| `multiplier` | Float finito al menos `1.0`. La espera tras el intento `n` es `baseDelayMs × multiplier^(n - 1)`, redondeada y limitada por el máximo. |
| `WebhookCircuitBreakerConfig.failureThreshold` | Entero al menos uno; cuenta entregas fallidas después de terminar sus intentos. |
| `recoveryTimeoutMs` | Entero no negativo en milisegundos antes de que la siguiente petición pueda probar un circuito abierto. |
| `successThreshold` | Entero al menos uno; pruebas de recuperación correctas necesarias para cerrarlo. |
| `WebhookIdempotencyConfig` | `enabled`, `headerName` e implementación de `WebhookIdempotencyKeyGeneratorInterface` explícitos. |

| Resultado del transporte | Comportamiento del dispatcher |
|---|---|
| HTTP `200–299` | Éxito; el cuerpo de respuesta no determina la aceptación. |
| HTTP `408`, `429` o `500–599` | Reintenta mientras queden intentos. |
| Timeout o `WebhookTransportException` | Reintenta mientras queden intentos. |
| Otro estado HTTP, incluidas redirecciones | No reintenta; lanza `WebhookRetryExceededException`. cURL no sigue redirecciones. |
| Se agotan los intentos ante fallos reintentables | Lanza `WebhookRetryExceededException` y conserva el último fallo como excepción anterior. |
| Circuito abierto | Lanza `WebhookCircuitOpenException` antes del envío. Una llamada de recuperación half-open dispone de un intento. |

Los reintentos reutilizan el mismo objeto de petición, cuerpo, firma y clave de idempotencia. La política no interpreta `Retry-After` ni añade jitter. El estado del circuito se conserva por URL dentro del objeto dispatcher; no es un registro duradero compartido.

Quien llama directamente a `dispatch()` recibe los fallos de entrega. `WebhookRuntimeListener` aísla una entrega fallida, continúa con las demás suscripciones y puede avisar a su observador con `delivery_id`, `event` y la clase de excepción. Ese aviso no es un recibo HTTP. `AsyncWebhookDispatcher` sólo prepara y encola; durabilidad, workers, confirmaciones y recuperación corresponden a la integración de la cola.
