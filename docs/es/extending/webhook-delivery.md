---
title: "Entrega de webhooks, reintentos y colas"
description: "Elige la entrega directa o encolada, configura los reintentos y decide cómo registra tu aplicación los fallos y trata las peticiones duplicadas."
---

Una entrega webhook intenta hacer llegar una notificación al destino HTTP de una suscripción. El servicio receptor puede no estar disponible, puede rechazar la petición o puede terminar su trabajo después de que el emisor haya agotado su tiempo de espera. Tu aplicación necesita decidir cuánto esperar, cuándo volver a intentarlo y dónde conservar un mensaje que aún requiere atención.

ExecKernel proporciona un dispatcher que envía peticiones HTTP con reintentos y un adaptador que entrega mensajes a una cola. Tu aplicación elige cómo conectarlos y aporta el almacenamiento y el procesamiento que necesita el trabajo encolado.

Retomaremos el ejemplo de revisión de [Configuración de webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/): completar la arista `101` lleva al nodo terminal `20` del grafo `review-notice` y envía `execkernel.node.terminal` para la referencia `REQ-42`. Esta página cambia el comportamiento de entrega y conserva aquella suscripción y su receptor.

## Elige dónde espera tu aplicación

En la **entrega directa**, `WebhookRuntimeListener` llama a `ResilientWebhookDispatcher` durante la publicación del evento. El dispatcher realiza sus intentos HTTP y las esperas entre intentos antes de devolver el control. Es una opción sencilla cuando el receptor responde rápido y una pequeña demora encaja en el tiempo de respuesta de la operación.

En la **entrega encolada**, el listener llama a `AsyncWebhookDispatcher`. Ese adaptador prepara el mensaje y llama al método `enqueue()` de tu cola. Otra parte de tu aplicación debe leer más adelante el mensaje guardado y enviarlo mediante un dispatcher HTTP.

| Opción | Qué ha terminado cuando el listener devuelve el control | Cuándo resulta útil |
| --- | --- | --- |
| Directa | La entrega HTTP ha tenido éxito o el dispatcher ha dejado de intentarlo. | Se admite una espera breve y limitada. |
| Encolada | Ha terminado la llamada a `enqueue()` de la cola. | La entrega debe procesarse por separado de la operación del grafo. |

La cola determina qué significa «encolado». Si sólo guarda el elemento en memoria, éste dura lo que dure ese objeto. Si tu aplicación necesita conservar el mensaje tras un reinicio, utiliza almacenamiento persistente y un procesador capaz de recuperar el trabajo pendiente.

Son observaciones distintas: **una cola ha aceptado el mensaje**, **un endpoint HTTP ha respondido con `2xx`** y **la aplicación receptora ha completado su operación de negocio**. Decide cuál necesita mostrar tu interfaz o tu sistema de observación.

## Define una política HTTP con un límite de intentos

`ResilientWebhookDispatcher` combina una política de reintentos, un tiempo máximo de espera, un circuit breaker y la configuración de una cabecera de idempotencia. La [función de configuración completa](../../examples/extending/webhook-dispatcher.php) incluye los imports y construye esta configuración; con `maxAttempts: 3`, sus ajustes principales son:

```php
$sender = new ResilientWebhookDispatcher(
    new ResilientWebhookDispatcherConfig(
        retryPolicy: new WebhookRetryPolicy(
            maxAttempts: 3,
            baseDelayMs: 100,
            multiplier: 2.0,
            maxDelayMs: 1000,
        ),
        timeoutMs: 1000,
        circuitBreaker: new WebhookCircuitBreakerConfig(
            failureThreshold: 3,
            recoveryTimeoutMs: 30000,
            successThreshold: 1,
        ),
        idempotency: new WebhookIdempotencyConfig(
            enabled: true,
            headerName: 'Idempotency-Key',
            generator: new DefaultWebhookIdempotencyKeyGenerator(),
        ),
    ),
    transport: new CurlWebhookTransport(),
);
```

`maxAttempts` incluye la primera petición. Tres intentos permiten, por tanto, un máximo de dos reintentos. Tras un fallo reintentable, el ejemplo espera `100 ms` antes del segundo intento y `200 ms` antes del tercero. El multiplicador aumenta las esperas posteriores y `maxDelayMs` limita cada espera individual a `1000 ms`.

`timeoutMs` se aplica a cada intento HTTP. Si los tres agotan su segundo de espera, esta configuración puede mantener ocupado al proceso que llama durante aproximadamente `3,3 segundos`, más los costes adicionales de ejecución, para una sola entrega. Varias suscripciones pueden sumar sus respectivos tiempos. Elige el timeout y el número de intentos según las necesidades de respuesta de tu aplicación.

Las esperas siguen la política configurada. El dispatcher no interpreta `Retry-After`, no introduce una variación aleatoria de los intervalos ni programa un reintento en segundo plano después de devolver el control.

### ¿Qué resultados provocan otro intento?

| Resultado | Comportamiento del dispatcher |
| --- | --- |
| HTTP `200–299` | Acepta la entrega y devuelve el control. |
| Fallo de transporte o timeout | Reintenta si queda algún intento disponible. |
| HTTP `408` o `429` | Reintenta si queda algún intento disponible. |
| HTTP `500–599` | Reintenta si queda algún intento disponible. |
| Otros estados HTTP, incluidos los demás `4xx` y los `3xx` | Termina inmediatamente con un error de entrega. |

El transporte cURL no sigue redirecciones. Si un endpoint responde con `302`, configura su destino final en lugar de esperar que el dispatcher siga la redirección.

Un `401` suele requerir revisar las credenciales del receptor o la comprobación de la firma; repetir la misma petición no corregiría esa configuración. Un `503` temporal puede desaparecer antes del siguiente intento. La política distingue esos casos y tu aplicación se ocupa del fallo definitivo.

## Observa un `503` seguido de un `200` reales

El [receptor de prueba](../../examples/extending/webhook-receiver.php) de la guía de configuración puede rechazar deliberadamente la primera petición válida de cada entrega. El ajuste `WEBHOOK_FAIL_FIRST=1` hace que responda una vez con `503` y con `200` a la siguiente petición.

Utiliza el mismo [grafo](../../examples/extending/webhook-graph.json), [emisor](../../examples/extending/webhook-send.php), [configuración del dispatcher](../../examples/extending/webhook-dispatcher.php) y receptor en tu proyecto PHP existente. Inicia el receptor con un directorio de registro nuevo para que los intentos anteriores no influyan en la prueba:

```bash
export WEBHOOK_SECRET='local-example-secret'
export WEBHOOK_RECEIVER_DIR="$(mktemp -d)"
echo "$WEBHOOK_RECEIVER_DIR"
WEBHOOK_FAIL_FIRST=1 php -S 127.0.0.1:8089 webhook-receiver.php
```

Desde otra terminal en ese proyecto, solicita una entrega directa con un máximo de tres intentos:

```bash
WEBHOOK_SECRET='local-example-secret' php webhook-send.php es direct 3
```

Estos campos se han extraído de las dos entradas capturadas en el archivo `requests.jsonl` del receptor:

```json
[
  {
    "request_number": 1,
    "reference": "REQ-42",
    "http_status": 503
  },
  {
    "request_number": 2,
    "reference": "REQ-42",
    "http_status": 200
  }
]
```

El emisor esperó `100 ms` tras la primera respuesta y volvió a enviar la misma notificación. La segunda respuesta terminó la entrega, por lo que no hubo una tercera petición. Las dos peticiones capturadas tenían los mismos bytes JSON, `delivery_id`, firma y `Idempotency-Key`.

![El dispatcher envía una primera petición, recibe 503, espera 100 milisegundos y vuelve a enviar la misma entrega. El receptor responde con 200 y termina la entrega HTTP; su procesamiento de negocio conserva un resultado propio.](../../assets/extending/cards-05/webhook-retry-es.svg)

Son **registros del receptor escritos por la aplicación de ejemplo**. No proceden de un historial de intentos incorporado en `ResilientWebhookDispatcher`. [Configuración de webhooks](https://docs.execkernel.org/es/extending/configure-webhooks/) explica la petición completa; también puedes consultar la [captura HTTP](../../examples/extending/webhook-request.http).

El ejemplo registra una petición y responde si la ha aceptado. No actualiza un registro de negocio. Detén el receptor local con Ctrl+C al terminar.

## Gestiona el momento en que cesan los intentos

Si fallan todos los intentos permitidos, o el receptor devuelve un estado no reintentable, una llamada directa a `$sender->dispatch($config, $payload)` lanza `WebhookRetryExceededException`. Pese a su nombre, esta excepción también cubre una respuesta no reintentable que detiene la entrega en el primer intento.

El motor observa otro comportamiento porque el listener de runtime gestiona los fallos del dispatcher. `WebhookRuntimeListener` los comunica mediante su `failureObserver` opcional y permite que continúen la operación del grafo y los demás destinatarios seleccionados. La espera de los intentos HTTP sí puede retrasar la operación.

El ejemplo de configuración recoge los registros del observador. Una aplicación puede escribirlos en su propio logger:

```php
$listener = new WebhookRuntimeListener(
    $graph,
    $sender,
    failureObserver: static function (array $failure): void {
        error_log(json_encode($failure, JSON_THROW_ON_ERROR));
    },
);
```

Cada registro contiene `delivery_id`, `event` y la clase de excepción. Informa del fallo de la entrega después de terminar sus intentos; no se llama por cada reintento intermedio. El registro omite el secreto, la URL completa y el cuerpo de la notificación.

Por ejemplo, limitar a un intento la prueba del `503` sigue dejando el resultado del grafo en el nodo `20`, mientras el observador informa del fallo de entrega. Tu aplicación puede mostrar «revisión completada; notificación fallida» y conservar un mensaje para procesarlo más adelante mediante su propio almacenamiento.

### Deja que un endpoint indisponible se recupere

El circuit breaker de webhooks deja de enviar nuevas entregas a una URL que falla repetidamente. En la configuración anterior, tres entregas consecutivas terminadas en fallo abren el circuito durante `30000 ms`. Una entrega cuyos tres intentos fallen cuenta como **un** fallo para ese umbral.

Mientras el circuito está abierto, la llamada falla con `WebhookCircuitOpenException` sin realizar una petición HTTP. Tras el intervalo de recuperación, la siguiente llamada puede realizar un único intento de prueba. Con `successThreshold: 1`, una prueba satisfactoria cierra el circuito y una fallida vuelve a abrirlo.

El breaker se mantiene en el objeto dispatcher y distingue los destinos por URL. No se activa por sí solo para enviar un mensaje cuando vence el intervalo, y su estado no se comparte de forma duradera entre procesos. Reutiliza una instancia cuando quieras que su historial influya en las entregas posteriores.

## Traslada el envío al procesamiento de tu aplicación

Para encolar, utiliza `AsyncWebhookDispatcher` como objeto de entrega al registrar por primera vez el listener. Esta conexión alternativa crea un motor nuevo:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Webhooks\AsyncWebhookDispatcher;
use ExecKernel\Infrastructure\Webhooks\InMemoryWebhookQueue;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;

$queue = new InMemoryWebhookQueue();
$delivery = new AsyncWebhookDispatcher($queue);
$engine = (new ExecKernelFactory())->build();
$engine->attachRuntimeListener(new WebhookRuntimeListener($graph, $delivery));
```

`$graph` es el mismo grafo de revisión presentado al principio, con su destino y su secreto ya configurados. Ejecuta el inicio y la finalización como explica la guía de configuración. En ese momento hay un mensaje encolado y el adaptador de cola no ha realizado ninguna petición HTTP.

El modo `queued` del emisor proporcionado muestra esa frontera:

```json
{"stage":"enqueued","node":20,"queued_messages":1,"listener_failures":[]}
```

Después, el ejemplo realiza este paso de procesamiento una sola vez, en el mismo proceso PHP:

```php
foreach ($queue->items() as $item) {
    $sender->dispatch($item['config'], $item['payload']);
}
```

`$sender` es el dispatcher HTTP configurado antes. Recibe la configuración y el payload originales, incluida su identidad de entrega. Que `dispatch()` devuelva el control significa que ha recibido un `2xx` HTTP; una excepción indica que el procesador debe decidir cómo conservar o rechazar el mensaje.

Para ejecutar el recorrido completo con un receptor nuevo, utiliza `WEBHOOK_SECRET='local-example-secret' php webhook-send.php es queued 3`. El emisor informa primero de `enqueued` y después de `http_accepted`. El segundo informe llega después del envío HTTP, no de la inserción en la cola.

`InMemoryWebhookQueue::items()` sólo devuelve la lista almacenada. No reserva, elimina ni confirma elementos. Volver a ejecutar el bucle vuelve a enviarlos. El ejemplo muestra dónde empieza el procesamiento; un procesador de producción necesita su propio mecanismo de recuperación y ciclo de vida de mensajes.

| Componente | Responsabilidad |
| --- | --- |
| Dispatcher HTTP | Envía una petición, aplica su política inmediata de reintentos e informa del éxito o del fallo. |
| Implementación de la cola | Acepta y conserva la configuración y el payload con la durabilidad que requiere tu aplicación. |
| Procesador de la aplicación | Obtiene trabajo encolado, llama al dispatcher, registra resultados y confirma, reprograma o aparta los mensajes fallidos. |
| Aplicación receptora | Comprueba la petición, trata los duplicados y realiza o programa su operación de negocio. |

`WebhookQueueInterface` sólo declara `enqueue()`. ExecKernel no proporciona mediante esa interfaz un worker ni un protocolo persistente para extraer y confirmar mensajes. La integración de cola de tu aplicación aporta esas piezas.

## Cuenta con peticiones duplicadas

Un timeout significa que el emisor ha dejado de esperar. El receptor puede haber guardado o procesado la primera petición antes de que su respuesta se pierda o se retrase. El reintento puede entregar, por tanto, la misma notificación dos veces.

El dispatcher prepara una petición y la reutiliza en sus intentos. Con la configuración de idempotencia del ejemplo, esos intentos comparten una `Idempotency-Key` derivada de la identidad de entrega y del destino. Volver a procesar el mismo mensaje almacenado conserva esa identidad; construir un payload nuevo sin ella crea una nueva ocurrencia.

El receptor debe dar utilidad a esa clave. Por ejemplo, puede guardar `delivery_id` junto con el resultado de la operación de negocio en la misma transacción de la aplicación. Si vuelve a llegar la misma entrega, puede devolver la aceptación registrada sin aplicar dos veces la operación. El receptor de prueba sólo cuenta intentos; no implementa esa deduplicación de negocio.

Varias suscripciones pueden producir identidades de entrega distintas para el mismo evento. Si una acción de negocio debe ocurrir una sola vez entre varias suscripciones o eventos, haz respetar también en tu aplicación la identidad de negocio correspondiente, como la referencia de la revisión.

Los reintentos inmediatos y una cola no aportan una garantía de ejecución de negocio exactamente una vez. Conserva información suficiente en tu aplicación para distinguir mensajes encolados, intentos HTTP, peticiones aceptadas y trabajo completado. Esos registros permiten decidir qué se puede reintentar con seguridad y qué requiere investigación.
