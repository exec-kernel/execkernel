---
title: "Configuración de webhooks"
description: "Elige los eventos y el ámbito de una notificación HTTP, conecta el listener de runtime y comprueba la petición que recibe otra aplicación."
---

Un webhook es una notificación HTTP que se envía cuando ocurre algo en un grafo. Tu aplicación puede utilizarlo para comunicar a otro servicio que una sesión ha entrado en un nodo, ha recorrido una arista o ha llegado a un terminal. El servicio receptor decide qué hacer con esa información.

Participan tres piezas: una **suscripción** selecciona el destino y los eventos; un **listener de runtime** convierte los eventos del motor en mensajes webhook; un **dispatcher** envía esos mensajes o los incorpora a una cola. Declarar una suscripción por sí solo no inicia una petición HTTP.

Esta guía conecta esas piezas con un endpoint que controlas. El ejemplo utiliza un proceso pequeño de revisión: el nodo `10` indica que la revisión está en curso, la arista `101` la completa y el nodo `20` es terminal. La notificación permite que otra aplicación asocie la finalización con la referencia `REQ-42`. Los webhooks funcionan de la misma manera con otros tipos de proceso.

## Elige qué necesita saber la otra aplicación

Las suscripciones utilizan nombres como `execkernel.node.terminal`. Son los nombres de la notificación HTTP, distintos de los nombres que recibe un listener de runtime, como `terminal.reached`.

| Evento webhook | Qué comunica a la aplicación receptora |
| --- | --- |
| `execkernel.node.enter` | Una sesión ha empezado en su raíz o ha visitado otro nodo. |
| `execkernel.edge.traverse` | Una elección ha recorrido una arista; incluye su origen y su destino. |
| `execkernel.session.update` | Una sesión ha empezado o ha completado una transición. |
| `execkernel.node.terminal` | Se ha alcanzado un nodo terminal; incluye sus salidas terminales. |
| `execkernel.rule.block` | Una condición ha bloqueado un intento de elección o navegación. Su contexto describe los valores del intento. |

En el ejemplo de revisión basta con suscribirse a `execkernel.node.terminal`. La aplicación receptora necesita el aviso de finalización; recibir además cada visita intermedia añadiría trabajo sin cambiar su decisión.

La distinción también afecta a la interpretación. Una notificación de terminal tiene `context_scope: "result"`. Una notificación de bloqueo tiene `context_scope: "candidate"`: esos valores se utilizaron para evaluar el intento y no tienen por qué formar parte de la sesión guardada. El [contrato de webhooks](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/) detalla los campos de cada evento.

## Configura el destino y el secreto compartido

El [grafo de revisión completo](../../examples/extending/webhook-graph.json) declara esta suscripción en su array `webhooks` de nivel raíz:

```json
{
  "webhooks": [
    {
      "url": "http://127.0.0.1:8089/webhook",
      "events": ["execkernel.node.terminal"]
    }
  ]
}
```

Es un fragmento de la definición del grafo. La URL apunta al receptor local de prueba que utilizaremos más adelante. En tu integración, sustitúyela por un endpoint controlado por la aplicación receptora y utiliza HTTPS fuera de la prueba local.

La suscripción admite tres campos:

| Campo | Función |
| --- | --- |
| `url` | El destino HTTP o HTTPS. |
| `events` | Una lista no vacía de los eventos webhook que se enviarán allí. |
| `secret` | Un secreto compartido opcional que se utiliza para firmar el cuerpo de la petición. |

Obtén el secreto de la configuración de tu aplicación antes de cargar el grafo. El archivo que acompaña a esta guía lo omite deliberadamente:

```php
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Infrastructure\Webhooks\WebhookConfig;

$definition = json_decode(
    file_get_contents(__DIR__ . '/webhook-graph.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$secret = getenv('WEBHOOK_SECRET');
if (!is_string($secret) || $secret === '') {
    throw new RuntimeException('Set WEBHOOK_SECRET for both sender and receiver.');
}

$definition['webhooks'][0] = WebhookConfig::fromArray(
    $definition['webhooks'][0] + ['secret' => $secret],
)->toArray();
$graph = (new ArrayGraphLoader($definition))->load('review-notice');
```

`WebhookConfig` valida la suscripción y `ArrayGraphLoader` la incorpora al grafo. El emisor y el receptor deben obtener el mismo secreto. El secreto permanece en la configuración de entrega y no se incluye en el cuerpo de la notificación.

Los tiempos de espera y los reintentos se configuran en el dispatcher. No son campos adicionales de la suscripción del grafo. Esta separación permite elegir cómo entregar los mensajes sin redefinir qué eventos anuncia el grafo.

## Elige el ámbito de la suscripción

Un array `webhooks` puede pertenecer al grafo completo, a un nodo o a una arista. Colócalo en la raíz de la definición para el grafo, dentro de una entrada de `nodes` para un nodo (`nodes[].webhooks`) o dentro de una entrada de `edges` para una arista (`edges[].webhooks`). El listener elige las suscripciones aplicables **para cada evento**, empezando por el ámbito relevante más específico.

| Evento que se va a entregar | Ámbitos que se examinan, por orden |
| --- | --- |
| `execkernel.edge.traverse` o `execkernel.rule.block` | La arista, su nodo de origen y el grafo |
| `execkernel.node.enter`, `execkernel.session.update` o `execkernel.node.terminal` | El nodo actual y el grafo |

En el primer ámbito que contenga suscripciones para ese evento, el listener selecciona **todas las suscripciones coincidentes de ese ámbito** y deja de buscar. No añade también las suscripciones de los ámbitos más generales.

Por ejemplo, la suscripción de terminal declarada en la raíz del grafo de revisión se aplica al nodo `20`. Si el nodo `20` tiene su propia suscripción de terminal, esa suscripción tiene prioridad. Si su lista local sólo incluye `execkernel.node.enter`, el evento de terminal sigue utilizando la suscripción del grafo: una suscripción a otro evento no la oculta.

Utiliza el ámbito del grafo para un destino común y el de nodo o arista cuando ese evento concreto necesite otros destinatarios. En los eventos de arista, el nodo que se consulta es el de **origen**, aunque una transición aceptada ya haya llevado la sesión al destino.

## Conecta el listener con un dispatcher HTTP

`WebhookRuntimeListener` lee las suscripciones del grafo y construye la notificación. `ResilientWebhookDispatcher` realiza la entrega HTTP mediante `CurlWebhookTransport`.

La [configuración del dispatcher](../../examples/extending/webhook-dispatcher.php) proporciona la función auxiliar de la aplicación `createWebhookDispatcher()`. Activa la firma a partir del secreto de la suscripción, la cabecera `Idempotency-Key` y un tiempo máximo de un segundo por intento. Aquí pedimos un solo intento; [Entrega de webhooks, reintentos y colas](https://docs.execkernel.org/es/extending/webhook-delivery/) desarrolla las opciones de reintento.

Con esa función cargada, registra el listener antes de ejecutar el grafo:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener;

require __DIR__ . '/webhook-dispatcher.php';

$sender = createWebhookDispatcher(maxAttempts: 1);
$failures = [];
$engine = (new ExecKernelFactory())->build();
$engine->attachRuntimeListener(new WebhookRuntimeListener(
    $graph,
    $sender,
    failureObserver: static function (array $failure) use (&$failures): void {
        $failures[] = $failure;
    },
));
```

El listener queda asociado al código y a la versión de este grafo. El observador de fallos pertenece a tu aplicación: registra el fallo definitivo de una entrega para poder comunicarlo por separado del resultado del grafo.

Ahora inicia la revisión y completa su única elección:

```php
use ExecKernel\Domain\Session\Context;

$started = $engine->start(
    $graph,
    'es',
    new Context(['reference' => 'REQ-42']),
    sessionId: 'review-42',
    timestamp: 1767225600,
    operationId: 'review-42-start',
);
$completed = $engine->choose(
    $graph,
    $started->state,
    101,
    'es',
    sessionId: 'review-42',
    timestamp: 1767225601,
    operationId: 'review-42-complete',
);
```

Empezar en el nodo `10` no coincide con la suscripción de terminal. Completar la arista `101` lleva al nodo `20` y produce una notificación de terminal. Los identificadores y las fechas fijos hacen reproducible este ejemplo; tu aplicación aporta las identidades de sus propias sesiones y operaciones.

El listener actúa cuando se publica el evento de resultado. Si tu aplicación debe guardar la sesión antes de publicar notificaciones externas, utiliza la publicación diferida de eventos que explica [Eventos y listeners de runtime](https://docs.execkernel.org/es/extending/events-listeners/). Un webhook no confirma por sí mismo una escritura en la base de datos.

## Lee la petición recibida

El receptor recibe un `POST` HTTP con JSON. Estas son algunas cabeceras de la petición capturada; los dos valores largos se muestran abreviados:

```http
POST /webhook HTTP/1.1
Host: 127.0.0.1:8089
Content-Type: application/json
Idempotency-Key: 637b91f1…e2c97c63
X-ExecKernel-Signature: sha256=b2c8f6ce…9ab9d11e
```

La firma permite comprobar el cuerpo con el secreto compartido. La clave de idempotencia permite reconocer otro intento de la misma entrega; la cabecera por sí sola no elimina duplicados.

Este fragmento procede del JSON que recibió el endpoint. Los cuatro identificadores largos se omiten en esta vista; la [petición HTTP capturada completa](../../examples/extending/webhook-request.http) contiene sus valores íntegros y los bytes originales del cuerpo.

```json
{
  "event": "execkernel.node.terminal",
  "version": "1.0",
  "graph": "review-notice",
  "graph_version": "1.0.0",
  "operation_id": "review-42-complete",
  "timestamp": "2026-01-01T00:00:01Z",
  "session_id": "review-42",
  "context_scope": "result",
  "context": {
    "reference": "REQ-42"
  },
  "node_id": 20,
  "outputs": []
}
```

La aplicación receptora puede utilizar `context.reference` para localizar su registro de revisión y `node_id` para identificar la etapa completada. `outputs` está vacío porque este grafo no declara salidas terminales. El campo `version` describe el formato del webhook y `graph_version` identifica la revisión del grafo.

El cuerpo completo también contiene `event_id`, `runtime_event_id`, `subscription_id` y `delivery_id`. Un evento identifica lo que ha ocurrido; una entrega identifica el mensaje destinado a una suscripción. Conserva la identidad de entrega al registrar la recepción o reintentar un mensaje guardado.

El contexto viaja en la notificación. Elige un destino que deba recibir esos valores de la aplicación; este JSON no es el payload de presentación que muestra tu interfaz.

## Comprueba la firma antes de utilizar el JSON

Calcula HMAC-SHA256: un código de autenticación obtenido a partir de los bytes originales del cuerpo y del secreto compartido. Compara el valor completo de la cabecera mediante `hash_equals()`:

```php
$rawBody = file_get_contents('php://input');
$receivedSignature = $_SERVER['HTTP_X_EXECKERNEL_SIGNATURE'] ?? '';
$expectedSignature = 'sha256=' . hash_hmac('sha256', $rawBody, $secret);

if (!hash_equals($expectedSignature, $receivedSignature)) {
    reply(401, ['error' => 'invalid_signature']);
}
```

Aquí `$secret` es el secreto configurado en el receptor y `reply()` es la pequeña función de respuesta del [receptor completo](../../examples/extending/webhook-receiver.php). Sus comprobaciones anteriores validan la ruta, el tipo de contenido JSON y el límite de tamaño del cuerpo.

Comprueba los bytes antes de decodificar y volver a codificar el JSON: cambiar los espacios cambiaría los bytes que se están verificando. Después, decodifica el cuerpo y valida el evento que espera tu aplicación. El receptor del ejemplo comprueba `execkernel.node.terminal`, el grafo `review-notice` en su revisión `1.0.0`, el nodo `20`, el contexto de resultado, un identificador de entrega y una referencia no vacía.

Para la petición anterior, el receptor registra la petición y responde:

```json
{"accepted":true,"reference":"REQ-42"}
```

Esta respuesta de prueba confirma que el endpoint ha aceptado la notificación. Tu aplicación receptora decide si su `2xx` significa «guardado para procesar» u «operación de negocio completada». El dispatcher considera ambos casos un éxito HTTP y no interpreta el cuerpo de la respuesta.

Comprobar la firma verifica la integridad y la posesión del secreto compartido. La aplicación receptora sigue decidiendo cómo tratar duplicados y reenvíos; la [guía de entrega](https://docs.execkernel.org/es/extending/webhook-delivery/) y el [contrato de firma](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/) desarrollan esos límites.

## Observa la integración en un proyecto PHP existente

El ejemplo completo consta del [grafo](../../examples/extending/webhook-graph.json), la [función de configuración del dispatcher](../../examples/extending/webhook-dispatcher.php), el [emisor](../../examples/extending/webhook-send.php) y el [receptor](../../examples/extending/webhook-receiver.php). Colócalos junto al directorio `vendor` de tu proyecto. El emisor utiliza tu instalación existente de ExecKernel y la extensión cURL de PHP.

En una terminal, inicia el receptor controlado con un directorio nuevo para su registro de peticiones:

```bash
export WEBHOOK_SECRET='local-example-secret'
export WEBHOOK_RECEIVER_DIR="$(mktemp -d)"
echo "$WEBHOOK_RECEIVER_DIR"
php -S 127.0.0.1:8089 webhook-receiver.php
```

Desde otra terminal, en el mismo directorio del proyecto, envía la notificación de finalización:

```bash
WEBHOOK_SECRET='local-example-secret' php webhook-send.php es direct 1
```

El emisor informa del nodo `20` y de una lista `listener_failures` vacía. El directorio que ha impreso el receptor contiene `requests.jsonl` con una petición y `http_status: 200`. Consulta ese registro para ver lo que ha llegado. Lo produce el endpoint de este ejemplo, no un historial automático del dispatcher. Detén el receptor local con Ctrl+C al terminar.

Para observarlo en el navegador, abre [Webhook Lab](https://showcase.execkernel.org/webhook-lab/). Su propio grafo envía una notificación de terminal y muestra la petición HTTP real y los bytes que devuelve el receptor. La finalización del grafo y el estado de entrega aparecen por separado: esa es la distinción que conviene trasladar a tu aplicación.
