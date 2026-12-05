---
title: "Compatibilidad de versiones y actualización de sesiones"
description: "Mantén una sesión existente en su grafo original o propón una actualización compatible durante una elección y confirma el estado resultante."
---

Cuando tu aplicación publica una revisión de un grafo, las sesiones existentes siguen indicando la revisión que utilizaban. Para continuar una de ellas, tu aplicación puede recuperar su definición original o autorizar expresamente una actualización compatible. El motor no deduce que cualquier versión más reciente sea adecuada.

Esta guía utiliza `SessionVersionUpgradePolicyInterface` del core para resolver esa decisión. Una actualización aceptada puede cambiar los campos de revisión de grafo y DSL de la sesión conservando su posición, contexto e historial existentes. Se aplica como parte de un `choose()` que termina correctamente; después, tu aplicación confirma el estado devuelto en su almacén.

## Identifica la definición que necesita la sesión

Retomamos `expense-approval` de [Identidad y versionado de grafos](https://docs.execkernel.org/es/state/graph-identity-versioning/). Una solicitud empieza en el nodo `10`, se envía mediante la arista `101` a la revisión del nodo `20` y puede aprobarse mediante la arista `201` hasta el terminal `90`.

Nuestra sesión guardada ya ha enviado la solicitud con la versión `1.0.0` del grafo. Está en el nodo `20`, con nodos de historial `[10, 20]` y aristas `[101]`. La versión `1.1.0` cambia el título de la revisión, pero conserva esos nodos y conexiones.

Antes de calcular otra elección, el motor compara `graphVersion` y `dslVersion` del grafo con los valores de la sesión. Una diferencia provoca `VersionCompatibilityException` (`EK-GRAPH-060`), salvo que una política configurada la resuelva. La identidad debe seguir coincidiendo: una política no puede convertir una sesión de un código de grafo en una sesión de otro proceso.

Hay dos resoluciones útiles:

| Decisión de tu aplicación | Resultado de la política | Qué ocurre con la sesión |
|---|---|---|
| Continuar con su definición original. | Devuelve el `Graph` original, recuperado de tu catálogo. | La sesión conserva sus revisiones y puede consultarse, reanudarse o avanzar con ese grafo. |
| Continuar con una definición compatible revisada. | Devuelve un estado cuyos campos de revisión coincidan con ese destino. | El motor comprueba la propuesta y puede aplicarla durante una elección. |

Para la primera opción, un resolver puede devolver `SessionVersionUpgradeDecision::allow(graph: $originalGraph)`. Aquí `$originalGraph` debe ser la definición que coincide con el código y las revisiones guardadas de la sesión. La recupera tu aplicación; la interfaz de la política no proporciona un archivo de revisiones ni una búsqueda de «la última compatible».

## Limita la política al destino que has revisado

Una política recibe un `SessionVersionMismatch` con el grafo suministrado, la sesión actual y las dos parejas de versiones. Devuelve una resolución permitida o una decisión de bloqueo.

La política de ejemplo, `VersionsReviewedUpgrade`, recibe la versión de origen y el objeto `Graph` de destino exacto que ha revisado la aplicación. Su resolver es:

```php
public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
{
    if ($mismatch->graph !== $this->target
        || $mismatch->state->graphCode !== $this->target->graphCode
        || $mismatch->sessionGraphVersion !== $this->sourceVersion
        || $mismatch->sessionDslVersion !== $this->target->dslVersion
        || $this->target->graphVersion === null) {
        return SessionVersionUpgradeDecision::block('No reviewed upgrade for this session.');
    }

    $data = $mismatch->state->toArray();
    $data['graph_version'] = $this->target->graphVersion;

    return SessionVersionUpgradeDecision::allow(state: SessionState::fromArray($data));
}
```

Es el método de la [clase de política completa](https://docs.execkernel.org/examples/state/versions-reviewed-upgrade.php). Limita el cambio a la versión de origen indicada y al objeto de destino recibido, conserva la versión DSL y copia todos los demás campos del estado. No deduce la compatibilidad simplemente porque el destino tenga un número mayor.

La aplicación todavía debe revisar el comportamiento del destino y obtenerlo de un catálogo fiable. Conservar los IDs históricos es necesario, pero no demuestra por sí solo que sean aceptables unos cambios en las reglas o en el significado de negocio. Un destino concreto revisado y un origen permitido expresamente hacen visible esa decisión en la configuración.

El motor también comprueba la propuesta por su cuenta. Devolver `allow()` sin resolver la diferencia no basta. El estado devuelto debe coincidir con las revisiones de grafo y DSL del grafo resuelto, y la política no puede borrar una revisión conocida ni modificar campos ajenos a esas revisiones.

## Aplica la propuesta durante una elección

Carga la definición de destino e inyecta la política al construir el motor:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\SessionStore\HashStateVersioning;

$target = (new JsonGraphLoader())->load(
    __DIR__ . '/versions-expense-1.1.json',
);
$engine = (new ExecKernelFactory())->build(
    versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $target),
    stateVersioning: new HashStateVersioning($backing),
);
```

Aquí `$backing` es el almacén que contiene la sesión original. Como en [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/), `$store` es el wrapper condicional sobre ese almacén. Protege la escritura final frente a otra petición que cambie la sesión durante la operación.

Lee la sesión y conserva su hash original. La siguiente operación aprueba el gasto mediante la arista `201`:

```php
$before = $store->load($sessionId)
    ?? throw new RuntimeException('Session missing.');
$expectedHash = $store->getStateHash($before);

$result = $engine->choose(
    $target, $before, 201, 'en',
    sessionId: $sessionId,
    expectedStateHash: $expectedHash,
    deferEvents: true,
);
```

La precondición de versión comprueba el estado guardado original antes de ejecutar la política. La política no puede reparar una petición desactualizada cambiando su revisión.

Tras aceptar la propuesta de revisión, el motor realiza la transición solicitada de la forma habitual. Las dos etapas tienen efectos distintos:

| Campo del estado | Guardado antes de la operación | Propuesta de revisión | Devuelto tras elegir `201` |
|---|---|---|---|
| `graph_version` | `1.0.0` | `1.1.0` | `1.1.0` |
| `dsl_version` | `1.0` | `1.0` | `1.0` |
| Nodo actual | `20` | `20` | `90` |
| Aristas del historial | `[101]` | `[101]` | `[101, 201]` |
| Contexto | `{"costCenter":"engineering"}` | Sin cambios | Sin cambios |
| Momento de creación | Momento original | Sin cambios | Sin cambios |

La propuesta no mueve la sesión ni fabrica un historial nuevo. La elección posterior añade la transición real y actualiza sus marcas de tiempo. Al aplicar la propuesta que solo cambia revisiones, el motor conserva la política de contexto y los objetos de historial originales.

## Confirma el estado actualizado

El motor ha devuelto un candidato. Confírmalo utilizando el token original y después publica sus eventos de resultado diferidos:

```php
try {
    $saved = $store->saveWithExpectedHash(
        $sessionId, $result->state, $expectedHash,
    );
    if (!$saved->persisted) {
        throw new RuntimeException('The upgraded session was not saved.');
    }
} catch (Throwable $error) {
    $result->eventBatch?->discard();
    throw $error;
}

$result->eventBatch?->publish();
```

Tras confirmar el guardado, el almacén contiene la versión `1.1.0`, el nodo `90` y el recorrido completo `[101, 201]`. Tu aplicación puede mostrar el resultado aprobado. Si el guardado entra en conflicto, descarta este candidato, recupera el estado confirmado y decide qué puede hacer la persona a continuación. Ni el objeto PHP anterior ni la sesión almacenada se actualizan por el mero hecho de que la política haya permitido la propuesta.

El [ejemplo completo de actualización de sesión](https://docs.execkernel.org/examples/state/versions-session-upgrade.php) reúne el desarrollo y los casos siguientes. Colócalo en la raíz de tu proyecto, junto a `vendor/`, con [la política](https://docs.execkernel.org/examples/state/versions-reviewed-upgrade.php), [el bloqueo de archivos de la aplicación](https://docs.execkernel.org/examples/state/revisions-file-lock.php) y las definiciones [1.0](https://docs.execkernel.org/examples/state/versions-expense-1.0.json) y [1.1](https://docs.execkernel.org/examples/state/versions-expense-1.1.json). Utiliza un almacén temporal aislado y un reloj fijo para mostrar el estado anterior y posterior en su resultado.

## Reconoce una resolución que no se puede aplicar

Una consulta no debe cambiar silenciosamente una revisión guardada. `getPayload()` y `resume()` pueden utilizar una política que devuelva el grafo original, pero rechazan una política que cambie el estado. La propuesta de actualización del ejemplo produce el motivo `revision_change_requires_confirmed_transition` en ambas operaciones de lectura.

Una propuesta de revisión también debe conservar un recorrido completo que siga existiendo en el destino. Para cada arista histórica, el motor comprueba su ID y sus extremos frente a la pareja correspondiente de nodos del historial. También comprueba la raíz, la posición actual y la forma de las listas del historial.

Supongamos que un destino posterior cambia el ID de la arista de envío de `101` a `111`. El nodo actual `20` sigue existiendo y la siguiente arista `201` es válida, pero el historial guardado contiene `101`. Una política que propone solo cambiar la revisión no puede hacer válido ese recorrido antiguo en el destino.

| Intento | Resultado |
|---|---|
| `choose()` con el destino `1.1.0` revisado, que solo cambia el título | Devuelve la revisión actualizada y la nueva transición normal. |
| `getPayload()` o `resume()` proponiendo esa actualización del estado | Rechazo: `revision_change_requires_confirmed_transition`. |
| `choose()` con el destino que ha eliminado la arista histórica `101` | Rechazo: `revision_history_incompatible`. |
| La política reescribe contexto, posición, historial o tiempos al cambiar las versiones | Rechazo: `revision_resolution_changed_state`. |

Estos motivos acompañan a `EK-GRAPH-060`. Conserva la sesión guardada original y ofrece una recuperación deliberada, como continuar con el grafo que has retenido. Un cambio que exija reasignar nodos, reescribir contexto o reconstruir el historial necesita un proceso de migración separado, diseñado por tu aplicación. Este contrato de política no lo realiza. [Migraciones de grafos y rollback](https://docs.execkernel.org/es/state/migrations-rollback/) transforma definiciones de grafos; no migra registros de sesiones activas.

## La compatibilidad de carga se comprueba por separado

Antes de cualquiera de estas decisiones sobre una sesión, un loader comprueba las versiones declaradas en el grafo. Esa comprobación responde a si la definición satisface las reglas de compatibilidad de formatos configuradas. No decide si una sesión existente concreta puede cambiar de revisión.

Los loaders del core utilizan un `engineVersion` declarado y un `CompatibilityMode`. Su configuración predeterminada es `1.0.0` y `LOOSE`. La diferencia entre modos es:

| Declaración o resultado de la matriz | `LOOSE` | `STRICT` |
|---|---|---|
| Falta la versión de grafo, DSL o schema | Puede cargarse sin esa declaración. | Se rechaza. |
| Compatibilidad del modelo marcada como `warning` | Se carga con una advertencia de validación. | Se rechaza. |
| Compatibilidad del modelo marcada como `incompatible` | Se rechaza. | Se rechaza. |
| La versión mayor numérica del grafo difiere de la del motor configurado | Se rechaza. | Se rechaza. |

La matriz `engine_model` incorporada tiene filas para las versiones mayores de motor `1`, `2` y `3`; no tiene una fila para `0`. Por ello, configurar `engineVersion: '0.2.0'` no establece soporte para el modelo `1.0`: esa combinación declarada se rechaza. La versión de compatibilidad del loader y la versión del paquete instalado no deben confundirse.

Las definiciones de esta guía utilizan versiones de grafo `1.0.0` y `1.1.0`, DSL/schema `1.0` y la configuración de compatibilidad predeterminada del loader. Demuestran ese contrato configurado, sin afirmar que el paquete instalado sea la versión `1.0.0`. Consulta la [Matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/) para las declaraciones completas y su alcance.

Por último, dos valores de versión legados ausentes en sesión y grafo pueden coincidir sin inventar una versión. Si solo una de las partes declara la revisión de grafo o DSL, el runtime detecta una diferencia. Un modo de carga permisivo no elimina esa comprobación de sesión.
