---
title: "Transiciones rechazadas y recuperación de errores"
description: "Responde a una elección rechazada, distínguela de una entrada inválida o un fallo de infraestructura y recupera el estado real antes de decidir cómo continuar."
---

Cuando una elección falla, tu aplicación necesita averiguar dos cosas: por qué ha fallado y con qué estado puede continuar. Las respuestas determinan si debe explicar una opción bloqueada, corregir una petición, recuperar la sesión o esperar a que vuelva a estar disponible una dependencia.

Un cálculo rechazado por el motor PHP conserva intacto el objeto de estado recibido. Un fallo al guardar o entregar el resultado requiere otra comprobación: el siguiente estado podría haber llegado ya al almacenamiento. La fase en la que ocurre el fallo forma parte del problema, además de su mensaje.

## Atender el rechazo de una condición conocida

Pensemos en el grafo `learning-path` presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, la arista `101` selecciona una guía de lectura y la `102` una práctica. La práctica exige `practiceEnabled: true`.

Aquí, `$engine` es un motor PHP configurado, `$graph` contiene la [definición cargada](../../examples/graphs/learning-path.json) y la sesión tiene `practiceEnabled: false`. Una interfaz desactualizada o una petición construida expresamente podrían enviar de todos modos la arista `102`. El motor vuelve a comprobarla:

```php
use ExecKernel\Exception\ForbiddenEdgeException;

try {
    $chosen = $engine->choose($graph, $state, 102, 'es');
    $state = $chosen->state;
    $payload = $chosen->payload;
    $message = null;
} catch (ForbiddenEdgeException $error) {
    $practiceBlocked =
        $error->rule === 'context_value'
        && $error->reason === 'context_value_failed'
        && ($error->context['edge_id'] ?? null) === 102;

    if (!$practiceBlocked) {
        throw $error;
    }

    $payload = $engine->getPayload($graph, $state, 'es');
    $message = 'La práctica no está disponible. Puedes leer la guía.';
}
```

Para este fallo conocido, el `catch` reconstruye las opciones a partir del estado que conserva la aplicación. La sesión sigue en el nodo `10`; la arista `102` está bloqueada y la `101` continúa disponible. El mensaje es una propuesta de texto de la aplicación para este ejemplo. No es un mensaje técnico que proporcione ExecKernel.

Las asignaciones que siguen a `choose()` solo se ejecutan si la llamada tiene éxito. Una elección rechazada no añade la arista intentada al historial ni incorpora las actualizaciones de contexto propuestas. [Actualizaciones del contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/) muestra ese comportamiento con un borrador aceptado y otro rechazado.

Esta recuperación sirve mientras la sesión y su grafo sigan siendo válidos. Si reconstruir el payload también falla, por ejemplo porque la revisión del grafo ya no es compatible, deja que ese fallo llegue al tratamiento correspondiente de tu aplicación. No mantengas la pantalla anterior como si sus opciones siguieran siendo utilizables.

## Leer la causa de una arista bloqueada

`ForbiddenEdgeException` utiliza el código exterior `EK-SEC-NAV-002` para una elección bloqueada al evaluar condiciones. Ese código, por sí solo, no demuestra que el usuario incumpla un requisito de negocio.

La excepción también expone `rule`, `reason`, `blockedEkCode` y los detalles asociados. En la comparación de contexto anterior, la razón es `context_value_failed`; cuando la clave existe pero su valor no coincide, el código interior es `EK-RULE-003`.

Otras evaluaciones pueden fallar porque un handler personalizado produce un error, supera su presupuesto o tiene el circuito abierto. Esos casos no deben presentarse como «tu respuesta es incorrecta». La condición y los detalles del fallo permiten identificar qué tratamiento corresponde. [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/) desarrolla esa distinción.

Utiliza el tipo de error y sus campos estructurados para tomar decisiones y diagnosticar. Traduce los casos previstos a mensajes adecuados para tus usuarios. El texto y el contexto completos de una excepción pueden contener información de implementación que no necesita aparecer en la interfaz.

## Elegir una recuperación acorde con el fallo

Las siguientes situaciones piden acciones diferentes. Son decisiones de recuperación, no un catálogo completo de códigos de error.

| Situación | Qué indica a la aplicación | Siguiente acción útil |
| --- | --- | --- |
| Una condición conocida devuelve falso | La elección no está permitida con los datos evaluados | Explicar el requisito y actualizar las opciones disponibles |
| La arista no pertenece al nodo actual | La elección enviada no corresponde a ese estado | Recuperar el paso actual y descartar la selección desactualizada |
| Una entrada no supera la validación de contexto o parámetros | El motor no ha podido aceptar los datos | Corregir la entrada o la integración antes de volver a enviarla |
| La sesión es terminal, ha expirado o es incompatible con el grafo cargado | La navegación normal no puede continuar desde el estado recibido | Mostrar la finalización o aplicar la recuperación de sesión o versión de la aplicación |
| Falla una dependencia de reglas o un presupuesto de ejecución | La evaluación no ha terminado normalmente | Examinar la causa y recuperar la dependencia o corregir el trabajo lento |
| Falla el guardado, hay conflicto de escritura o se pierde la respuesta | La pantalla anterior puede no reflejar el progreso guardado | Leer la sesión del almacenamiento de referencia antes de decidir otra elección |

Al navegar, una arista desconocida o procedente de otro nodo produce `InvalidEdgeException` con `EK-SEC-NAV-001`. Intentar continuar desde un terminal produce `TerminalNodeTransitionException` con `EK-STATE-004`. Estos casos requieren conocer la posición actual, en lugar de aportar otra respuesta a una condición.

Un conflicto de bloqueo, un timeout de regla y una sesión expirada no comparten una única política de reintento. Algunos fallos necesitan otras entradas, otros necesitan el estado actual y otros requieren intervención operativa. [Presupuestos de ejecución y circuit breakers](https://docs.execkernel.org/es/execution/budgets-circuit-breakers/) explica los casos de presupuesto; [Códigos de error y excepciones](https://docs.execkernel.org/es/reference/error-codes-exceptions/) reúne los contratos completos.

## Recuperar después de un guardado o una respuesta inciertos

Supongamos que tu aplicación elige la arista `101`, calcula el terminal `20` y lo guarda. La conexión falla antes de que el navegador reciba la confirmación. El navegador sigue mostrando el nodo `10`, pero el almacenamiento ya contiene el `20`.

Repetir la arista `101` desde la pantalla anterior no permite averiguar qué ha ocurrido. Primero recupera el estado asociado al mismo identificador de sesión de la aplicación.

Con un `SessionStoreInterface` del core configurado, el paso esencial de recuperación es:

```php
$storedState = $store->load($sessionId);

if ($storedState === null) {
    throw new RuntimeException('Session state is unavailable.');
}

$resumed = $engine->resume(
    $graph,
    $storedState,
    'es',
    sessionId: $sessionId,
);

$state = $resumed->state;
$payload = $resumed->payload;
```

Aquí, `$store` es el almacén que utiliza tu integración y `$sessionId` es su identificador de sesión. El grafo debe corresponder a la sesión recuperada. La rama de `null` requiere una decisión de la aplicación: el ejemplo se detiene en vez de presentar una sesión nueva como si fuera la anterior.

Si el almacenamiento contiene el nodo `20`, la reanudación devuelve ese terminal y la interfaz puede mostrar el resultado de la guía. Si contiene el `10`, la aplicación puede actualizar sus opciones y decidir si procede otra petición. Una lectura correcta establece qué estado muestra ese almacén; por sí sola no demuestra lo ocurrido en otro servicio externo.

La API HTTP independiente mantiene esa misma distinción mediante sus operaciones de sesión: status informa de la posición guardada y resume reconstruye la presentación desde la sesión almacenada. Sus peticiones se describen en [Endpoints y payloads de la API HTTP](https://docs.execkernel.org/es/reference/http-api-endpoints/); la recuperación del transporte del cliente se trata en [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/).

## Conservar lo que sabes y resolver lo que todavía no sabes

La frontera relevante es la confirmación. Antes de obtener un cálculo satisfactorio, tu aplicación conserva su estado original. Después de intentar una escritura cuyo resultado desconoce, esa variable original solo representa el último estado que conocía la aplicación.

Ni siquiera un wrapper de persistencia puede convertir cualquier excepción en una prueba de rollback. Un almacenamiento puede escribir y después perder la confirmación. En sentido contrario, una escritura confirmada no debe presentarse como inexistente solo porque haya tardado más de lo previsto. [Ciclo de ejecución y estado confirmado](https://docs.execkernel.org/es/concepts/execution-lifecycle/) explica cómo encajan el cálculo, la confirmación del almacenamiento y la publicación de resultados.

Recuperar una sesión tampoco deshace un pago, un correo u otra acción externa que ya haya ejecutado tu aplicación. Contrasta esas acciones mediante sus propios identificadores y confirmaciones antes de repetirlas. Los controles de concurrencia y el comportamiento de los reintentos se desarrollan en [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/) y en la guía de integración enlazada arriba.

El [ejemplo completo de recuperación](../../examples/execution/rejections-recovery.php) ejercita ambos casos: una elección de práctica rechazada antes de adoptar un nuevo estado y un adaptador en memoria que guarda la elección de la guía y pierde después su confirmación. Leer el almacén y reanudar permite encontrar el nodo `20` sin volver a elegir la arista. Ese segundo caso es una simulación explícita de confirmación incierta, de modo que se pueden observar el cambio de estado y su recuperación sin provocar un fallo de red.
