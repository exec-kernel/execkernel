---
title: "Errores del cliente, transporte y diagnóstico"
description: "Distingue una elección rechazada de un fallo de transporte, configura los reintentos reales del SDK y recupera una sesión cuando el resultado es incierto."
---

Cuando una llamada del cliente falla, tu aplicación necesita resolver dos preguntas: qué puede explicar a la persona que la utiliza y qué ha conservado realmente la API. Un rechazo documentado puede indicar por qué no se acepta una elección. Un fallo de conexión o una respuesta ilegible pueden dejar incierto el resultado de una escritura. Tratar ambos casos como «vuelve a intentarlo» puede repetir una operación que ya tuvo éxito.

Esta guía utiliza los clientes remotos presentados en [SDK PHP remoto](https://docs.execkernel.org/es/integration/remote-php-sdk/) y [SDK de JavaScript y TypeScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/). Se centra en cómo responde la aplicación ante un fallo, incluida la recuperación de una sesión conocida antes de decidir qué enviar después.

## Identifica qué permite saber el fallo

| Situación | Qué sabe el cliente | Qué hace tu aplicación |
|---|---|---|
| La API rechaza una elección porque no se cumple su condición | Ha recibido una respuesta de error utilizable, con código y estado HTTP. | Explicar que la elección no está disponible y recuperar la sesión actual para presentar sus opciones. |
| No se puede contactar con el servicio | El transporte no ha proporcionado una respuesta utilizable de la API. | Mostrar el problema de conexión. Si se intentaba escribir, mantener el resultado como incierto hasta poder comprobar la sesión. |
| Se ha enviado una elección, pero su respuesta se ha perdido o no es válida | El cliente local no tiene un estado nuevo confirmado; la API puede haberlo guardado. | Consultar el identificador de sesión conocido y actualizar la vista antes de decidir si hace falta otra operación. |

Un estado HTTP de error, por sí solo, no demuestra que se haya revertido cualquier escritura. Interpreta el error documentado junto a la operación que lo produjo. [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/) desarrolla la diferencia entre un rechazo confirmado y una persistencia incierta.

## Lee el error del SDK y decide el mensaje de la aplicación

El SDK PHP lanza excepciones derivadas de `ExecKernel\Exceptions\ExecKernelException`. Su método `code()` devuelve el código de ExecKernel; `details()` contiene los metadatos disponibles, como `http` y `trace_id`. Los fallos de transporte utilizan `ExecKernelConnectionException` o `ExecKernelTimeoutException`. Una respuesta remota puede dar lugar a una excepción de estado o a `ExecKernelExecutionException`, según su código.

El código resulta útil junto a la clase de excepción y los metadatos de la respuesta. Por ejemplo, `EK-SYS-002` puede aparecer en un fallo de transporte o cuando no se ha confirmado la persistencia. Comprobar únicamente esa cadena no permite distinguir todos los resultados.

En el siguiente fragmento, `$client` es un cliente PHP remoto configurado, `$state` es su último `SessionStateDTO` y `$edgeId` identifica la elección enviada por tu aplicación. La aplicación conserva un resultado que puede convertir en un mensaje o en la siguiente vista:

```php
use ExecKernel\Exceptions\ExecKernelConnectionException;
use ExecKernel\Exceptions\ExecKernelException;
use ExecKernel\Exceptions\ExecKernelTimeoutException;

try {
    $next = $client->navigate($state, $edgeId);
    $outcome = ['kind' => 'updated', 'state' => $next];
} catch (ExecKernelConnectionException | ExecKernelTimeoutException $error) {
    $outcome = ['kind' => 'check-session', 'session_id' => $state->sessionId];
} catch (ExecKernelException $error) {
    $outcome = [
        'kind' => $error->code() === 'EK-SEC-NAV-002' ? 'rejected' : 'error',
        'code' => $error->code(),
        'http' => $error->details()['http'] ?? null,
        'trace_id' => $error->details()['trace_id'] ?? null,
    ];
}
```

Para `rejected`, tu aplicación puede explicar que la elección no está disponible. Para `check-session`, puede indicar que no ha podido confirmar el resultado e iniciar la recuperación. Mantén el mensaje de la aplicación separado del texto sin procesar de la excepción y de los datos de negocio que pueda contener su contexto.

El SDK JavaScript utiliza `ExecKernelError`, con `ekCode`, `type`, `message` y `context`. Un `fetch` rechazado se convierte en `EK-EXTERNAL-000` con tipo `NetworkError`. Un JSON inválido tras una respuesta 2xx produce `EK-SYS-003` con tipo `InvalidResponse`; tras un estado de error, produce `EK-EXTERNAL-000`. El estado HTTP y la referencia de traza disponibles se conservan en `context`.

Esta función adopta la misma decisión de aplicación con una `Session` de JavaScript y el identificador de la elección:

```js
const { ExecKernelError } = require('@execkernel/sdk');

async function submitChoice(session, edgeId) {
  try {
    await session.selectEdge(edgeId);
    return { kind: 'updated', payload: session.currentPayload };
  } catch (error) {
    if (!(error instanceof ExecKernelError)) throw error;
    return {
      kind: error.ekCode === 'EK-SEC-NAV-002' ? 'rejected' : 'check-session',
      code: error.ekCode,
      http: error.context.http ?? null,
      traceId: error.context.trace_id ?? null,
    };
  }
}
```

Estos ejemplos utilizan el código que devuelve la API independiente para una elección bloqueada. El mapeo de errores en la frontera HTTP puede diferir del código que genera el core integrado directamente. Consulta el código correspondiente a tu modalidad de integración; la [referencia de errores](https://docs.execkernel.org/es/reference/error-codes-exceptions/) ofrece la consulta más amplia.

## Recupera una sesión conocida tras perder la respuesta

Retomamos el grafo `learning-path` de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/) y su adaptación al catálogo de la API de [Integración con la API HTTP](https://docs.execkernel.org/es/integration/http-api/). En el nodo `10`, la arista `101` selecciona una guía y llega al terminal `20`; la `102` selecciona la práctica y llega al terminal `30` cuando `practiceEnabled` es verdadero.

Empieza con la práctica deshabilitada. Elegir `102` produce HTTP `403` y `EK-SEC-NAV-002`. Reanudar esa sesión devuelve el nodo `10`. La aplicación puede mostrar las opciones actuales y explicar el rechazo.

Ahora envía la misma elección con `practiceEnabled: true`, pero pierde la respuesta después de que la API la procese. El DTO PHP local sigue describiendo el nodo `10`, mientras que la API ya ha guardado el nodo `30`:

![La respuesta perdida deja la vista local en el nodo 10 mientras la API ha guardado el nodo 30. La aplicación consulta la sesión conocida y actualiza su vista al nodo 30.](../../assets/integration/cards-07/diagnostics-uncertain-es.svg)

Utiliza el identificador conocido para obtener un resumen y después un estado actualizado con su payload. Aquí `$lang` es el idioma de presentación solicitado por tu aplicación:

```php
$status = $client->status($state->sessionId);
$recovered = $client->resume($state->sessionId, $lang);

$currentNode = $status->currentNode;
$nextViewPayload = $recovered->payload;
```

`status()` proporciona un resumen; `resume()` devuelve el estado y el payload de presentación con el que reconstruir la vista. En JavaScript, la lectura actualizada equivalente es `client.restoreSession(sessionId)`. Pasar en su lugar un snapshot exportado reconstruye una copia local, como explica [Builders, payloads y snapshots de sesión](https://docs.execkernel.org/es/integration/builders-payloads-snapshots/).

El ejemplo completo [diagnostics-recovery.php](https://docs.execkernel.org/examples/integration/diagnostics-recovery.php) ejecuta ambos casos contra una API. Su transporte didáctico `LoseOneChoiceReply` delega en el transporte HTTP real y después descarta deliberadamente una respuesta correcta a la elección. La pérdida de respuesta es simulada; la transición guardada por la API y las consultas posteriores son reales. El programa envía esa elección aceptada una sola vez y obtiene:

```json
{
  "rejected_choice": { "code": "EK-SEC-NAV-002", "http": 403 },
  "node_after_rejection": 10,
  "uncertain_code": "EK-SYS-002",
  "choice_requests_after_rejection": 1,
  "status_node": 30,
  "recovered_node": 30,
  "recovered_terminal": true,
  "recovered_context": { "practiceEnabled": true }
}
```

El extracto omite el evento de diagnóstico con su identificador de traza generado. Para utilizar el programa completo en un proyecto PHP existente, colócalo junto a `vendor/`, configura `EXECKERNEL_BASE_URL` y, cuando se requiera, `EXECKERNEL_API_TOKEN`, y deja disponible `learning-path` en el catálogo de la API. Ejecuta `php diagnostics-recovery.php es`; al terminar, el programa elimina su sesión temporal.

La recuperación necesita un identificador que tu aplicación ya conozca. Si la respuesta de `start` se pierde antes de recibir el nuevo identificador, estas rutas de sesión no ofrecen una búsqueda mediante una clave de creación aportada por el cliente. Repetir `start` puede crear otra sesión. Decide cómo reconcilia tu aplicación esa creación en lugar de considerar un nuevo inicio como confirmación del primero.

## Configura los tiempos de espera y reintentos del transporte utilizado

| Cliente o transporte | Tiempo de espera | Reintentos |
|---|---|---|
| `HttpTransport` nativo de PHP | Utiliza `Config::timeoutSeconds()`; el valor predeterminado es 10 segundos. Un fallo al abrir la conexión puede aparecer como excepción de conexión, mientras que una lectura que agota el tiempo aparece como excepción de timeout. | El cliente PHP aplica su política configurada únicamente a `inspect()` y `status()`. |
| `GuzzleTransport` de PHP con cliente PSR-18 inyectado | El cliente HTTP inyectado controla su tiempo de espera. Este transporte no le aplica el timeout de la configuración del SDK. | Se aplica la misma política del cliente PHP si la excepción de transporte permite el reintento. |
| `HttpTransport` incluido en JavaScript | Realiza una llamada a `fetchImpl`; no añade un plazo límite. Tu aplicación puede proporcionar una implementación de fetch que lo incorpore. | No incluye un bucle de reintentos automáticos. |

En PHP, los reintentos están deshabilitados por defecto. Esta configuración permite dos intentos adicionales, separados por 25 milisegundos, para una lectura que admita reintentos:

```php
use ExecKernel\Config\Config;
use ExecKernel\Utils\RetryPolicy;

$config = new Config(
    baseUrl: $baseUrl,
    authToken: $token,
    retryPolicy: new RetryPolicy(retries: 2, backoffMs: 25),
    timeoutSeconds: 3,
);
```

La política acepta excepciones de conexión o de timeout salvo que sus metadatos de transporte las marquen expresamente como no reintentables. Recibir un error HTTP `503` no provoca por sí mismo un reintento en este bucle. `start()`, `navigate()`, `resume()` y `destroy()` quedan fuera. En particular, `inspect()` utiliza HTTP POST, pero el SDK la marca como lectura; `resume()` queda fuera de esta política de reintentos.

En JavaScript, inyecta el plazo donde configuras el cliente que se ejecuta en tu servidor. Este ejemplo utiliza un runtime compatible con `AbortSignal.timeout`:

```js
const { ExecKernelClient } = require('@execkernel/sdk');

const client = new ExecKernelClient({
  baseUrl,
  apiKey,
  flowId: 'learning-path',
  fetchImpl: (url, init) =>
    fetch(url, { ...init, signal: AbortSignal.timeout(3000) }),
});
```

El fetch abortado se comunica como `NetworkError`; el SDK no introduce una excepción de timeout separada para esta función. El plazo limita cuánto espera el cliente. No deshace una escritura que la API ya haya aceptado.

## Registra diagnósticos útiles

Utiliza un identificador de correlación para relacionar las llamadas con el trabajo de tu aplicación y conserva el identificador de traza de la respuesta cuando esté disponible. `SdkEventDispatcher` en PHP y el cliente JavaScript ofrecen los eventos de diagnóstico `http:request`, `http:response` y `session:error`. Sus representaciones contienen campos operativos acotados, como método, patrón de endpoint, estado, código e identificador de traza, en lugar de la petición completa.

El ejemplo PHP añade un listener de esta forma:

```php
$events->on(
    SdkEventDispatcher::EVENT_SESSION_ERROR,
    static function (array $event) use (&$diagnostics): void {
        $diagnostics[] = $event['error'];
    },
);
```

Pasa `$events` al parámetro `dispatcher` del cliente para recibir esos eventos. Los listeners son observadores cuya ejecución no se garantiza: si uno falla, no cambia un resultado confirmado del SDK. Mantén el trabajo de negocio que deba completarse en el flujo explícito de operaciones de tu aplicación.

Esta representación se aplica a los eventos de diagnóstico citados. Los eventos de payload de sesión contienen datos de la aplicación y deben tratarse según su finalidad. [Depuración y resolución de problemas](https://docs.execkernel.org/es/production/debugging-troubleshooting/) desarrolla la investigación posterior cuando ya conoces la operación, el código de error y la referencia de traza.
