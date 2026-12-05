---
title: "Trazas y telemetría de errores"
description: "Relaciona errores con operaciones y contextos de traza, configura destinos y distingue los datos observados del runtime de los tiempos del span de exportación."
---

Una traza conecta observaciones técnicas que pertenecen a una misma operación. Esa relación permite partir de un error y localizar el grafo, la arista seleccionada y la actividad que lo explican. La telemetría de errores añade un registro normalizado del fallo para que tu aplicación pueda enviarlo a un servicio de logs, un sistema de trazas, un destino webhook o un puente de eventos.

ExecKernel proporciona campos de correlación y adaptadores para esos destinos. Tu aplicación aporta la instrumentación de trazado distribuido y la configuración del exportador que rodean al motor. Empieza por decidir qué identificadores necesitas conectar: una sesión, una operación del runtime y una petición HTTP están relacionadas, pero no son la misma identidad.

## Distinguir las identidades de correlación

| Campo | Qué identifica | Cómo utilizarlo |
| --- | --- | --- |
| `session_id` | La sesión de runtime de la aplicación. | Seguir varias operaciones sobre el mismo progreso guardado. |
| `operation_id` | Una operación del motor, como un inicio o una elección. | Relacionar sus logs, registros de auditoría, observaciones de traza y errores. |
| `observation_id`, `observation_sequence` | Una observación y su orden dentro de esa operación. | Distinguir registros relacionados sin fundirlos en un único evento. |
| `trace_id`, `span_id` en la telemetría del core | Identificadores W3C de traza y span válidos capturados. | Conectar observaciones del runtime con un contexto padre activo aportado por la instrumentación. |
| `X-Trace-Id` de la API | Un identificador de correlación de petición HTTP. | Localizar la respuesta y el log HTTP; el formato aceptado es más amplio que el de un trace ID W3C. |

El runtime captura el contexto de traza activo al comenzar una operación y conserva esa identidad en sus observaciones. Si difiere los eventos de resultado hasta después del guardado, mantienen el padre capturado aunque haya otro span activo al publicar el lote. Sin un padre válido, las observaciones del core conservan la identidad de operación; el motor no fabrica un identificador de traza distribuida a partir del de sesión u operación.

La identidad de traza del core utiliza cadenas hexadecimales en minúsculas de 32 caracteres, distintas de cero, para las trazas; los spans usan 16. Los identificadores inválidos o los de spans sin traza se eliminan. Por tanto, una cadena de correlación HTTP válida como `request-42` no se convierte automáticamente en un padre de OpenTelemetry.

## Recoger un error que permita investigar

`ErrorTelemetryEmitterInterface::emit(array $event)` es el contrato de entrega de errores. `PsrLoggerErrorTelemetryEmitter` proyecta el error saneado hacia un `LoggerAdapterInterface`; utiliza `Psr3LoggerAdapter` cuando tu aplicación ya disponga de un logger PSR-3.

El ejemplo completo conserva los diagnósticos habituales y los registros normalizados de error en dos objetos `ArrayExecKernelLogger` separados, para que ambos se puedan consultar en el informe:

```php
    $diagnostics = new ArrayExecKernelLogger();
    $errors = new ArrayExecKernelLogger();
    $limiter = new RateLimitedErrorTelemetryEmitter(
        new PsrLoggerErrorTelemetryEmitter($errors),
        windowSeconds: 5, maxPerSession: 50,
    );
    $engine = (new ExecKernelFactory())->build(
        logger: $diagnostics, errorTelemetryEmitter: $limiter,
    );
```

`logger` recibe los mensajes habituales del runtime. `errorTelemetryEmitter` recibe la proyección del error, con su código, severidad normalizada y campos de correlación. Distinguir esas funciones evita contar dos representaciones de una incidencia como si fueran dos operaciones fallidas.

Vamos a retomar el grafo de elección de aprendizaje de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). El nodo `10` ofrece la guía mediante la arista `101` y la práctica mediante la `102`; la práctica requiere `practiceEnabled: true`. El ejemplo inicia una sesión con la práctica desactivada y envía la arista `102` con el identificador de operación `practice-rejected`.

La elección lanza una `ForbiddenEdgeException` con código `EK-SEC-NAV-002`. Estos campos seleccionados proceden del registro normalizado de error generado durante la misma operación:

```json
{
  "level": "error",
  "message": "[EK-RULE-003] ExecKernel error",
  "context": {
    "error_code": "EK-RULE-003",
    "severity": "BLOCKER",
    "session_id": "learning-error-session",
    "graph_code": "learning-path",
    "operation_id": "practice-rejected",
    "event_phase": "diagnostic",
    "edge_id": 102,
    "timestamp": 1700000005
  }
}
```

La observación de la regla utiliza `EK-RULE-003`; la excepción de navegación describe la elección rechazada mediante `EK-SEC-NAV-002`. Para investigar, busca el log de diagnóstico “Condition blocked edge” con `operation_id=practice-rejected` y después comprueba la arista `102` y su condición `context_value`. El estado de entrada permanece en el nodo `10`; no hay una transición completada hacia la práctica que sea necesario recuperar.

Este ejemplo no tiene un padre de traza distribuida activo, por lo que sus registros omiten correctamente `trace_id` y `span_id`. La correlación por operación basta para explicar este rechazo local. Cuando la aplicación aporta un padre OpenTelemetry activo, esos campos pueden conectar los mismos registros con la petición o el trabajo que los rodea.

## Seleccionar datos seguros y controlar el volumen

`ErrorTelemetryEventBuilder` y `ErrorTelemetrySanitizer` conservan campos operativos seleccionados y normalizan el mensaje a `ExecKernel error`. No reenvían mensajes de excepción arbitrarios, contexto de negocio anidado, objetos ni credenciales. Mantienen identificadores conocidos y determinados campos de nodo, arista, regla y tiempo para el diagnóstico.

Por ejemplo, el programa descargable construye un error de aplicación que contiene un mensaje privado, una contraseña y el correo de un cliente. La proyección resultante es:

```json
{
  "node_id": 10,
  "edge_id": 102,
  "session_id": "learning-error-session",
  "error_code": "EK-SEC-NAV-002",
  "severity": "RULE_FAILURE",
  "event_type": "execkernel.error",
  "message": "ExecKernel error",
  "timestamp": 1700000005,
  "context": {
    "node_id": 10,
    "edge_id": 102
  }
}
```

Es una selección de campos permitidos, no una anonimización general. Un identificador conservado de sesión o grafo puede seguir siendo sensible para tu aplicación. Decide el acceso, la conservación y cualquier seudonimización adicional en el destino, y no presupongas que los mensajes enviados directamente a un logger genérico pasan por este saneado.

`RateLimitedErrorTelemetryEmitter` controla el volumen local de entrega. La factoría envuelve automáticamente el emisor proporcionado y conserva un limitador configurado explícitamente como el anterior. Sus valores predeterminados son una ventana de cinco segundos de tiempo de entrega, un máximo de cincuenta emisiones por grupo de grafo/revisión/sesión y una severidad mínima de `RULE_FAILURE`. Durante esa ventana, se suprimen las repeticiones de la misma combinación de código, severidad, nodo y arista dentro del grupo.

El limitador utiliza su reloj de entrega en lugar de la marca temporal del evento: un evento antiguo o simulado no abre por ello otra ventana de cuota. `statistics()` informa de intentos de entrega, supresiones y fallos. Esos contadores y límites pertenecen a esta instancia del limitador; no forman una cuota global del despliegue. `debug: true` omite los filtros de severidad y cuota, pero sigue saneando los registros; úsalo sólo cuando quieras ese volumen. Es una opción independiente del nivel de detalle de las trazas.

## Conectar un tracer de OpenTelemetry

`OpenTelemetryTraceAdapter` exporta observaciones de traza permitidas mediante un `TracerInterface`. `OpenTelemetryErrorEmitter` crea un span `execkernel.error` para la telemetría normalizada de errores. Tu aplicación debe aportar un tracer que registre spans y tenga configurados SDK, procesador y exportador; obtener un objeto tracer no establece por sí solo un destino de exportación funcional.

La función de integración complementaria recibe ese tracer y deja la elección de plataforma a tu aplicación:

```php
function tracingOpenTelemetryEngine(TracerInterface $tracer, ?callable $onFailure = null): ExecKernel
{
    $trace = new OpenTelemetryTraceAdapter(
        $tracer, level: TraceLevel::DETAILED, failureObserver: $onFailure,
    );
    $errors = new RateLimitedErrorTelemetryEmitter(
        new OpenTelemetryErrorEmitter($tracer, failureObserver: $onFailure),
        windowSeconds: 5, maxPerSession: 50, failureObserver: $onFailure,
    );
    return (new ExecKernelFactory())->build(
        traceEmitter: $trace, errorTelemetryEmitter: $errors,
    );
}
```

`TraceLevel::DETAILED` añade observaciones como la evaluación de aristas y los resultados de condiciones a los eventos operativos básicos. `BASIC` es el valor predeterminado; en este adaptador, `DEBUG` permite el mismo conjunto de eventos que `DETAILED`. Ninguno de esos niveles omite la selección de campos operativos.

Activa el span de petición o trabajo de tu aplicación antes de llamar al motor. Si llega un padre por HTTP o por una cola, la instrumentación de la aplicación debe extraerlo y activarlo. El adaptador reconstruye el padre de exportación a partir del contexto capturado en cada registro; no adopta el span que casualmente esté activo más tarde, ni transporta baggage o tracestate en esa reconstrucción.

### Interpretar correctamente el tiempo de los spans

Estos adaptadores crean un span cuando **entregan una observación** y lo terminan después de añadir sus atributos y evento. El inicio y el final utilizan el reloj del SDK de OpenTelemetry en el momento de la exportación. Por tanto, la duración del span describe esa actividad breve de exportación, aunque la observación se refiera a una operación anterior del runtime.

![El motor observa primero una operación; un lote correcto puede esperar al guardado confirmado y, más tarde, el adaptador crea y termina un span de exportación. Las marcas observadas y las duraciones medidas del runtime permanecen en atributos; el span de exportación no abarca el trabajo anterior.](../../assets/production/cards-08/tracing-export-time-es.svg)

Interpreta la representación exportada según el origen de cada valor:

| Valor exportado | Qué permite conocer |
| --- | --- |
| Traza y span padre | A qué contexto de traza capturado en la aplicación pertenece la observación. |
| `ek.operation.id`, `ek.graph.code`, `ek.event.phase` | Qué operación, grafo y fase de observación del runtime la produjeron. |
| `ek.timestamp`, `ek.observed_at`, cuando existen | El tiempo de observación registrado, incluidas marcas proporcionadas explícitamente o simuladas. |
| `ek.transition.latency_ms` o `ek.payload.duration_ms`, cuando existen | Una duración medida y aportada por la operación correspondiente del runtime. |
| Inicio y final del span de exportación | Cuándo creó y terminó el adaptador ese span en el SDK. No permiten reconstruir la duración de la operación anterior. |

Para medir la duración completa de una petición, instrumenta un span real de aplicación que la abarque. Para los tiempos agregados del runtime, utiliza las medidas explicadas en [Métricas y monitorización operativa](https://docs.execkernel.org/es/production/metrics-monitoring/). Una fila del visor de trazas aporta correlación, pero su anchura visual no mide automáticamente un trabajo histórico del runtime.

## Elegir el destino y observar fallos de entrega

| Emisor | Destino que aporta tu aplicación | Comportamiento que debes considerar |
| --- | --- | --- |
| `PsrLoggerErrorTelemetryEmitter` | Adaptador de logger, opcionalmente sobre un logger PSR-3. | Los errores saneados se convierten en registros estructurados con niveles derivados de la severidad. |
| `OpenTelemetryErrorEmitter` | `TracerInterface` configurado. | Crea el span de exportación explicado antes; la política de exportación del SDK sigue en tu aplicación. |
| `WebhookErrorEmitter` | Endpoint HTTP(S), headers y transporte opcional. | Envía JSON saneado; el transporte predeterminado tiene un timeout configurable, de dos segundos por defecto, y no sigue redirecciones. |
| `SDKEventBridgeEmitter` | `EventBridgeInterface`. | Publica un evento `ENGINE_ERROR` en ese puente. |

Los emisores incluidos capturan los fallos de entrega para que no sustituyan el resultado original del runtime. Su `failureObserver` opcional informa de canal, fase y clase de excepción, sin copiar el mensaje privado de la excepción. El informe de fallo del propio limitador tiene sus campos mínimos de canal y excepción. Evita un recorrido recursivo que intente enviar otra vez la misma telemetría que está fallando.

Aislar fallos no garantiza la entrega ni elimina el coste de un transporte síncrono. Configura límites de tiempo y un mecanismo de entrega de tu aplicación cuando la telemetría deba sobrevivir a una caída del exportador. No repitas una elección del motor ya confirmada porque no se haya podido enviar su telemetría.

## Relacionar una incidencia de la API con su petición

El campo de correlación HTTP explicado en [Errores de cliente y diagnóstico de transporte](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) identifica una petición de la API. `TraceIdMiddleware` reutiliza un único `X-Trace-Id` entrante válido u obtiene/genera un identificador cuando es necesario. Lo devuelve en el header de respuesta y, para respuestas JSON de tipo objeto, en `trace_id` de primer nivel si hay éxito o en `error.details.trace_id` si hay un error.

La API acepta entre 1 y 128 caracteres de letras, dígitos, guion bajo, punto, dos puntos y guion en ese header. Es un contrato de correlación HTTP, no de propagación de contexto W3C. Úsalo para encontrar el registro compacto del log HTTP; aporta instrumentación en la aplicación si también necesitas un padre distribuido alrededor de la operación del motor.

## Ejemplos completos

[tracing-error-telemetry.php](https://docs.execkernel.org/examples/production/tracing-error-telemetry.php) contiene el rechazo local completo, sus registros relacionados y la proyección de saneado, con el [grafo learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json). Se puede ejecutar opcionalmente así:

```sh
php tracing-error-telemetry.php learning-path.json
```

[tracing-opentelemetry.php](https://docs.execkernel.org/examples/production/tracing-opentelemetry.php) contiene `tracingOpenTelemetryEngine()` para utilizarla con el tracer configurado de tu aplicación. Es una función de integración, no un instalador de exportadores.
