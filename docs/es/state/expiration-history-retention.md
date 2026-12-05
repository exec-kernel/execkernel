---
title: "Caducidad de sesiones, historial y retención"
description: "Configura cuándo una sesión deja de avanzar, cuánto tiempo permanece guardada y cómo se conserva su historial."
---

Una sesión puede dejar de admitir avances y seguir guardada. También puede desaparecer del almacén sin que el motor haya evaluado una operación sobre ella. Para decidir qué verá una persona cuando vuelva a tu aplicación, conviene separar tres políticas: cuándo caduca la ejecución, cuándo se eliminan sus datos y cuánto historial se conserva dentro del estado.

El **historial** es la secuencia de identificadores de nodos visitados y aristas recorridas. Forma parte del `SessionState` y permite interpretar el camino de la sesión. La **retención** de los datos, en cambio, es la decisión de tu aplicación sobre cuánto tiempo conservar ese estado o la evidencia que haya registrado.

| Mecanismo | Qué decide | Qué puede observar tu aplicación |
| --- | --- | --- |
| Caducidad del motor | Si la sesión sigue activa en el instante de una operación. | El estado puede seguir cargándose, pero `choose()` o `resume()` rechazan su uso. |
| TTL o eliminación del almacén | Si el registro sigue disponible para recuperarlo. | `load()` puede devolver `null`; el motor ya no recibe ese estado. |
| Política del historial | Si se permite añadir más identificadores conservando los anteriores. | El siguiente avance puede rechazarse por el límite, aunque la sesión aún no haya caducado. |

## Establece los plazos del motor

`SessionExpirationPolicy` permite combinar tres límites. El motor los comprueba con el instante de la operación y las marcas temporales del estado:

| Parámetro | Desde dónde se calcula | Cuándo vence |
| --- | --- | --- |
| `ttl` | `createdAt`, el inicio de la sesión. | Al alcanzar esa edad total, en segundos. |
| `idleTtl` | `updatedAt`, la última actividad reflejada en el estado. | Al alcanzar ese tiempo de inactividad. |
| `hardExpiration` | Una fecha límite absoluta, expresada como timestamp Unix. | Al alcanzar ese instante, con independencia de la edad. |

Por ejemplo, tu aplicación puede permitir una hora de vida total, quince minutos sin avanzar y una fecha límite propia del proceso. En este fragmento, `$deadlineTimestamp` es esa fecha calculada por tu aplicación:

```php
use ExecKernel\Domain\Session\SessionExpirationPolicy;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;

$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(
        ttl: 3600,
        idleTtl: 900,
        hardExpiration: $deadlineTimestamp,
    ),
);
```

Un valor `null` deja ese límite sin configurar. Al construir el motor con `ExecKernelFactory` sin opciones de caducidad, no se activa un TTL de sesión. El parámetro sencillo `sessionTtlSeconds` configura sólo la edad total; si proporcionas una `SessionExpirationPolicy`, ésta es la política utilizada.

El instante exacto del límite ya está vencido. Si coinciden varios límites, el motivo sigue este orden: `hard_deadline`, `ttl`, `idle_timeout`. Un TTL cero caduca inmediatamente; úsalo sólo si quieres impedir que la sesión empiece activa.

El motor comprueba la política al operar sobre la sesión. No necesita que un trabajo periódico marque antes un registro como caducado. Una elección completada actualiza las marcas de actividad; consultar el payload, reanudar la pantalla o sufrir un rechazo no renueva el plazo. La vida total continúa midiéndose desde el inicio, incluso después de avanzar. Tu aplicación debe proporcionar un reloj coherente: una operación anterior a `updatedAt` se rechaza, en lugar de hacer retroceder la actividad.

## Distingue una sesión caducada de una sesión ausente

Para mostrar el resultado, retomamos el grafo de [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/): el nodo `10` ofrece una guía mediante `101` y una práctica mediante `102`, habilitada por `practiceEnabled: true`. Guardaremos ese estado de elección con un TTL del motor de 300 segundos.

Aquí el tiempo se pasa expresamente para que pueda verse la frontera; en una aplicación normal, el proveedor de tiempo del motor aporta el instante actual:

```php
$engine = (new ExecKernelFactory())->build(
    sessionExpirationPolicy: new SessionExpirationPolicy(ttl: 300),
);

$startedAt = 1700000000;
$state = $engine->start(
    $graph,
    'es',
    new \ExecKernel\Domain\Session\Context(['practiceEnabled' => true]),
    timestamp: $startedAt,
)->state;

$store->save('learning-session', $state);
```

`$graph` es el grafo cargado y `$store` un almacén del core, como los configurados en [Almacenes de sesión](https://docs.execkernel.org/es/state/session-stores/). El resultado de operar sobre ese mismo estado es:

| Acción | Instante desde el inicio | Resultado |
| --- | --- | --- |
| `resume()` | 299 segundos | Devuelve el nodo `10` y el mismo estado. |
| `getPayload()` en el nodo de elección | 300 segundos | Devuelve las dos opciones deshabilitadas, con `disabled_reason: session_expired`. |
| `choose()` o `resume()` | 300 segundos | Lanza `SessionExpiredException`: `EK-TIME-002`, motivo `ttl`. |
| `$store->load('learning-session')` | Después del rechazo | Sigue devolviendo el estado guardado, si nadie lo ha eliminado. |
| `load()` después de `delete()` | Después de la eliminación | Devuelve `null`. |

La consulta del nodo de elección permite explicar en pantalla por qué las opciones ya no están disponibles. Un terminal no tiene opciones que deshabilitar: si está caducado, `getPayload()` también rechaza devolver sus salidas.

Tu aplicación puede tratar el rechazo de reanudación como una decisión de interfaz: informar de que el plazo ha terminado y ofrecer un inicio nuevo cuando tenga sentido. El rechazo no sustituye ni borra el estado anterior. De ese modo, todavía puedes inspeccionarlo si tu política de retención lo permite.

## Configura por separado el TTL del almacén de la API

Los almacenes en memoria y SQLite de la API aceptan `ttlSeconds`. Este TTL se calcula desde la actividad del estado: el mayor valor entre `updatedAt` y `lastTransitionAt`. Debe ser un entero positivo, o `null` para dejarlo sin límite.

Por ejemplo, en una integración de la API con su snapshot ya creado:

```php
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;

$store = new InMemorySessionStore(ttlSeconds: 300);
```

El almacén comprueba el TTL al cargar y al escribir. Una carga que encuentra el registro vencido lo elimina y devuelve `null`; no se trata de un barrido programado de todos los registros. Un candidato que ya está vencido tampoco puede guardarse para renovar artificialmente la sesión.

Su frontera es distinta de la política del motor: el almacén considera vencido el registro cuando el tiempo transcurrido **supera** el TTL. Si la actividad se produjo en el segundo inicial, con `ttlSeconds: 300` la carga todavía devuelve el snapshot a los 300 segundos y lo elimina a los 301. Con un TTL del motor de 300, una operación ya se rechaza a los 300. Son dos mecanismos configurados en componentes diferentes.

Leer el registro no actualiza sus marcas de actividad. Además, una sesión que nadie vuelve a cargar puede permanecer físicamente almacenada después de vencer. Si tu aplicación necesita una eliminación en un momento determinado, debe organizar esa limpieza con su política de almacenamiento. Si necesita conservar evidencia del proceso, debe registrarla antes de eliminar el estado; [Exportación de estado y evidencia histórica](https://docs.execkernel.org/es/state/export-historical-evidence/) explica qué puede obtener de cada artefacto.

## Conserva el historial que necesita la ejecución

El motor puede utilizar visitas y aristas anteriores para evaluar reglas y proteger la navegación. Recortar ese pasado cambia la información con la que se interpreta la sesión. Por eso las políticas actuales permiten conservar el historial o rechazar una ampliación que exceda el límite.

| Política | Comportamiento |
| --- | --- |
| `HistoryOverflowPolicy::PRESERVE` | Conserva los identificadores, incluso al superar el límite incorporado de 256 elementos por lista. Es la política inicial de un motor creado con la configuración predeterminada. |
| `HistoryOverflowPolicy::REJECT` | Rechaza añadir un elemento si la lista de nodos o la de aristas superaría 256. Conserva el historial anterior. |
| `HistoryOverflowPolicy::TRUNCATE` | Es un marcador legado. Configurarlo para un historial nuevo se normaliza a `PRESERVE`; no activa un recorte. |

Para que las sesiones nuevas rechacen el exceso:

```php
use ExecKernel\Domain\Session\HistoryOverflowPolicy;

$engine = (new ExecKernelFactory())->build(
    historyOverflowPolicy: HistoryOverflowPolicy::REJECT,
);
```

La política queda en el historial creado para esa sesión. Al recuperar una sesión existente, se utiliza la política serializada en su estado; cambiar la configuración de los futuros inicios no reescribe los historiales guardados.

El siguiente fragmento aísla el límite de la colección. Los números representan entradas de ejemplo, no una navegación registrada:

```php
use ExecKernel\Domain\Engine\PerformanceBudget;
use ExecKernel\Domain\Session\History;

$history = new History(
    nodes: range(1, PerformanceBudget::HISTORY_MAX_LENGTH),
    overflowPolicy: HistoryOverflowPolicy::REJECT,
);

$nextHistory = $history->withNode(257);
```

La última llamada lanza `HistoryLimitExceededException`, con código `EK-PERF-004`: se intentaban guardar 257 entradas y se permiten 256. `$history` conserva sus 256 entradas. En una operación del motor, tu aplicación debe tratar ese rechazo sin confirmar un avance inexistente. Puede elegir `PRESERVE` si necesita caminos más largos, asumiendo el crecimiento del estado.

Al recuperar datos antiguos, un historial marcado como `truncate` que alcance el límite histórico se rechaza porque podría haber perdido visitas. Un historial legado no saturado conserva su marcador al leerse y pasa a `preserve` cuando se amplía. Esa compatibilidad de lectura no convierte el recorte en una política actual.

### Ejemplo completo

[lifecycle-policies.php](https://docs.execkernel.org/examples/state/lifecycle-policies.php) muestra la frontera de 300 segundos, el estado que sigue guardado tras caducar, su eliminación explícita y el rechazo de la entrada 257 del historial. Utiliza el [grafo learning-path.json](https://docs.execkernel.org/examples/graphs/learning-path.json). Coloca ambos en la raíz de tu proyecto, junto a `vendor/`; el programa carga `vendor/autoload.php` desde esa raíz.

El ejemplo incluye los resultados visibles en esta página y utiliza un reloj explícito para que esperar tiempo real no forme parte de la comprobación.
