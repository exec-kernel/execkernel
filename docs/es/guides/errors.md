---
title: "Errores y recuperación"
description: "Reacciona ante elecciones rechazadas y guardados cuyo resultado se desconoce."
---

No todas las elecciones tienen éxito. Una pestaña del navegador desactualizada, un valor que ha cambiado o una sesión finalizada pueden provocar un rechazo. Un rechazo confirmado del motor no devuelve un estado de transición aceptado. Conserva el estado original; si se ha perdido el resultado de un guardado o una respuesta HTTP, recupera primero la sesión confirmada.

## Saber qué ha ocurrido

| Excepción (`ExecKernel\Exception\...`) | Código | Significado | Qué hacer |
| --- | --- | --- | --- |
| `ForbiddenEdgeException` | `EK-SEC-NAV-002` | Bloqueada por la evaluación de condiciones | Comprueba `rule` y `reason`, actualiza las opciones |
| `InvalidEdgeException` | `EK-SEC-NAV-001` | La arista no pertenece a este nodo | Vuelve a cargar el paso actual |
| `TerminalNodeTransitionException` | `EK-STATE-004` | La sesión ya ha terminado | Muestra el resultado |
| `CycleBreakerViolationException` | `EK-SEC-CYC-001` | La arista ya se ha utilizado | Ofrece otro recorrido |

## Gestionar una elección bloqueada

Utilizando el ejemplo de entrega y [engine.php](https://docs.execkernel.org/examples/guides/engine.php) de [Sesiones y contexto](sessions-and-context.md), vamos a solicitar la entrega a domicilio cuando no está disponible. Guarda [blocked-choice.php](https://docs.execkernel.org/examples/guides/blocked-choice.php) junto a ese script:

```php
<?php
require __DIR__ . '/engine.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Exception\ForbiddenEdgeException;

$state = $engine->start($graph, 'en', new Context(['delivery_available' => false]))->state;

try {
    $state = $engine->choose($graph, $state, 20, 'en')->state;
} catch (ForbiddenEdgeException $e) {
    echo $e->rule, ' / ', $e->reason, PHP_EOL;
}
```

```text
context_value / context_value_failed
```

Ejecuta `php blocked-choice.php`. Comprueba el código y el motivo antes de redactar tu mensaje. Una condición cuyo resultado normal es false es distinta de un fallo de ejecución: los errores del sandbox, los límites de tiempo superados y otros problemas técnicos tienen sus propios códigos. No le digas al usuario que cambie datos válidos porque una regla no haya podido ejecutarse.

Estas son las excepciones del motor. El SDK PHP proporciona `ExecKernelException::code()` y asigna los errores de ejecución a excepciones neutrales del SDK, entre ellas `ExecKernelExecutionException` y `ExecKernelInvalidStateException`. JavaScript proporciona `ExecKernelError.ekCode`. Utiliza el código EK en lugar de interpretar el texto del diagnóstico.

La API HTTP independiente conserva los códigos funcionales reconocidos en su respuesta de error. Por ejemplo:

| Resultado | Estado HTTP | Código |
| --- | ---: | --- |
| Arista no válida | 400 | `EK-SEC-NAV-001` |
| Condición bloqueada | 403 | `EK-SEC-NAV-002` |
| Sesión no encontrada | 404 | `EK-SESSION-001` |
| Arista reutilizada | 409 | `EK-SEC-CYC-001` |
| Ya se encuentra en un terminal | 409 | `EK-STATE-004` |

Una sesión que falta puede haber sido eliminada por la política de caducidad del almacén. La caducidad explícita del motor tiene una respuesta 410 independiente (`EK-TIME-002`). Los errores internos inesperados se notifican como `EK-ENGINE-500` con un mensaje seguro; conserva el identificador de traza para el diagnóstico. Consulta el [inicio rápido HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) y la [referencia de errores](https://docs.execkernel.org/es/reference/error-codes-exceptions/).

## Cuando no sabes qué ha ocurrido

Un fallo al guardar o responder es distinto: el nuevo estado puede estar ya almacenado. En lugar de volver a enviar la arista, carga la sesión, recupérala con `resume()` y decide a partir de su posición confirmada. Un timeout del transporte no demuestra que la escritura haya fallado. Configura límites de tiempo y políticas de reintento acotados; evita reintentar automáticamente operaciones de escritura cuyo resultado se desconoce. Consulta [Peticiones concurrentes](concurrency.md) para las escrituras condicionales. Recuerda que esto solo recupera la sesión. Los correos, pagos u otras acciones realizadas por tu aplicación necesitan sus propias comprobaciones.
