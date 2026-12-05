---
title: "Evaluación de reglas personalizadas"
description: "Utiliza una condición personalizada ya registrada, comprende su consulta pendiente y su evaluación real y distingue una decisión falsa de un fallo de ejecución."
---

Una **regla personalizada** permite que una arista dependa de una decisión expresada en código aportado por tu aplicación. Utilízala cuando las reglas existentes de contexto, historial y tiempo no expresen la comprobación que necesitas: por ejemplo, un cálculo que combina varios valores o una fórmula propia del negocio.

ExecKernel ofrece dos vías para introducir esas decisiones. La condición incorporada `custom_rule` identifica un **handler** registrado: un fragmento de código PHP que se ejecuta mediante el driver de sandbox configurado. Un plugin puede aportar, en cambio, un tipo de regla propio. Ambos pueden participar en las condiciones de una arista, pero tienen contratos distintos de registro, parámetros y ejecución.

Esta página sigue el uso de un handler de `custom_rule` que ya existe. [Creación de reglas personalizadas](https://docs.execkernel.org/es/extending/custom-rules/) explica cómo escribir y registrar su implementación.

## Referirse a un handler existente

La demo [Custom rules del Showcase](https://showcase.execkernel.org/custom-rules/) ilustra un cálculo que un umbral simple no resuelve. Una aplicación prepara unidades para su entrega. Puede tratarlas individualmente, aceptar una ruta base a partir de seis unidades o exigir cajas completas de seis sin que sobre ninguna unidad.

La demo comienza en el nodo `10`. Su arista «Cajas completas» es la `103` y lleva al terminal `92`. Esa arista declara dos condiciones, en este orden:

```json
{
  "conditions": [
    {
      "edge_id": 103,
      "rule": "context_value",
      "params": {
        "key": "quantity",
        "operator": ">=",
        "value": 6
      }
    },
    {
      "edge_id": 103,
      "rule": "custom_rule",
      "params": {
        "handler": "full_boxes",
        "args": {
          "box_size": 6
        }
      }
    }
  ]
}
```

La primera condición comprueba la cantidad mínima con una comparación incorporada. La segunda hace referencia al handler `full_boxes`, ya instalado. Ese handler permite la elección cuando `quantity` es al menos `box_size` y se puede repartir en cajas sin resto.

Los dos datos tienen funciones diferentes. `args.box_size` es un parámetro guardado en el grafo: aquí, cada caja contiene seis unidades. `quantity` es un valor de contexto que la aplicación aporta para la elección actual. La aplicación puede probar otra cantidad sin reescribir la condición.

En este ejemplo, la lista de handlers permitidos del loader admite el nombre `full_boxes`, el motor registra ese nombre con su código PHP real y un driver de sandbox está configurado para ejecutarlo. Que un nombre esté permitido no instala su código. El campo `handler` del grafo identifica el código instalado; no es un callback arbitrario ni un lugar para enviar PHP desde un formulario.

## Qué recibe la evaluación

Para `custom_rule`, el motor entrega al handler el contexto candidato, los `args` de la condición, información sobre la arista elegida y el nodo actual y el instante de evaluación. También aporta los metadatos del nodo actual y las etiquetas de la arista como datos de presentación del sandbox.

El **contexto candidato** combina los valores actuales de la sesión con las actualizaciones aportadas para esta operación. Es el mismo mecanismo descrito en [Actualizaciones de contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/): los valores nuevos pueden comprobarse antes de que la sesión los acepte.

El handler se ejecuta antes de la transición. En el ejemplo, comprueba la cantidad candidata mientras el nodo actual sigue siendo el `10`; la arista `103` identifica la conexión solicitada hacia el `92`. Superar la condición no mueve por sí mismo la sesión ni guarda nada. El motor debe terminar las demás comprobaciones de navegación y devolver el resultado aceptado.

El contrato de parámetros incorporado exige que `handler` sea una cadena no vacía. Si aparece `args`, debe ser un array. El motor también comprueba que el handler esté registrado antes de ejecutar cualquier condición de la arista. Esa validación comprueba la estructura común y el registro; el contrato del handler de la aplicación define qué significan sus argumentos particulares. Aquí, `box_size` es un argumento propio de ese handler, no un parámetro universal de `custom_rule`.

## La consulta deja pendiente la decisión personalizada

El modelo de disponibilidad de [Evaluación de condiciones y disponibilidad de aristas](https://docs.execkernel.org/es/execution/condition-evaluation/) distingue un resultado conocido de una decisión aplazada. Para este handler, una consulta normal comprueba la cantidad mínima incorporada, pero no ejecuta `full_boxes`.

Cuando el mínimo no se cumple, la arista queda `blocked`. Cuando se cumple, la decisión personalizada sigue `pending`, con `enabled: true`. Esto último significa que tu aplicación puede ofrecer un intento; no significa que ya se hayan comprobado las cajas.

Estos son los resultados para el orden de condiciones de la demo, suponiendo que la sesión y las demás comprobaciones de navegación permitan el intento:

| `quantity` candidato | Consulta de la arista `103` | Qué sucede cuando la aplicación la elige |
| --- | --- | --- |
| `5` | `blocked`, `enabled: false` | El mínimo incorporado no se cumple. El handler no se ejecuta. |
| `6` | `pending`, `enabled: true` | El handler devuelve `true`; una caja completa permite la ruta al terminal `92`. |
| `10` | `pending`, `enabled: true` | El handler devuelve `false`; sobran cuatro unidades y la transición se rechaza. |
| `12` | `pending`, `enabled: true` | El handler devuelve `true`; dos cajas completas permiten la ruta al terminal `92`. |

No hay una ejecución en segundo plano detrás de `pending`. Una consulta posterior con la misma cantidad sigue pendiente, incluso después de que un intento anterior haya devuelto falso. La consulta no conserva aquella decisión como disponibilidad actual.

Algunos problemas pueden detectarse sin ejecutar el handler. Por ejemplo, un nombre que no está registrado produce un error de evaluación con la arista bloqueada, y un circuito de reglas personalizadas abierto produce un bloqueo. A la inversa, un resultado pendiente no demuestra que el driver configurado vaya a estar disponible cuando se necesite ni que el handler vaya a devolver un resultado válido.

## Utilizar la operación normal de elección

Tu aplicación solicita una arista con condiciones personalizadas mediante la misma operación de navegación que utiliza para las demás aristas. No necesita una llamada independiente para «aprobar la regla personalizada».

En este fragmento de PHP directo, `$engine` tiene configurados el handler y el driver de la demo, `$graph` es el grafo de la demo ya cargado y `$state` es su estado actual en el nodo `10`. La aplicación quiere utilizar una cantidad de doce:

```php
use ExecKernel\Domain\Session\Context;

$candidate = new Context(['quantity' => 12]);

$view = $engine->getPayload(
    $graph,
    $state,
    'es',
    contextUpdates: $candidate,
);
```

La opción «Cajas completas» de `$view` queda pendiente. La consulta no ha ejecutado el handler ni ha cambiado `$state`. Cuando la aplicación solicita esa elección con los mismos valores candidatos:

```php
$result = $engine->choose(
    $graph,
    $state,
    103,
    'es',
    contextUpdates: $candidate,
);
```

El motor valida los contratos de las condiciones de la arista, evalúa el mínimo y después ejecuta `full_boxes`. Para doce unidades, el handler permite la elección. Si las demás comprobaciones de navegación también pasan, `$result->state` está en el terminal `92`, con `quantity: 12` en su contexto y la arista `103` en su historial. Una integración con el motor directo guarda ese estado nuevo antes de presentar el avance como confirmado.

Un handler se ejecuta cuando la evaluación real de condiciones llega hasta él. Una condición anterior que devuelva falso u otra comprobación que rechace la solicitud antes de evaluar condiciones puede impedir que se ejecute. Aunque tu aplicación ya haya probado la elección sobre una copia separada del estado, la elección real vuelve a evaluarla.

## Un resultado falso y un fallo de ejecución significan cosas distintas

El retorno correcto del handler debe ser un booleano. `true` significa que esta condición permite la arista; `false` significa que la rechaza. Un `1` numérico, una cadena u otro valor de retorno no constituyen una decisión booleana válida.

En la vía de `custom_rule`, PHP directo comunica estos resultados:

| Resultado | Qué recibe tu aplicación |
| --- | --- |
| El handler devuelve `false` | `ForbiddenEdgeException`, código `EK-SEC-NAV-002`, motivo `custom_rule_failed`. Su `blockedEkCode` es `EK-RULE-003`. |
| El handler devuelve un valor inválido | `SandboxInvalidReturnException`, código `EK-RULE-022`. |
| El sandbox comunica un fallo de ejecución, una infracción de seguridad o un timeout | `SandboxRuntimeException`, código `EK-RULE-021`. |
| No hay un driver configurado o el driver comunica un fallo interno | `SandboxDriverUnavailableException`, código `EK-FATAL-003`. |

Con diez unidades, un mensaje como «Elige una cantidad que complete todas las cajas» explica el resultado falso normal. Un handler defectuoso o un driver no disponible requiere una respuesta de error técnico; pedir a la persona que cambie una cantidad válida describiría mal el problema.

Un retorno falso normal no cuenta como fallo para el circuit breaker de reglas personalizadas. Los fallos de ejecución y los presupuestos de rendimiento del motor tienen su propio tratamiento en [Presupuestos de ejecución y circuit breakers](https://docs.execkernel.org/es/execution/budgets-circuit-breakers/). El timeout comunicado por el driver en la tabla es distinto de una excepción por exceder el presupuesto de evaluación del motor.

Estos fallos no producen un estado de transición aceptada. Conserva el estado conocido al gestionar un rechazo local confirmado y consulta [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/) para las reglas generales de recuperación, incluidas las solicitudes cuyo resultado es incierto.

## En qué se diferencia una regla de plugin

Un plugin puede registrar otro tipo que implemente `RuleInterface` y hacer que el grafo se refiera directamente a ese tipo. La idea compartida es una condición que decide sobre una arista; la envoltura de `custom_rule` no se aplica automáticamente.

| Aspecto | `custom_rule` | Regla aportada como tipo externo |
| --- | --- | --- |
| Referencia en el grafo | `rule: "custom_rule"` junto con `params.handler` | El nombre propio del tipo registrado en `rule` |
| Parámetros | La estructura común comprueba `handler` y la forma de `args`; el handler define sus argumentos | La regla externa es responsable de su esquema de parámetros |
| Ejecución | Código PHP registrado mediante el driver de sandbox configurado | Su implementación de `RuleInterface::evaluate()` recibe parámetros, arista, estado de sesión candidato e instante de evaluación |
| Resultado de evaluación | El booleano del handler se convierte en un resultado de condición permitido o bloqueado | La implementación devuelve `ConditionEvaluationResult` |
| Consulta normal | La ejecución del handler se aplaza | La ejecución de la regla externa se aplaza |

El driver de sandbox y el circuito por handler que utiliza `custom_rule` no envuelven automáticamente los tipos externos. Estos deben diseñarse y registrarse según su propio contrato de extensión. [Creación de reglas personalizadas](https://docs.execkernel.org/es/extending/custom-rules/) desarrolla ese trabajo, mientras que [Sandbox de reglas y límites de aislamiento](https://docs.execkernel.org/es/production/rule-sandboxing/) explica los límites de ejecución de los drivers de sandbox.

La acción **Probar ruta #103** del Showcase añade un experimento de la aplicación: intenta navegar sobre una copia separada y descarta el avance resultante. Así se pueden comparar cantidades antes de confirmar una elección en la demo. La elección real evalúa la regla de forma independiente. Puedes consultar tanto el handler fijo como su registro mediante **Source code** en la [demo Custom rules](https://showcase.execkernel.org/custom-rules/).
