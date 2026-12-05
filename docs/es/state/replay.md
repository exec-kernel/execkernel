---
title: "Replay determinista, comparativo y parcial"
description: "Reconstruye una ejecución registrada, compara sus elecciones con un grafo modificado y reproduce un tramo conservando su contexto e historial reales."
---

El replay ayuda a tu aplicación a investigar una sesión después de su ejecución. Puedes reconstruir lo que registra una traza o evaluar sus elecciones sobre un grafo de destino e inspeccionar dónde cambian los resultados. La evidencia procede de una secuencia de pasos registrada; la instantánea final de una sesión no contiene toda esa información.

Este tutorial reconstruye primero una traza pequeña, reduce después un límite del grafo para producir una divergencia y, por último, aísla el paso afectado. Retoma la solicitud de gastos presentada en [Exportación de estado y evidencia histórica](https://docs.execkernel.org/es/state/export-historical-evidence/): la arista `101` pasa del nodo de captura `10` al de revisión `20` con `amount: 180`. La siguiente elección proporciona `amount: 120` y recorre la arista `102` hasta el terminal `30` porque la condición original admite importes de hasta `150`. La aplicación capturó ambas transiciones, sus tiempos y el resultado de la condición de la arista elegida.

## Preparar la evidencia y el runtime de replay

La [traza completa](../../examples/state/evidence-trace.json) incluye el contexto inicial, los pasos ordenados y el estado final registrado. El [grafo histórico](../../examples/state/evidence-expense-graph.json) es la definición con la que se produjo. Conserva esa definición separada de cualquier sustitución propuesta: una comprobación histórica necesita la revisión original, mientras que una comparación necesita un destino elegido expresamente.

`ReplayScenario::fromTrace()` valida la traza completa y construye la petición para `ReplayEngine`. El modo determina qué le pide esa petición al motor.

| Modo | Trabajo que realiza | Significado del resultado |
| --- | --- | --- |
| `strict` | Aplica los cambios de contexto registrados y reconstruye el recorrido sin volver a ejecutar las condiciones. | Coherencia de la historia proporcionada; aportar su grafo histórico añade comprobaciones frente a esa definición. |
| `reeval` | Intenta las elecciones registradas sobre el grafo de destino, utilizando tiempos explícitos y las políticas del runtime de destino. | Una comparación con esas entradas o un resultado alternativo cuando algo cambia. |

En un proyecto PHP que ya utiliza ExecKernel, carga los dos artefactos:

```php
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$trace = json_decode(
    file_get_contents(__DIR__ . '/evidence-trace.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$loader = new JsonGraphLoader();
$historicalGraph = $loader->load(
    __DIR__ . '/evidence-expense-graph.json',
);
```

`ReplayEngine` recibe un `Navigator`, el componente que aplica las elecciones a un grafo. Este ejemplo construye un runtime pequeño con las reglas incorporadas e interpretación de fechas en UTC:

```php
use ExecKernel\Domain\Engine\ConditionEvaluator;
use ExecKernel\Domain\Engine\CycleBreaker;
use ExecKernel\Domain\Engine\DateTimeEvaluator;
use ExecKernel\Domain\Engine\FixedTimeProvider;
use ExecKernel\Domain\Engine\FlowEventsDispatcher;
use ExecKernel\Domain\Engine\Navigator;
use ExecKernel\Replay\ReplayEngine;
use ExecKernel\Replay\ReplayMode;
use ExecKernel\Replay\ReplayScenario;

$dispatcher = new FlowEventsDispatcher();
$evaluator = new ConditionEvaluator(
    [], $dispatcher, FixedTimeProvider::fromTimestamp(1700000000),
    dateTimeEvaluator: new DateTimeEvaluator('UTC'),
    sessionTtlSeconds: null,
);
$navigator = new Navigator(
    $evaluator, new CycleBreaker($dispatcher), $dispatcher,
);
$replay = new ReplayEngine($navigator, engineVersion: '0.2.0');
```

El dispatcher conecta esos componentes del runtime. El evaluador aporta las condiciones y el detector de ciclos comprueba las aristas recorridas. El reloj explícito y la zona horaria dejan clara su configuración temporal. Este ejemplo no tiene TTL de sesión; una comparación real debe utilizar las políticas de expiración y seguridad que quieras comparar. [Expiración de sesiones, historial y retención](https://docs.execkernel.org/es/state/expiration-history-retention/) explica su efecto sobre una sesión.

Para `reeval`, el motor crea su propio runtime aislado a partir de este navigator. Utiliza los timestamps de los pasos, instancias nuevas de las reglas incorporadas y destinos inertes para eventos y observaciones. No publica en los listeners del dispatcher activo, no entrega webhooks ni invoca las operaciones de negocio de tu aplicación. Solicitar `allowSideEffects: true` o `allowWebhooks: true` se rechaza. También se rechazan, antes de ejecutar la secuencia seleccionada, las condiciones `custom_rule` y los tipos de regla definidos por plugins.

## Reconstruir la ejecución registrada

Solicita `strict` y proporciona el grafo histórico:

```php
$strict = $replay->replay(ReplayScenario::fromTrace(
    $trace,
    ReplayMode::STRICT,
    historicalGraph: $historicalGraph,
));
```

El resultado contiene:

| Propiedad | Valor en este ejemplo |
| --- | --- |
| `finalNodeId` | `30` |
| `finalContext` | `['amount' => 120]` |
| `reconstructedHistory` | Nodos `[10, 20, 30]` y aristas `[101, 102]`. |
| `evidenceLevel` | `graph_consistency` |
| `terminalVerified` | `true` |
| `divergenceReport->hasDivergences()` | `false` |

El replay estricto comprueba la secuencia de pasos, los tiempos, la continuidad del recorrido y los resultados registrados. Con el grafo histórico también comprueba identidad y revisiones, orígenes y destinos de aristas, la secuencia de reglas registrada y el carácter terminal. Reconstruye el contexto aplicando los cambios registrados en orden.

**No** vuelve a evaluar `amount <= 150`. El resultado permitido forma parte de la evidencia que has proporcionado. Por tanto, una traza coherente no demuestra que la grabación fuera veraz ni que la misma elección se admitiría con las políticas actuales.

Puedes omitir `historicalGraph` cuando sólo dispongas de la traza. En ese caso, el resultado tiene `evidenceLevel: trace_consistency` y `terminalVerified: null`. Aunque la traza indique que su nodo final era terminal, el motor no puede comprobar esa propiedad frente a una definición que falta.

## Comparar un límite menor

Establece primero la comparación sin cambios:

```php
$unchanged = $replay->replay(ReplayScenario::fromTrace(
    $trace,
    ReplayMode::REEVALUATION,
    target: $historicalGraph,
    historicalGraph: $historicalGraph,
    engineVersion: '0.2.0',
    allowSideEffects: false,
    allowWebhooks: false,
));
```

Las dos elecciones se completan en el nodo `30` sin divergencias. El nivel de evidencia del resultado es `counterfactual` porque el runtime ha evaluado un escenario; no es un nuevo registro histórico. `historicalComparisonComplete` vale `true` para los pasos seleccionados y el estado final registrado.

Crea ahora una definición de destino separada. Mantén la topología, cambia su revisión a `1.1.0` y reduce el límite del importe a `100`:

```php
$targetDefinition = json_decode(
    file_get_contents(__DIR__ . '/evidence-expense-graph.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$targetDefinition['graph_version'] = '1.1.0';
$targetDefinition['conditions'][0]['params']['value'] = 100;
$targetGraph = $loader->load(
    json_encode($targetDefinition, JSON_THROW_ON_ERROR),
);

$changed = $replay->replay(ReplayScenario::fromTrace(
    $trace,
    ReplayMode::REEVALUATION,
    target: $targetGraph,
    historicalGraph: $historicalGraph,
    engineVersion: '0.2.0',
    allowSideEffects: false,
    allowWebhooks: false,
));
```

El grafo histórico valida la evidencia de origen. El grafo de destino aporta la definición que se va a evaluar. La versión de motor proporcionada para la comparación debe coincidir con la del motor de replay configurado; la traza de origen conserva por separado su propia versión registrada.

![La segunda elección registrada llega al nodo 30 con importe 120 bajo el límite 150. El destino con límite 100 la rechaza y conserva el nodo 20 y el importe anterior 180.](../../assets/state/cards-06/replay-divergence-es.svg)

La primera elección sigue permitida. En el paso `1`, el importe candidato `120` supera el nuevo límite. El resultado se detiene con estos valores:

| Propiedad | Destino modificado |
| --- | --- |
| `finalNodeId` | `20` |
| `finalContext` | `['amount' => 180]` |
| `attemptedStepCount` / `completedStepCount` | `2` / `1` |
| `stopReason` | `edge_blocked` |
| Primera divergencia | Paso `1`, tipo `edge_blocked`, arista `102`. |
| Divergencia adicional de la regla | `rule_outcome_mismatch`: el `true` registrado pasa a `false`. |
| `historicalComparisonComplete` | `false` |

El contexto permanece en `180` porque la transición fallida no confirmó la actualización propuesta a `120`. El informe sí identifica `120` como el valor que comprobó la condición rechazada. Tu aplicación puede mostrar la primera divergencia junto a esa entrada y al límite modificado, en lugar de tratar el nodo devuelto como si se hubiera completado todo el recorrido.

La comparación sigue las aristas elegidas en el registro. Compara las apariciones de sus reglas en orden y los detalles registrados, salvo la duración de ejecución medida. No explora todas las alternativas ni reevalúa los resultados registrados de aristas no seleccionadas. Una comparación completada y sin divergencias responde a una pregunta acotada a este recorrido, estas entradas, estos tiempos y estas políticas.

## Aislar el segundo paso sin inventar su estado inicial

Para centrarte en la elección afectada, selecciona `start: 1` y `end: 1` a partir de la traza **completa**. Ambos extremos son inclusivos y utilizan la numeración original de los pasos, que comienza en cero.

```php
$partialRequest = ReplayScenario::fromTrace(
    $trace,
    ReplayMode::REEVALUATION,
    target: $targetGraph,
    historicalGraph: $historicalGraph,
    start: 1,
    end: 1,
    engineVersion: '0.2.0',
    allowSideEffects: false,
    allowWebhooks: false,
);
$partial = $replay->replay($partialRequest);
```

`fromTrace()` reconstruye los pasos anteriores antes de preparar esta petición. El tramo comienza en el nodo `20` con `amount: 180` y un historial que contiene los nodos `[10, 20]` y la arista `101`. Conserva el instante de creación `1700000000` y el de la transición anterior, `1700000005`. El paso seleccionado proporciona después `amount: 120` en `1700000010`.

Ese prefijo importa para las condiciones que dependen de nodos visitados, aristas elegidas, edad de la sesión o tiempo desde la última transición. Iniciar una sesión nueva en el nodo `20` no representaría la misma situación. El destino seleccionado también debe admitir la estructura del prefijo proporcionado; un prefijo mal formado o incompatible se rechaza.

Esta comparación parcial intenta un paso, no completa ninguno e informa de la misma divergencia del paso `1` que la comparación completa. El origen se valida antes de seleccionar el tramo, de modo que una evidencia mal formada en un paso omitido también impide construir la petición. Utiliza los mismos parámetros de rango con `ReplayMode::STRICT` para reconstruir un tramo registrado en vez de reevaluarlo.

## Reconocer la evidencia que no permite este replay

Una `inspection_window` de `DebugReplayExporter` es una vista para leer la traza. Pasarla a `fromTrace()` se rechaza porque ya no contiene el prefijo completo. Conserva la traza íntegra y selecciona el rango mediante el constructor de escenarios.

Una instantánea de `StateExporter` también se rechaza como traza de debug. Contiene el contexto actual y el recorrido visitado, pero no aporta los cambios de contexto y los relojes de cada paso que hacen falta aquí. `ReplayScenario::fromStateExport()` permite utilizarla para un escenario con reloj fijo declarado expresamente: el origen necesita `time_snapshot.mode: fixed` y un `timestamp` absoluto. Ese resultado utiliza `scenario_only` como nivel de evidencia de origen y no permite establecer una coincidencia histórica. Tampoco puede comenzar en un paso intermedio arbitrario porque falta el contexto histórico del prefijo.

La falta de evidencia, los timestamps inválidos o las reglas de destino mal formadas son errores que hay que corregir. Se distinguen de un rechazo lógico esperado, como el límite menor de este ejemplo, que devuelve un informe de divergencias. Conserva esa distinción en la interfaz de diagnóstico de tu aplicación.

## Ejemplo completo

Coloca [replay-example.php](../../examples/state/replay-example.php), [evidence-trace.json](../../examples/state/evidence-trace.json) y [evidence-expense-graph.json](../../examples/state/evidence-expense-graph.json) en la raíz de tu proyecto PHP, junto a `vendor/`. El script carga `vendor/autoload.php` desde esa raíz.

`php replay-example.php` imprime el resultado estricto, las comparaciones sin cambios y con cambios, los datos iniciales de la petición parcial y el resultado parcial. Su función `report()` selecciona las propiedades del resultado y las convierte en un JSON legible. También crea la definición de destino por separado, de modo que la traza y el grafo histórico siguen disponibles para el siguiente diagnóstico.
