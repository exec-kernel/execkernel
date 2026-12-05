---
title: "Actualizaciones del contexto y valores candidatos"
description: "Consulta opciones y elige con nuevos valores de contexto, comprende cómo se combinan y cuándo pasan al estado resultante de la sesión."
---

Tu aplicación suele conocer datos nuevos después de iniciar una sesión: una respuesta de un formulario, una preferencia seleccionada o un valor obtenido de sus propios servicios. Para utilizar esa información en la siguiente decisión, envía una actualización de contexto junto con la operación.

ExecKernel combina el contexto actual con esa actualización antes de evaluar la elección. Ese conjunto de valores es el **contexto candidato**. Permite responder a «¿se permitiría esta elección con estos datos?» sin modificar primero la sesión que ya tienes.

## Un valor que cambia una opción disponible

Utilizaremos el grafo `learning-path` de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` lleva a una guía de lectura y la `102` a una práctica en el navegador. La arista de práctica exige que el valor booleano `practiceEnabled` del contexto sea `true`.

Partimos de `$engine` configurado y de `$graph` con esa [definición de grafo](../../examples/graphs/learning-path.json). Iniciamos con la práctica desactivada y un segundo valor que nos permitirá observar qué conserva la combinación:

```php
use ExecKernel\Domain\Session\Context;

$state = $engine->start(
    $graph,
    'es',
    new Context([
        'practiceEnabled' => false,
        'topic' => 'graphs',
    ]),
)->state;

$updates = new Context(['practiceEnabled' => true]);
```

La aplicación ha decidido activar la práctica. Crear `$updates` no modifica `$state`: únicamente prepara los valores que se enviarán en la siguiente llamada.

La clave `topic` es un dato de la aplicación que introducimos en este ejemplo. El grafo no tiene ninguna regla que lo consulte; nos sirve para ver cómo se conservan las claves que no se actualizan.

## Consultar con los valores candidatos

Envía la actualización a `getPayload()` para conocer las opciones con el contexto propuesto:

```php
$preview = $engine->getPayload(
    $graph,
    $state,
    'es',
    contextUpdates: $updates,
);
```

En esta llamada, el motor evalúa con `practiceEnabled: true` y `topic: "graphs"`. La arista `102` tiene, por tanto, `availability: "available"`. Tu aplicación puede presentar la práctica como disponible para el borrador actual del formulario.

El estado original sigue teniendo `practiceEnabled: false`. Tampoco cambian su nodo, su historial ni sus marcas temporales. Si pides otro payload sin aportar la actualización, la práctica vuelve a aparecer bloqueada:

```php
$withoutDraft = $engine->getPayload($graph, $state, 'es');
```

Esto resulta útil en una interfaz que anticipa las opciones mientras el usuario edita un formulario. La interfaz debe conservar ese borrador por separado. Calcular un payload con valores provisionales no guarda esos valores en la sesión.

## Volver a enviar los valores al elegir

Cuando el usuario confirma la opción de práctica, incluye la actualización en `choose()`:

```php
$chosen = $engine->choose(
    $graph,
    $state,
    102,
    'es',
    contextUpdates: $updates,
);

$nextState = $chosen->state;
```

El motor prepara de nuevo el candidato y vuelve a evaluar la elección. No utiliza la consulta anterior como autorización. Cuando esta llamada termina correctamente, `$nextState` está en el nodo `30` y contiene el contexto combinado:

```json
{
  "practiceEnabled": true,
  "topic": "graphs"
}
```

La arista seleccionada y su destino se añaden al historial después de aceptar la elección. Durante la evaluación de condiciones, el candidato todavía contiene el nodo, el historial y las marcas temporales anteriores a la transición. Una regla no considera recorrida la arista que se está evaluando por el hecho de que la aplicación la haya propuesto.

![El estado actual en el nodo 10 tiene practiceEnabled false. La actualización propone true. getPayload utiliza ese candidato para presentar la arista 102 como disponible y conserva el estado original; choose, si tiene éxito, devuelve el nodo 30 con practiceEnabled true.](../../assets/execution/cards-04/context-candidate-es.svg)

Si omites `contextUpdates` en `choose()`, el motor utiliza el contexto de `$state`. En este ejemplo encontrará `false` y rechazará la arista `102`, aunque la consulta anterior la mostrase disponible. Envía los valores asociados a la elección que tu aplicación está confirmando.

## Un rechazo no aplica el borrador

Considera otra actualización propuesta, partiendo todavía del nodo `10` original:

```php
use ExecKernel\Exception\ForbiddenEdgeException;

$rejectedUpdates = new Context([
    'practiceEnabled' => false,
    'topic' => 'conditions',
]);

try {
    $rejected = $engine->choose(
        $graph,
        $state,
        102,
        'es',
        contextUpdates: $rejectedUpdates,
    );
} catch (ForbiddenEdgeException $error) {
    $currentPayload = $engine->getPayload($graph, $state, 'es');
}
```

La condición de práctica falla. No hay un `EngineResult` satisfactorio que adoptar. El estado original conserva tanto `practiceEnabled: false` como `topic: "graphs"`; tampoco se aplica parcialmente el cambio de `topic`, aunque sea un dato independiente de la condición.

Este `catch` atiende el caso conocido de la regla integrada del ejemplo. Un tratamiento general debe distinguir también los fallos al evaluar reglas, las selecciones inválidas y las dependencias no disponibles, como explica [Transiciones rechazadas y recuperación de errores](https://docs.execkernel.org/es/execution/rejections-recovery/).

| Operación desde el estado original | Valores utilizados al evaluar | Estado que recibe tu aplicación |
| --- | --- | --- |
| Consultar con `practiceEnabled: true` | `true` y el tema original | Solo payload; estado original intacto |
| Elegir `102` con `practiceEnabled: true` | `true` y el tema original | Nuevo estado en `30` con el contexto combinado |
| Elegir `102` con `false` y otro tema | `false` y el tema propuesto | Excepción; estado original intacto |

Son llamadas independientes desde el mismo estado inicial. No representan tres transiciones consecutivas.

## Entender qué admite la combinación

Una actualización sustituye valores por clave de primer nivel. Las claves que no aparecen en ella mantienen su valor actual. Así, tu aplicación puede enviar únicamente los valores que han cambiado.

La misma regla se aplica si has habilitado expresamente los arrays mediante `ContextValidationPolicy`. Actualizar `details` sustituye todo su valor; no combina de forma recursiva sus claves internas. La política predeterminada no permite arrays. `null` tampoco es un valor de contexto admitido y no sirve para eliminar una clave.

Conserva los tipos PHP que quieras expresar al construir un `Context`. El booleano `true` es distinto del texto `"true"`; en la condición de igualdad de este grafo, esa diferencia cambia el resultado. Convierte y valida los valores del formulario en la entrada de tu aplicación.

El motor valida el candidato antes de ejecutar condiciones. Por eso puede rechazar una actualización por su política de claves, por el tipo de un valor, por el número de entradas una vez combinadas o por el tamaño del estado resultante. En ese caso no hay un resultado de condición que interpretar como «el usuario no cumple los requisitos»: la aplicación debe corregir los datos enviados o su integración.

Estas llamadas describen el contrato PHP local. Las entradas HTTP pasan por su propio contrato de petición, incluidas sus restricciones de contexto; consulta [Endpoints y payloads de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/) si integras mediante el servicio.

## Distinguir el borrador de la sesión guardada

Después de una elección aceptada, tu aplicación puede adoptar `$chosen->state` y guardarlo mediante su integración de sesiones. El mecanismo de candidatos determina qué contiene ese estado devuelto; por sí mismo no confirma una escritura en base de datos.

Si tu aplicación necesita conservar un formulario inacabado sin elegir ninguna arista, guarda ese borrador mediante su propio flujo de formularios. `getPayload()` es una consulta y `choose()` une una elección con los valores necesarios para esa elección.

El [ejemplo completo de contexto](../../examples/execution/context-updates.php) ejecuta la consulta disponible, la elección aceptada y el borrador rechazado contra el mismo estado inicial. Para explorar la relación visualmente, abre la [demo Context conditions](https://showcase.execkernel.org/context-conditions/), cambia sus valores de entrada y compara las opciones que devuelve. La demo utiliza su propio grafo; la relación que interesa observar es cómo un valor de contexto cambia la disponibilidad.
