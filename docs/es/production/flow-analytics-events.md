---
title: "Flow Analytics Events · FAE"
description: "Proyecta actividad confirmada en Flow Analytics Events y cuenta pasos completados en un receptor de analítica de tu aplicación."
---

Un Flow Analytics Event, o **FAE**, es un registro JSON de actividad que tu aplicación envía a un receptor de analítica. Sirve para responder preguntas de producto, como qué pasos se seleccionaron o cuántas sesiones registradas llegaron al final. El contrato da al emisor y al receptor una estructura común; tu aplicación decide qué acción real representa cada registro y cuándo está confirmada.

`FlowAnalyticsEvent` es el objeto de datos PHP de ese contrato. `AnalyticsEmitterInterface` es la pequeña interfaz de entrega que implementa tu aplicación. Construir el objeto no lo emite: el motor no produce FAE automáticamente y el objeto no confirma un guardado, anonimiza datos ni garantiza la entrega.

## Decidir qué significa el evento

Elige el tipo de evento según una acción que tu aplicación sepa que ha ocurrido. Que una opción del grafo esté disponible en un payload no significa que la interfaz la haya mostrado, e intentar una elección no equivale a aceptar y guardar su transición.

| `eventType` | Significado que puede registrar tu aplicación | `edgeId` |
| --- | --- | --- |
| `flow_start` | Un inicio confirmado del flujo. | `null` u omitido en JSON. |
| `node_view` | Un nodo que tu aplicación considera presentado a la persona que la utiliza. | `null` u omitido. |
| `edge_visible` | Una opción que tu aplicación considera mostrada. | Entero obligatorio. |
| `edge_selected` | Una arista seleccionada cuya transición resultante está confirmada según la política de tu aplicación. | Entero obligatorio. |
| `flow_end` | Un final confirmado del flujo. | `null` u omitido. |
| `flow_abandon` | Una decisión de abandono tomada mediante una política explícita de la aplicación, con el último nodo conocido. | `null` u omitido. |

El contrato admite los seis nombres, pero no implementa esas políticas de aplicación. Si emites `flow_abandon`, define qué evidencia y qué ventana temporal lo establecen. El silencio, la ausencia de un evento terminal o una expiración de sesión observada no bastan para reconstruir lo que hizo una persona.

Los demás campos identifican esa actividad:

| Campo | Contrato y propósito |
| --- | --- |
| `sessionId` | Cadena no vacía que identifica la sesión de analítica. Aporta el seudónimo o identificador permitido por tu política de analítica. |
| `flowId` | Entero obligatorio procedente de la identidad numérica del grafo, representada como `flow_id` en los eventos del runtime. |
| `nodeId` | Entero obligatorio para todos los tipos. En la proyección de transición de esta página, es el nodo del que sale la arista seleccionada. |
| `timestamp` | Tiempo de observación RFC 3339. El objeto PHP acepta `DateTimeImmutable` y conserva las fracciones de segundo representables. |
| `context` | Objeto JSON opcional en el esquema, con datos de aplicación seleccionados expresamente. El ejemplo lo deja vacío. |
| `metadata` | Objeto JSON opcional; `graphCode` y `label`, cuando se incluyen, deben ser cadenas. Se permiten otros metadatos de aplicación. |

El constructor PHP recibe todos sus argumentos, incluidos `edgeId`, `context` y `metadata`; `toArray()` los incluye y serializa los dos mapas como objetos JSON incluso cuando están vacíos. Valida el tipo de evento, el requisito de arista y los datos JSON declarativos, y separa los datos de referencias mutables. Esas comprobaciones estructurales no pueden verificar que un identificador sea seudónimo ni que haya ocurrido una acción de negocio.

`graph_code` sigue siendo la identidad canónica del grafo en el runtime. FAE requiere además un `flowId` numérico: un grafo que sólo tenga código necesita una identidad de compatibilidad o una correspondencia explícita antes de emitir esta proyección. No conviertas un código arbitrario en número mediante un cast. Incluye el código del grafo en `metadata.graphCode` para poder interpretar el registro de analítica junto con su definición.

## Proyectar una transición confirmada

Un punto adecuado para construir el FAE de una transición es después de que tu aplicación sepa que se ha guardado el estado solicitado. Aquí aplicamos la separación entre cálculo y resultado explicado en [Eventos y listeners](https://docs.execkernel.org/es/extending/events-listeners/): calcular con eventos del runtime diferidos, confirmar la persistencia y entonces liberar los resultados y realizar la proyección de la aplicación.

Vamos a retomar el grafo de elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` ofrece la guía por la arista `101`, hacia el terminal `20`, y la práctica por la `102`, hacia el terminal `30` cuando `practiceEnabled` es verdadero. Para el `flowId` numérico de FAE, el ejemplo utiliza la [definición compatible con HTTP](https://docs.execkernel.org/examples/integration/http-learning-path.json) retomada en [API HTTP](https://docs.execkernel.org/es/integration/http-api/). Esta añade `graph_id: 7006` al grafo de aprendizaje.

El servicio descargable carga el estado guardado en `$before` y después realiza la elección:

```php
    $result = $engine->choose(
        $graph, $before, $edgeId, 'en', sessionId: $sessionId,
        timestamp: $timestamp, deferEvents: true, operationId: $operationId,
    );
    faeConfirm($sessions, $sessionId, $result);
```

`faeConfirm()` comprueba que el almacén haya devuelto `persisted: true` y el estado solicitado antes de publicar el lote del runtime. Un fallo de guardado descarta el lote y lanza una excepción. Una elección rechazada no llega a este helper ni a la construcción posterior del FAE.

Tras confirmar, la aplicación construye el registro de analítica y llama a su emisor:

```php
    $event = new FlowAnalyticsEvent(
        sessionId: $pseudonym,
        flowId: $graph->graphId,
        eventType: 'edge_selected',
        nodeId: $before->currentNodeId,
        edgeId: $edgeId,
        context: [],
        metadata: [
            'graphCode' => $graph->graphCode,
            'eventKey' => $operationId . ':edge-selected',
        ],
        timestamp: new DateTimeImmutable('@' . $result->state->updatedAt),
    );
    // The state is already saved. A delivery failure must not retry the choice.
    $emitter->emit($event);
```

La proyección utiliza el nodo de partida del estado guardado, la arista seleccionada, el identificador numérico del grafo y el tiempo de actualización del estado confirmado. No copia todo el contexto del runtime ni el identificador original de sesión. Tu aplicación aporta `$pseudonym`, porque conoce la asociación entre la sesión del runtime y la identidad permitida para analítica.

La receta añade también `metadata.eventKey`, derivada de la identidad de operación de la aplicación. Es una convención de la aplicación para reconocer entregas repetidas, no un campo obligatorio de FAE. Las etiquetas de operación legibles del ejemplo pertenecen a una ejecución. En tu aplicación, cada acción confirmada necesita una clave única entre sesiones y ejecuciones. En un sistema de entrega duradero, conserva esa clave con la acción confirmada para que un reintento envíe la misma identidad de evento.

## Leer el JSON resultante

Este es el primer evento de la salida registrada del ejemplo completo:

```json
{
  "sessionId": "5395eaf1431030ae6bce2f5a91f073a3",
  "flowId": 7006,
  "eventType": "edge_selected",
  "nodeId": 10,
  "edgeId": 101,
  "context": {},
  "metadata": {
    "graphCode": "learning-path",
    "eventKey": "a-guide-confirmed:edge-selected"
  },
  "timestamp": "2023-11-14T22:13:30+00:00"
}
```

`nodeId: 10` y `edgeId: 101` identifican la selección confirmada de la guía. El nodo terminal es el `20`, pero el `nodeId` de este registro describe expresamente dónde comenzaba la arista seleccionada. Una proyección separada de `flow_end` describiría el terminal. La marca temporal fija hace repetible la demostración; el seudónimo opaco de sesión se genera para esa ejecución.

El ejemplo realiza tres elecciones entre dos sesiones:

| Elección | Resultado del runtime | FAE que produce esta proyección |
| --- | --- | --- |
| Práctica en una sesión que la tiene desactivada | Rechazo con `EK-SEC-NAV-002`; el nodo guardado sigue siendo `10`. | Ninguno. |
| Guía en esa sesión | Guardado en el terminal `20`. | `edge_selected`, arista `101`. |
| Práctica en una sesión que la tiene activada | Guardado en el terminal `30`. | `edge_selected`, arista `102`. |

Esta distinción mantiene el significado de la analítica: el intento bloqueado sigue disponible para diagnóstico, mientras que este flujo de analítica cuenta selecciones confirmadas. Si también necesitas intentos, define otro flujo de eventos de aplicación; no etiquetes un intento sin confirmar como una selección completada.

## Contar pasos completados en la aplicación receptora

La aplicación receptora puede agrupar los eventos `edge_selected` validados por flujo y arista. En esta receta, exige además `metadata.eventKey` e ignora otra entrega de una clave ya vista:

```php
function faeCompletedSteps(array $deliveries): array
{
    $seen = [];
    $counts = [];
    foreach ($deliveries as $event) {
        if ($event['eventType'] !== 'edge_selected') {
            continue;
        }
        $eventKey = $event['metadata']['eventKey'] ?? null;
        if (!is_string($eventKey) || $eventKey === '') {
            throw new InvalidArgumentException('This consumer requires metadata.eventKey.');
        }
        $identity = $event['flowId'] . ':' . $eventKey;
        if (isset($seen[$identity])) {
            continue;
        }
        $seen[$identity] = true;
        $step = $event['flowId'] . ':' . $event['edgeId'];
        $counts[$step] = ($counts[$step] ?? 0) + 1;
    }
    ksort($counts);
    return $counts;
}
```

El ejemplo completo entrega a esta función los dos eventos emitidos y una repetición del evento de la guía. El resultado es:

| Clave de agregación | Selecciones confirmadas contadas |
| --- | --- |
| `7006:101` | `1` paso de guía |
| `7006:102` | `1` paso de práctica |

Tres entregas describen por tanto dos selecciones registradas. Este pequeño receptor conserva las claves vistas sólo en memoria. Un receptor de producción necesita deduplicación persistente si el evento puede llegar de nuevo tras un reinicio. Valida el sobre FAE y tus requisitos adicionales de metadatos en el punto de entrada, antes de entregar datos a esta función.

Estos contadores responden cuántas selecciones se han registrado bajo la política elegida. No establecen personas únicas, tiempo de lectura, todos los intentos ni un porcentaje de conversión sin registrar explícitamente su denominador. Que el grafo llegue a un terminal tampoco demuestra que después haya ocurrido una acción externa de negocio, como abrir un enlace.

## Responsabilizarse de privacidad y entrega por separado

La seudonimización forma parte de la proyección de la aplicación. Utiliza una correspondencia entre sesión e identidad de analítica con una duración y una política de acceso definidas; una cadena opaca no garantiza por sí sola el anonimato. El ejemplo completo genera un seudónimo aleatorio por sesión del runtime y conserva la correspondencia durante esa ejecución. Un servicio que gestione peticiones posteriores necesita recuperar por sus propios medios la identidad de analítica permitida.

Selecciona `context` y `metadata` expresamente. Una etiqueta, el código de un grafo o una clave de operación pueden revelar información de negocio aunque la sesión esté seudonimizada. Excluye credenciales, cuerpos completos de petición y datos personales ajenos al propósito del evento. El DTO acepta JSON declarativo; eso no convierte cualquier dato declarativo en información adecuada para tu destino de analítica.

El emisor también es responsabilidad de la aplicación. `FaeJsonLinesEmitter`, en el ejemplo, escribe en un stream local para que el receptor inspeccione JSON real. Si la entrega falla después del guardado, la transición continúa confirmada: reintenta la entrega mediante tu propio registro de entrega u outbox, no repitiendo la elección del motor. El ejemplo no proporciona una transacción atómica entre el almacén de sesiones y la salida de analítica.

## Ejemplo completo y datos

[fae-confirmed-activity.php](https://docs.execkernel.org/examples/production/fae-confirmed-activity.php) incluye el guardado confirmado, el emisor de aplicación, las dos sesiones y la función de agregación. Utiliza el [grafo de aprendizaje compatible con HTTP](https://docs.execkernel.org/examples/integration/http-learning-path.json):

```sh
php fae-confirmed-activity.php http-learning-path.json ./var/analytics-sessions
```

Los [eventos registrados](https://docs.execkernel.org/examples/production/fae-events.json) conservan la estructura real de objetos JSON. El [esquema FAE](https://docs.execkernel.org/examples/production/fae-event-schema.json) describe el sobre compartido; `metadata.eventKey` sigue siendo un requisito adicional de esta aplicación receptora concreta.
