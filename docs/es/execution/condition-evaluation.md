---
title: "Evaluación de condiciones y disponibilidad de aristas"
description: "Comprende cómo las condiciones se convierten en opciones para tu aplicación, qué significan available, blocked y pending y por qué elegir una arista vuelve a comprobarla."
---

Una **condición** es una comprobación asociada a una arista. Determina si la sesión cumple un requisito para seguir esa opción: un valor del contexto puede tener que coincidir, un paso anterior puede tener que haberse visitado o una ventana horaria puede tener que estar abierta.

Tu aplicación utiliza esas decisiones en dos momentos. Al solicitar un payload, ExecKernel indica la disponibilidad de las aristas salientes para que la aplicación pueda presentar sus opciones. Cuando la aplicación envía una elección, el motor vuelve a evaluar esa transición concreta. La primera consulta ayuda a construir una pantalla útil; la segunda decide si la sesión puede avanzar.

## De una condición a una opción

Una arista puede tener varias condiciones. Todas deben permitir la transición. Durante la evaluación real, un resultado falso normal detiene las condiciones restantes de esa arista. Una arista sin condiciones no tiene requisitos de reglas, aunque siguen aplicándose las comprobaciones de sesión, políticas y navegación.

Para verlo, retomamos el [grafo de aprendizaje presentado en Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` lleva a una guía en el terminal `20`, y la arista `102` lleva a la práctica en el navegador en el terminal `30`. La guía no tiene ninguna condición. La práctica requiere que la aplicación aporte `practiceEnabled: true`.

Este registro de condición pertenece a la arista de práctica:

```json
{
  "edge_id": 102,
  "rule": "context_value",
  "params": {
    "key": "practiceEnabled",
    "operator": "==",
    "value": true
  }
}
```

El grafo define el requisito. Tu aplicación aporta el valor que se comprueba, por ejemplo a partir de su propia decisión sobre si la práctica está disponible. Si ese valor es `false`, el motor conserva la arista de práctica en el payload y la marca como bloqueada. Tu aplicación puede mostrar la opción deshabilitada y explicar el motivo.

El siguiente extracto contiene únicamente los campos relevantes de las dos aristas salientes:

```json
{
  "edges": [
    {
      "id": 101,
      "enabled": true,
      "disabled_reason": null,
      "availability": "available"
    },
    {
      "id": 102,
      "enabled": false,
      "disabled_reason": "context_value_failed",
      "availability": "blocked"
    }
  ]
}
```

Las etiquetas y los demás campos de presentación siguen disponibles en el payload completo. Tu aplicación los combina con la disponibilidad para construir su interfaz; `context_value_failed` es un motivo técnico que puede traducir a un mensaje adecuado, como «La práctica no está disponible para esta sesión».

## Los tres estados de disponibilidad

El payload del motor distingue entre poder ofrecer una opción y haber terminado de evaluar sus condiciones:

| `availability` | `enabled` | `disabled_reason` | Qué significa para tu aplicación |
| --- | --- | --- | --- |
| `available` | `true` | `null` | Las comprobaciones de la consulta han pasado. Ofrece la opción y atiende al resultado de la solicitud real. |
| `blocked` | `false` | Un motivo como `context_value_failed` | Una comprobación conocida impide la transición. Deshabilita la opción o explica su restricción actual. |
| `pending` | `true` | `null` | Una decisión ha quedado aplazada. La aplicación puede ofrecer un intento, con un texto que deje clara la comprobación pendiente. |

**`enabled` siempre es un booleano.** Tanto `available` como `pending` llevan `enabled: true`, por lo que este campo por sí solo no indica si ya se han ejecutado todas las condiciones. En un payload de depuración, `debug.edges[*].allowed` sí los distingue: vale `true`, `false` o `null` para `available`, `blocked` o `pending`, respectivamente.

La disponibilidad también incorpora restricciones ajenas a la condición. Por ejemplo, una sesión caducada, una política de navegación o la protección contra ciclos pueden bloquear una arista. Una condición mal formada puede aparecer como `blocked` con `disabled_reason: "condition_evaluation_error"`. Tu aplicación debería distinguir un requisito que no se cumple de un problema al evaluarlo cuando explique el resultado. [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/) desarrolla esa respuesta.

Un nodo con todas sus aristas salientes bloqueadas sigue siendo un nodo ordinario. No se ha convertido en un terminal y el motor no elige automáticamente una ruta alternativa.

## Por qué una opción puede quedar pendiente

La consulta normal evalúa las condiciones incorporadas que comprueban contexto, historial o tiempo. También comprueba el registro de las reglas y los parámetros definidos por los contratos incorporados, incluida la referencia al handler de `custom_rule`. No ejecuta ese handler ni las reglas aportadas como tipos externos registrados; estas últimas son responsables de su propio esquema de parámetros.

Si queda alguna de esas condiciones por ejecutar y ninguna comprobación conocida bloquea la arista, el resultado es `pending`. Es una decisión aplazada, no un trabajo asíncrono: no se ha programado nada para que termine en segundo plano. Consultar repetidamente el payload no ejecuta ese código.

El motor sigue comprobando las condiciones incorporadas aunque una condición personalizada quede pendiente. Si falla una condición incorporada, la arista completa queda `blocked`. Del mismo modo, un handler que no está registrado o un circuito de reglas personalizadas que ya está abierto pueden producir un bloqueo conocido durante la consulta. Que una arista tenga código personalizado no implica que siempre vaya a quedar pendiente.

[Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/) sigue esta distinción con una regla concreta y el resultado de una elección real.

## Cambiar la vista sin avanzar

Una misma sesión puede producir vistas distintas de sus opciones cuando tu aplicación aporta diferentes valores candidatos de contexto. Continuamos con el grafo de aprendizaje anterior: `$graph` está cargado, `$engine` está configurado y `$state` es el estado actual en el nodo `10`, con `practiceEnabled: false` y ninguna arista elegida.

Tu aplicación puede preguntar cómo quedarían las opciones con la práctica habilitada:

```php
use ExecKernel\Domain\Session\Context;

$updates = new Context(['practiceEnabled' => true]);

$view = $engine->getPayload(
    $graph,
    $state,
    'es',
    contextUpdates: $updates,
);

$practice = array_column($view['edges'], null, 'id')[102];
```

Aquí, `$updates` aporta el valor candidato utilizado en esta consulta. La opción de práctica devuelta lleva `availability: "available"` y `enabled: true`. El `$state` original sigue conteniendo `practiceEnabled: false`; su nodo y su historial no han cambiado. [Actualizaciones de contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/) explica cómo se construyen esos valores candidatos.

![Vistas ilustrativas de una aplicación para la misma sesión en el nodo 10. Una consulta con practiceEnabled false muestra la guía disponible y la práctica bloqueada. Una consulta con practiceEnabled true muestra ambas opciones disponibles. Ninguna consulta elige una arista ni modifica el estado retenido.](../../assets/execution/cards-04/availability-views-es.svg)

Es una vista ilustrativa que podría presentar tu aplicación. El cambio del botón refleja los datos de la consulta, mientras la sesión permanece en la misma posición.

Utiliza una operación del motor como `getPayload()` para obtener esta vista evaluada. El componente de nivel inferior `PayloadBuilder` puede construir los datos de presentación sin una observación de disponibilidad; en ese caso, sus opciones quedan `pending` por defecto.

## Elegir vuelve a comprobar la transición

Cuando la persona elige la práctica, tu aplicación envía la arista `102` y los valores que quiere utilizar para esa elección:

```php
$result = $engine->choose(
    $graph,
    $state,
    102,
    'es',
    contextUpdates: $updates,
);
```

El motor utiliza el estado, el contexto candidato y el instante de evaluación de esta operación. Verifica que la arista pertenece al nodo actual, comprueba las condiciones y las protecciones de navegación aplicables y devuelve un estado nuevo sólo cuando acepta la transición. Con el valor `true` del ejemplo, el resultado llega al terminal `30` e incluye el contexto aceptado.

Si tu aplicación aporta en cambio `practiceEnabled: false` al elegir, la condición rechaza la transición aunque la consulta anterior mostrase una opción disponible. Una ventana horaria también puede cerrarse entre mostrar la opción y seleccionarla. El código personalizado aplazado puede devolver falso cuando finalmente se ejecute.

Ante un rechazo normal de una condición, la navegación directa en PHP lanza `ForbiddenEdgeException` con código `EK-SEC-NAV-002` y deja intacto el estado de entrada. Tu aplicación puede mantener el paso confirmado, explicar el rechazo y actualizar sus opciones. Un resultado aceptado del motor directo aún necesita que tu integración lo guarde, como explica [Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/).

La disponibilidad es, por tanto, una observación para presentar una elección, no una reserva de esa transición. Utiliza el resultado de la elección real para decidir qué muestra tu aplicación como completado.

Para explorar los cambios de opciones de forma interactiva, abre [Context and conditions en el Showcase](https://showcase.execkernel.org/context-conditions/). Para desarrollar las reglas que sustentan esas decisiones, continúa con [Reglas basadas en contexto e historial](https://docs.execkernel.org/es/execution/context-history-rules/) o [Condiciones temporales y TimeDSL](https://docs.execkernel.org/es/execution/temporal-conditions/).
