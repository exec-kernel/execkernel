---
title: "Webhooks"
description: "Notifica a otro servicio cuando ocurre algo, con firmas, reintentos y colas."
---

En [Reaccionar a eventos](reacting-to-events.md), un listener actualiza un resumen local cuando avanza una sesión. Un listener de webhooks puede notificar a otro servicio en su lugar. Aquí completaremos un pequeño proceso de revisión, enviaremos una notificación firmada a un receptor local y observaremos qué ocurre si la entrega falla.

Intervienen tres piezas: una **suscripción** en el grafo (dónde enviar las notificaciones y qué eventos enviar), un **listener** que convierte los eventos de ejecución en mensajes y un **dispatcher** que los envía o encola. Una suscripción por sí sola no envía nada.

## Preparar el ejemplo

Descarga estos cuatro archivos junto al directorio `vendor/` de tu proyecto PHP:

- [webhook-graph.json](https://docs.execkernel.org/examples/extending/webhook-graph.json): el grafo review-notice, con una elección que conduce del nodo 10 al terminal 20.
- [webhook-send.php](https://docs.execkernel.org/examples/extending/webhook-send.php): carga el grafo, configura el listener y confirma la sesión antes de publicar.
- [webhook-dispatcher.php](https://docs.execkernel.org/examples/extending/webhook-dispatcher.php): configuración de entrega HTTP y reintentos.
- [webhook-receiver.php](https://docs.execkernel.org/examples/extending/webhook-receiver.php): receptor local de inspección, con verificación de firma y un fallo temporal controlado.

El emisor utiliza la extensión cURL de PHP. El receptor utiliza el servidor de desarrollo de PHP solo para esta prueba local. No necesitas desplegar la API HTTP de ExecKernel.

El grafo contiene esta suscripción:

```json
{
  "url": "http://127.0.0.1:8089/webhook",
  "events": ["execkernel.node.terminal"]
}
```

El ejemplo proporciona el secreto de firma desde el entorno al cargar la definición. Mantén en privado las credenciales y los payloads completos de los webhooks, y permite únicamente destinos de confianza para tu aplicación. Si quieres un adaptador de aplicación que proporcione el secreto en el momento del envío, consulta [Proteger tu integración](../production/security.md).

## Arrancar el receptor

El receptor comprueba el HMAC sobre el **cuerpo de la petición sin procesar** y después valida el evento. Para cada identidad de entrega, la primera petición válida devolverá 503 cuando esté activado el indicador de fallo.

Establece un secreto de prueba compartido y crea un directorio privado nuevo para las peticiones capturadas. Este ejemplo de shell utiliza OpenSSL para generar el secreto:

```bash
export WEBHOOK_SECRET="$(openssl rand -hex 32)"
export WEBHOOK_RECEIVER_DIR="$(mktemp -d)"
chmod 700 "$WEBHOOK_RECEIVER_DIR"
WEBHOOK_FAIL_FIRST=1 php -S 127.0.0.1:8089 webhook-receiver.php
```

Mantén el servidor en loopback. El receptor registra los cuerpos sin procesar y las cabeceras para inspeccionarlos; no es un receptor de producción, una transacción de negocio ni una implementación de eliminación persistente de duplicados.

## Enviar la notificación

En otro terminal, con el mismo `WEBHOOK_SECRET` y directorio de trabajo, ejecuta:

```bash
php webhook-send.php en direct 3
```

El tercer argumento permite tres intentos en total, incluido el primero. El script registra un `WebhookRuntimeListener` para el grafo y utiliza el dispatcher configurado para la entrega.

Inicia la sesión, la guarda y después elige la arista 101. Ambos resultados correctos utilizan eventos aplazados y confirman el guardado en archivos antes de publicar el lote correspondiente. Por tanto, la notificación terminal se produce después de confirmar el progreso. El ejemplo utiliza identificadores fijos y un único escritor; utiliza un directorio de pruebas nuevo para ejecuciones independientes, no el almacenamiento de sesiones en servicio de tu aplicación.

![El receptor responde 503 al primer intento y 200 al segundo; el reintento transporta la misma entrega.](https://docs.execkernel.org/docs-assets/extending/webhook-retry-es.svg)

El emisor informa del nodo terminal 20. El archivo `requests.jsonl` del receptor contiene dos peticiones, con estados HTTP 503 y 200. Compara sus cuerpos sin procesar, `delivery_id`, firma y cabecera de idempotencia: el reintento representa la misma entrega, no otra navegación.

Detén el servidor de pruebas al terminar. Para repetir el experimento, utiliza un nuevo directorio de registros del receptor.

## Eventos y ámbito

| Evento | Se envía cuando |
| --- | --- |
| `execkernel.node.enter` | Una sesión comienza o llega a un nodo |
| `execkernel.edge.traverse` | Se recorre una arista elegida |
| `execkernel.session.update` | Una sesión comienza o avanza |
| `execkernel.node.terminal` | Se alcanza un nodo final |
| `execkernel.rule.block` | Una regla bloquea un intento de elección |

Las suscripciones pueden estar en el grafo, un nodo o una arista. Para cada evento se seleccionan todas las suscripciones coincidentes en el primer ámbito que tenga coincidencias. Los eventos de arista comprueban la arista, después su nodo de origen y después el grafo. Los eventos de nodo comprueban ese nodo y después el grafo. No se añade una suscripción de ámbito más amplio si existe un ámbito más específico con coincidencias.

Los eventos de éxito describen el resultado; una notificación de bloqueo por regla puede contener el contexto propuesto. No trates ninguno de los dos tipos de mensaje como autorización para acciones de aplicación ajenas a ellos.

## Reintentos y fallos de entrega

| Respuesta | Qué hace el dispatcher |
| --- | --- |
| `2xx` | Termina |
| Timeout, error de red, `408`, `429`, `5xx` | Reintenta mientras queden intentos |
| Otros estados, incluidos `3xx` | Se detiene con un error de entrega; no sigue redirecciones |

La entrega directa es síncrona: la llamada de publicación espera al dispatcher, incluidas las demoras de reintento configuradas. No interpreta `Retry-After` ni programa un intento posterior en segundo plano.

En el helper, el circuito se abre tras tres **entregas** fallidas consecutivas a la misma URL, no tras tres intentos individuales. El siguiente intento de comprobación será posible después del intervalo de recuperación configurado. El estado del circuito reside en el objeto dispatcher; no se comparte entre workers.

El listener comunica un fallo definitivo de envío mediante su `failureObserver` opcional. La sesión confirmada no se deshace. Una llamada directa al dispatcher puede lanzar `WebhookRetryExceededException` o `WebhookCircuitOpenException`; gestiona ese resultado de forma independiente de la sesión.

## Encolar en lugar de esperar

Ejecuta el mismo emisor contra un directorio de receptor nuevo, cambiando su modo:

```bash
php webhook-send.php en queued 3
```

`AsyncWebhookDispatcher` llama al método `enqueue()` de la cola proporcionada. El ejemplo imprime un mensaje encolado en el nodo 20 y después envía explícitamente ese elemento mediante el dispatcher HTTP. Ese segundo paso es código de aplicación, no un worker del motor.

La cola incluida `InMemoryWebhookQueue` solo dura mientras exista su objeto. Leer `items()` no elimina ni confirma los elementos. El almacenamiento persistente, el ciclo de vida de los workers, las confirmaciones y la recuperación de mensajes pendientes son responsabilidad de tu aplicación.

## En el receptor

Verifica la firma antes de confiar en el cuerpo. Una firma válida no demuestra que una notificación sea nueva, que el emisor esté autorizado para todas las acciones de negocio ni que una petición anterior no haya llegado.

Un timeout puede ocurrir después del procesamiento. Registra `delivery_id` junto al resultado de negocio, idealmente en la misma transacción de aplicación, y devuelve el resultado registrado cuando se repita la entrega. Una cabecera `Idempotency-Key` no implementa por sí sola la eliminación de duplicados.

Publica solo después de confirmar el guardado si el sistema receptor debe observar progreso confirmado. La publicación aplazada no crea una transacción atómica entre sesión y mensaje ni un outbox persistente. Consulta [Reaccionar a eventos](reacting-to-events.md) y [Contratos y firmas de webhooks](https://docs.execkernel.org/es/reference/webhook-contracts-signatures/) para conocer el contrato transmitido.
