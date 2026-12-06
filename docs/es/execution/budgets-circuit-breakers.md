---
title: "Presupuestos de ejecución y circuit breakers"
description: "Entiende qué miden los límites de ejecución, configura las protecciones aplicables y responde a evaluaciones lentas o a un circuito de reglas personalizadas abierto."
---

Un presupuesto de ejecución limita el trabajo que ExecKernel acepta para una operación: tiempo transcurrido, tamaño del payload o cantidad de datos procesados. Si se supera un límite comprobado, tu aplicación recibe un error en lugar del resultado normal. Un circuit breaker aborda otro problema: después de varios fallos de un handler de `custom_rule`, impide temporalmente que se vuelva a llamar a ese handler.

Estas protecciones ayudan a distinguir una elección que no cumple una condición de negocio de una evaluación que no ha podido terminar de forma aceptable. Esa distinción importa al decidir si mostrar «esta opción no está disponible», informar de un problema técnico temporal o revisar el grafo y su integración.

## Qué miden los presupuestos de tiempo

ExecKernel utiliza un `StopwatchInterface` para medir milisegundos transcurridos. El `MonotonicStopwatch` predeterminado utiliza el reloj monotónico de PHP, por lo que la duración no depende de la fecha asignada a una sesión ni de un cambio en el reloj del sistema.

Es un mecanismo separado del `TimeProvider` utilizado para condiciones de calendario y timestamps de sesión. Como explica [Condiciones temporales y TimeDSL](https://docs.execkernel.org/es/execution/temporal-conditions/), ese proveedor determina qué instante se está evaluando. Fijarlo permite repetir decisiones temporales; no congela el cronómetro ni desactiva los límites de duración.

Configura los umbrales de aceptación temporales de cada runtime mediante `PerformanceBudget`. Los cuatro están desactivados por defecto; el cronómetro sigue midiendo duraciones reales. No son plazos de interrupción de código.

| Trabajo medido | Opción | Momento de la comprobación | Error al superarlo |
|---|---:|---|---|
| Cálculo de `start()`, `choose()`, `resume()` o `getPayload()`, incluida la construcción del payload y los hooks de salida | `operationMaxMs` | Después de completar el cálculo, antes de publicar los eventos de éxito de la operación | `NodeExecutionTimeExceededException`, `EK-PERF-001`; `scope` identifica `start`, `choose`, `resume` o `preview`. |
| Navegación dentro de una elección | `navigationMaxMs`, `operationMaxMs` | Después de calcular el siguiente estado | Se comprueba primero el límite de operación y después el de navegación: `NodeExecutionTimeExceededException` o `NavigationTimeExceededException`. Ambas utilizan `EK-PERF-001`. |
| Una condición evaluada | `ruleMaxMs` | Después de que su regla devuelva un resultado o lance una excepción | `RuleEvaluationTimeoutException`, `EK-RULE-004`. |
| Una condición `custom_rule` | `customRuleMaxMs` | En la misma comprobación de condición, después del límite general | `UserRuleTooSlowException`, `EK-PERF-002`. Si se superan ambos límites de regla configurados, prevalece el general. |
| Una operación de almacenamiento envuelta por `TimeoutAwareSessionStore` | `maxDurationMs` (20 ms por defecto) | Antes de llamar al almacén y después de su retorno, con las reglas de confirmación explicadas más abajo | `SessionPersistenceTimeoutException`, `EK-PERSIST-003`, si la operación comprobada todavía no ha confirmado una modificación. |

Estos ámbitos se solapan: una elección incluye la navegación, la navegación evalúa condiciones y el motor prepara después el payload final. Una comprobación interna puede rechazar el trabajo antes de que se alcance una comprobación exterior. Superar la comprobación de una condición no garantiza, por tanto, que la elección completa entre en su presupuesto.

Un hook de salida ejecuta código registrado de la aplicación mientras se prepara el payload que se va a devolver. Su trabajo se incluye porque tu aplicación espera ese resultado final.

Un valor exactamente igual al límite se acepta: el rechazo utiliza `>`. El cronómetro de una condición incluye el trabajo del evaluador alrededor de la regla y la llamada al sandbox; no mide únicamente las instrucciones PHP del handler. La consulta de disponibilidad aplaza la ejecución de `custom_rule`, de modo que no ejecuta ese handler sólo para medir su coste.

Son comprobaciones en puntos de la ejecución. Si un código PHP se queda bloqueado dentro de una llamada, el motor no puede realizar la comprobación posterior hasta que esa llamada devuelva un resultado o lance una excepción. Detectar un exceso no implica una interrupción inmediata al alcanzar el umbral. Los timeouts de procesos y el aislamiento del sandbox son controles separados; consulta [Sandbox de reglas y límites de aislamiento](https://docs.execkernel.org/es/production/rule-sandboxing/).

## Utiliza los puntos de configuración reales

La factoría activa la medición monotónica por defecto. Configura un presupuesto apropiado para tu aplicación; estas cifras son ilustrativas, no límites universales recomendados:

```php
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    performanceBudget: new PerformanceBudget(
        customRuleMaxMs: 250,
        ruleMaxMs: 300,
        navigationMaxMs: 500,
        operationMaxMs: 1000,
    ),
);
```

La factoría comparte ese cronómetro con el motor, el navegador, el evaluador de condiciones y el constructor de payloads. No necesitas añadir un monitor de rendimiento para activar estas comprobaciones. Un monitor observa la actividad; las comprobaciones de presupuesto son las que rechazan los excesos.

Cada valor debe ser un número positivo y finito de milisegundos o `null` (sin umbral para ese ámbito). Incluye el arranque y la comunicación del sandbox en el presupuesto de regla, y las múltiples evaluaciones en los de navegación y operación. La factoría comparte el mismo presupuesto inmutable entre las capas del runtime; si las construyes manualmente, pasa el mismo presupuesto a cada una. Los límites estructurales no cambian. Conserva el cronómetro monotónico para mantener las mediciones; no necesitas `NullStopwatch` para desactivar un umbral.

La protección de persistencia se aplica por separado al almacén que utiliza tu aplicación. Si ya tienes un `$sessionStore` que implementa `SessionStoreInterface`, envuélvelo y utiliza el wrapper en las operaciones posteriores:

```php
use ExecKernel\SessionStore\TimeoutAwareSessionStore;

$protectedStore = new TimeoutAwareSessionStore($sessionStore);
```

El wrapper utiliza `maxDurationMs: 20.0` por defecto; admite una duración positiva y finita o `null` para desactivar su umbral. El valor predeterminado de `statelessOnFailure` es `false`. Por ello, una lectura lenta o un guardado sin confirmar pueden lanzar `EK-PERSIST-003`. Un guardado que el almacén interno ya haya confirmado como persistido sigue siendo un guardado confirmado aunque la comprobación posterior llegue tarde; una eliminación confirmada también permanece completada. El wrapper registra la duración, pero no puede deshacer la escritura.

Si activas expresamente `statelessOnFailure: true`, determinados fallos de guardado pueden devolver un `SessionPersistenceResult` no persistido que contiene el estado candidato. Tu aplicación debe comprobar ese resultado: recibir un estado no demuestra que se haya almacenado. Los conflictos lógicos y las excepciones de timeout internas no se convierten silenciosamente en esta alternativa. [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/) explica cómo recuperar una interacción coherente cuando la persistencia es incierta.

## Interpreta un error real de presupuesto

Aquí utilizamos el mecanismo `custom_rule` descrito en [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/): una condición del grafo identifica un handler registrado y el evaluador pide su decisión al driver de sandbox configurado cuando la aplicación intenta la elección.

Para aislar la comparación, el ejemplo [budget-rule-probe.php](https://docs.execkernel.org/examples/execution/budget-rule-probe.php) registra un handler llamado `check`, proporciona un doble de prueba del sandbox que devuelve `true` e inyecta un cronómetro controlado. El doble de prueba avanza ese cronómetro la duración elegida al recibir una llamada. No ejecuta el código del handler ni espera tiempo real. La duración es así un dato explícito de la prueba, no el resultado de un benchmark. El archivo completo espera encontrar el autoloader de Composer de tu proyecto en `vendor/autoload.php`, a su lado.

La conexión esencial es:

```php
$engine = (new ExecKernelFactory())->build(
    customRules: ['check' => 'return true;'],
    sandboxDriver: $sandbox,
    stopwatch: $stopwatch,
    performanceBudget: new PerformanceBudget(customRuleMaxMs: 2.0),
);
```

En este fragmento, `$sandbox` y `$stopwatch` son los dos dobles de prueba definidos en el ejemplo completo. El grafo tiene una elección, la arista `1`, con una `custom_rule` cuyo handler es `check`. La decisión del sandbox es la misma en ambas ejecuciones:

| Duración inyectada de la condición | Resultado de elegir la arista `1` |
|---:|---|
| 1,5 ms | La elección llega al nodo terminal `2`. |
| 2,5 ms | El motor lanza `UserRuleTooSlowException`; el estado original de quien hizo la llamada sigue en el nodo `1`. |

En la ejecución de 2,5 ms, serializar la clase, el `ekCode` y el `context` de la excepción produce:

```json
{
  "class": "ExecKernel\\Exception\\UserRuleTooSlowException",
  "ek_code": "EK-PERF-002",
  "context": {
    "duration_ms": 2.5,
    "max_ms": 2,
    "rule": "custom_rule",
    "handler": "check",
    "edge_id": 1
  }
}
```

El handler ha devuelto una decisión afirmativa, pero el resultado ha superado la duración aceptada. Tu aplicación debe tratarlo como un fallo técnico, mantener coherente la interacción actual y revisar el handler o su entorno de ejecución. Mostrar el mensaje normal de «condición incumplida» ocultaría el problema real.

La instantánea original de la sesión permanece sin cambios en este ejemplo. Eso no revierte efectos externos realizados por código de la aplicación o por una dependencia. Antes de repetir una operación cuyo resultado externo sea incierto, recupera el estado pertinente como explica la guía de recuperación.

## Configura y entiende el circuito de reglas personalizadas

Un `RuleCircuitBreaker` guarda el estado de fallos por clave de handler, como `custom_rule:check`. El evaluador predeterminado crea uno con `failureThreshold: 3` y `windowMs: 60_000`.

Cuenta las excepciones que se producen durante la evaluación del handler y los excesos del presupuesto de la condición. Un resultado normal `false` es una decisión de negocio evaluada correctamente: limpia los fallos acumulados, igual que un `true` normal. Los parámetros inválidos o un handler desconocido detectados en la comprobación previa del contrato no cuentan como fallos de un intento del handler. Las reglas incorporadas y los tipos externos registrados mediante el registro de reglas quedan fuera de este circuito de `custom_rule`.

Para establecer otra política de circuito, construye el evaluador con un `RuleCircuitBreaker`. La factoría no expone un argumento de configuración del circuito. En el siguiente montaje, `$registeredHandlers` es tu mapa existente de nombres de handler a código, y `$sandboxDriver` es tu driver configurado:

```php
use ExecKernel\Domain\Engine\{
    ConditionEvaluator, CycleBreaker, ExecKernel,
    FlowEventsDispatcher, Navigator, PayloadBuilder
};
use ExecKernel\Domain\Engine\Rules\{
    RuleCircuitBreaker, RuleCircuitBreakerConfig
};
use ExecKernel\Infrastructure\Time\SystemTimeProvider;

$dispatcher = new FlowEventsDispatcher();
$clock = new SystemTimeProvider();
$circuit = new RuleCircuitBreaker(
    new RuleCircuitBreakerConfig(
        failureThreshold: 2,
        windowMs: 2_000,
    ),
);
$evaluator = new ConditionEvaluator(
    customRules: $registeredHandlers,
    dispatcher: $dispatcher,
    timeProvider: $clock,
    sessionTtlSeconds: null,
    ruleCircuitBreaker: $circuit,
    sandboxDriver: $sandboxDriver,
);
$navigator = new Navigator(
    $evaluator,
    new CycleBreaker($dispatcher),
    $dispatcher,
);
$engine = new ExecKernel(
    $navigator,
    new PayloadBuilder(),
    $dispatcher,
    timeProvider: $clock,
);
```

El montaje conserva `sessionTtlSeconds: null`, igual que la factoría predeterminada: configurar el circuito no introduce una caducidad de sesión adicional. Si tu integración utiliza una política de expiración, transmite esa política al construir el evaluador.

En este caso, dos fallos contabilizados dentro de la ventana de dos segundos, sin una evaluación correcta entre ellos, abren el circuito. `windowMs` también determina cuánto tiempo permanece abierto antes de permitir que una nueva evaluación real pruebe el handler. Estos valores breves ilustran el mecanismo; elige una política a partir del comportamiento de fallo y recuperación que observes en tu aplicación.

| Etapa para ese handler | Qué sucede |
|---|---|
| Cerrado | Permite llamadas. Acumula fallos dentro de la ventana; una evaluación correcta los limpia. |
| Abierto, sin haber transcurrido la ventana | Un intento de evaluación lanza `RuleCircuitOpenException` con `EK-RULE-006` antes de llamar al sandbox. Una consulta de disponibilidad muestra la opción bloqueada. |
| Abierto, una vez transcurrida la ventana | Una consulta puede mostrar la condición personalizada como pendiente, pero deja el circuito sin cambios. La siguiente evaluación real lo pasa a semiabierto y prueba el handler. |
| Termina el intento semiabierto | Un resultado normal, incluido `false`, cierra el circuito. Un fallo contabilizado lo reabre e inicia otra ventana de espera. |

El circuito utiliza el timestamp de evaluación de la operación para calcular su ventana. Esos timestamps están expresados en segundos Unix y se convierten a milisegundos para la comparación; son independientes de las mediciones de duración monotónicas anteriores. La siguiente evaluación activa la recuperación cuando la ventana ya ha transcurrido. No hay un temporizador en segundo plano que ejecute una llamada de recuperación.

El estado del circuito reside en el objeto `RuleCircuitBreaker`. Las sesiones, aristas y grafos que comparten ese objeto también comparten el circuito del mismo nombre de handler. Un breaker recién construido comienza sin estado previo; esta implementación no distribuye su estado entre workers PHP ni lo persiste dentro de la sesión.

Con el circuito abierto, repetir elecciones de inmediato no aporta otro intento útil: no se llama al handler. Tu aplicación puede explicar que la evaluación no está disponible temporalmente, actualizar la disponibilidad más tarde y permitir el siguiente intento legítimo cuando corresponda. Conserva la distinción entre «evaluación pendiente» y «elección aceptada»: el intento de recuperación todavía puede devolver `false` o fallar.

## Distingue los límites de datos de los límites de duración

Algunas protecciones rechazan una cantidad excesiva de datos con independencia de lo rápido que pudieran procesarse:

| Datos | Límite y comprobación | Qué adaptar en tu aplicación |
|---|---|---|
| Condiciones de una arista | Un máximo de 32; se comprueba al construir el grafo | Simplifica la decisión o divide el proceso en pasos con sentido. |
| Contexto | Un máximo de 128 entradas de primer nivel; se comprueba al construir o combinar un `Context` | Conserva en el contexto los valores necesarios para navegar. |
| Arrays anidados del contexto | Desactivados de forma predeterminada; si se permiten, `ContextValidationPolicy` controla `maxDepth`, cuyo valor predeterminado es 4 | Elige una política explícita que corresponda a los datos que aceptas. |
| Payload de nodo normal / terminal | Un máximo de 65.536 / 131.072 bytes de JSON con `JSON_UNESCAPED_UNICODE`; se comprueba el payload final, incluidos hooks y depuración | Reduce el contenido devuelto o sirve los recursos grandes mediante enlaces de tu aplicación. |
| Historial con `HistoryOverflowPolicy::REJECT` | Un máximo de 256 entradas en cada lista de nodos/aristas | Decide cuánto puede continuar una sesión. La política predeterminada `PRESERVE` conserva historial más allá de esa cifra. |

La [guía de actualización de contexto](https://docs.execkernel.org/es/execution/context-updates/) explica cómo se comprueban los valores candidatos combinados antes de una elección. Por ejemplo, dos contextos válidos por separado pueden superar el límite de entradas al unirse. Los errores de payload y de cantidad de entradas del contexto utilizan `EK-PERF-003`; consulta la clase y el contexto de la excepción, en lugar de tratar ese código aislado como un diagnóstico.

Elige las protecciones según lo que tu aplicación necesite limitar: tiempo de cálculo, frecuencia de fallos de un handler, volumen de datos o duración de una sesión. La [referencia de configuración y límites](https://docs.execkernel.org/es/reference/configuration-defaults-limits/) reúne los contratos exactos, mientras que [Rendimiento y benchmarking](https://docs.execkernel.org/es/production/performance-benchmarking/) explica cómo medir tu carga real.
