---
title: "Sandboxing de reglas y límites de aislamiento"
description: "Elige un driver según su frontera real de proceso, configúralo mediante Factory y distingue un timeout comunicado de una ejecución interrumpida."
---

Un driver de sandbox es el componente que ejecuta el código PHP registrado para un handler de `custom_rule`. Elegir un driver determina dónde se ejecuta ese código, qué comprobaciones lo preceden y qué puede ocurrir cuando tarda demasiado. Un resultado de timeout, por sí solo, no indica si el código se ha interrumpido.

Retomamos el mecanismo descrito en [Evaluación de reglas personalizadas](https://docs.execkernel.org/es/execution/custom-rule-evaluation/): un grafo nombra un handler instalado; tu aplicación registra su código y aporta un driver. El motor entrega a ese driver el contexto candidato, los argumentos, la información de la arista y del nodo, los datos de presentación y el instante de evaluación. Un plugin que implementa otro tipo de regla sigue su propio contrato de extensión; configurar un driver de sandbox no envuelve todos los plugins ni los callbacks de la aplicación.

## Elige una frontera adecuada para el código que ejecutas

El contrato común es `SandboxDriverInterface::execute(string $code, array $context): SandboxResult`. Una evaluación correcta devuelve una decisión booleana en `allowed` y ningún `errorCode`. Una evaluación fallida devuelve un código de error; tu aplicación no debe tratarlo como una decisión normal de negocio.

| Driver o modalidad | Dónde se ejecuta la regla | Cómo funciona el límite de tiempo | Qué siguen aportando tu aplicación y su entorno |
| --- | --- | --- | --- |
| `FiberTimeoutDriver` | En el proceso PHP de la aplicación, mediante evaluación de código con comprobaciones de tokens e invocaciones. Timeout predeterminado: 50 ms. | Comprueba el tiempo transcurrido después de que termine la ejecución. No puede detener una ejecución PHP arbitraria mientras sigue en curso. | Código de confianza y acotado. Esta modalidad no aporta aislamiento de proceso, memoria ni red a nivel del sistema operativo. |
| `PHPDisabledFunctionsDriver` | En un proceso PHP CLI separado, con comprobación de tokens, funciones deshabilitadas configuradas, un límite de memoria PHP y `open_basedir` restringido a un directorio temporal. Valores predeterminados: 50 ms y `16M`. | El padre supervisa el tiempo transcurrido y termina el proceso supervisado cuando se supera el plazo. | Un ejecutable PHP CLI utilizable, creación de procesos y un directorio temporal base escribible. Los privilegios del proceso y los controles adicionales del sistema operativo corresponden al despliegue. |
| `DockerIsolatedDriver(command: …)` | En un comando aportado por tu aplicación. Ese comando puede lanzar un contenedor u otro worker aislado. Timeout predeterminado: 200 ms. | El mismo transporte de procesos acotado supervisa el comando. | El lanzador de confianza crea y configura el aislamiento y se ocupa de limpiar contenedores y procesos descendientes. El driver no invoca Docker automáticamente. |
| `DockerIsolatedDriver(executor: …)` | En un callable dentro del proceso de la aplicación. | Comprueba el tiempo transcurrido después de que el callable termine. | La implementación del callable debe aportar cualquier aislamiento real. Su nombre no convierte ese callable en un contenedor. |

Para un handler pequeño escrito y controlado por tu aplicación, la modalidad dentro del proceso puede evitar el coste de arrancar otro proceso. Elige el subproceso PHP cuando su proceso separado y sus restricciones PHP respondan a la necesidad, y comprueba la operación completa del motor frente a sus presupuestos de rendimiento. Utiliza la modalidad de comando cuando tu integración ya aporte un lanzador con los controles necesarios del sistema operativo y la gestión de su ciclo de vida.

![Fiber evalúa dentro del proceso de la aplicación. El driver PHP supervisa un proceso hijo PHP separado mediante pipes. La modalidad command de DockerIsolatedDriver delega la frontera del worker y su limpieza en un lanzador de confianza aportado por tu aplicación.](../../assets/production/cards-08/sandbox-boundaries-es.svg)

Las comprobaciones de tokens de los drivers Fiber y PHP incorporados restringen el código a las operaciones de regla admitidas. Rechazan, entre otras construcciones, llamadas a funciones prohibidas, llamadas dinámicas, inclusiones y creación de objetos. No demuestran que un PHP hostil arbitrario sea seguro. La implementación Fiber sigue evaluando dentro del mismo proceso; reconocer algunas formas evidentes de bucle infinito no permite interrumpir otros bucles mientras se ejecutan.

## Observa la diferencia entre detectar e interrumpir

Una comparación controlada permite ver el límite temporal sin ejecutar código hostil. Las dos modalidades siguientes reciben el mismo bucle aritmético finito y de confianza, sin archivos, acceso a red, esperas ni trabajo lanzado en otros procesos:

```php
$code = <<<'PHP'
$total = 0;
for ($i = 0; $i < 30000000; ++$i) {
    $total = ($total + $i) % 97;
}
return $total >= 0;
PHP;
```

El bucle realiza deliberadamente más trabajo del que debería hacer una regla pequeña. Finalmente devuelve un booleano. La comparación concede a cada driver un plazo de 50 ms y lo llama directamente:

```php
$result = $driver->execute($code, ['context' => []]);
```

Esta llamada examina el comportamiento del driver. No pasa por los presupuestos separados de reglas y navegación del motor.

El programa completo [sandbox-comparison.php](https://docs.execkernel.org/examples/production/sandbox-comparison.php) construye ambos drivers reales, mide el tiempo alrededor de cada llamada y comprueba que se hayan retirado los archivos temporales del driver PHP. En una ejecución con PHP CLI y un límite de una CPU en el contenedor devolvió:

```text
{"mode":"fiber","budget_ms":50,"allowed":false,"error_code":"SANDBOX_TIMEOUT","elapsed_ms":162.2}
{"mode":"php_process","budget_ms":50,"allowed":false,"error_code":"SANDBOX_TIMEOUT","elapsed_ms":51.2}
{"temporary_files_remaining":0}
```

El estado es el mismo; los mecanismos son distintos. Fiber terminó el bucle finito y después descartó el booleano porque el tiempo transcurrido superaba su límite. La llamada PHP terminó cerca de su plazo. En esa vía de timeout, el padre termina el proceso supervisado en lugar de esperar al resultado booleano de la regla.

Estas cifras describen esa ejecución, no una latencia prometida ni un benchmark. El arranque, la planificación de procesos y la limpieza influyen en el tiempo transcurrido; otra máquina puede terminar el bucle antes. La distinción útil es dónde se realiza la supervisión: una comprobación al volver observa trabajo ya realizado; un supervisor externo puede detener el proceso que gestiona. Un timeout del driver no puede deshacer efectos externos que ya hayan ocurrido.

La descarga se ejecuta con `php sandbox-comparison.php` junto al `vendor/autoload.php` de tu aplicación existente. Utiliza un directorio temporal privado y una carga finita. Mantén también acotados tus propios experimentos de tiempo.

## Conecta un driver con la ejecución real de la regla

Para configurar el driver de subproceso, aporta sus opciones de constructor y pásalo a `ExecKernelFactory::build()`. El ejemplo siguiente registra un handler llamado `minimum_reviews`: la publicación se permite cuando la aplicación aporta al menos el número configurado de revisiones completadas.

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Sandbox\PHPDisabledFunctionsDriver;

$driver = new PHPDisabledFunctionsDriver(
    timeoutMs: 200,
    memoryLimit: '16M',
    phpBinary: PHP_BINARY,
);
$engine = (new ExecKernelFactory())->build(
    customRules: [
        'minimum_reviews' => 'return $api->context->get("reviewCount", 0) >= $args["minimum"];',
    ],
    sandboxDriver: $driver,
);
```

`phpBinary` debe identificar el ejecutable PHP CLI. El programa descargable utiliza `PHP_BINARY` porque se ejecuta con PHP CLI. El timeout abarca la operación supervisada del subproceso, incluidos arranque y comunicación; `memoryLimit` se pasa al intérprete PHP hijo. El argumento opcional `openBasedir` del constructor selecciona la base escribible bajo la que el driver crea su directorio temporal privado. El `open_basedir` efectivo del hijo se limita a ese directorio de cada llamada.

El grafo se refiere por su nombre al handler registrado:

```json
{
    "edge_id": 10,
    "rule": "custom_rule",
    "params": {
        "handler": "minimum_reviews",
        "args": {"minimum": 2}
    }
}
```

En el ejemplo completo, la arista `10` va del nodo de revisión `1` al terminal `2`. `ArrayGraphLoader` también recibe `allowedCustomHandlers: ['minimum_reviews']`. La lista de admisión permite el nombre durante la carga; el registro en la factory aporta su código; el driver lo ejecuta. Son tres responsabilidades distintas.

El handler lee `reviewCount` del contexto candidato y `minimum` de sus argumentos. Devuelve `true` o `false` y no imprime nada. Los drivers incorporados tratan una salida impresa o un retorno que no sea booleano, incluido el entero `1`, como un retorno inválido. Registrar el código sin `sandboxDriver` no selecciona un driver automáticamente.

## Ten en cuenta el presupuesto de rendimiento del motor

Que un driver termine dentro de su plazo no significa que haya satisfecho los límites del motor. Como se explica en [Presupuestos de ejecución y circuit breakers](https://docs.execkernel.org/es/execution/budgets-circuit-breakers/), el motor mide por separado la evaluación y la navegación. En esta versión, `PerformanceBudget::CUSTOM_RULE_MAX_MS` tiene un valor fijo de **2 ms**; el presupuesto general de evaluación de una regla es de **50 ms**.

El arranque del proceso y la comunicación forman parte del tiempo que observa el motor. Cambiar el timeout del driver de 50 a 200 ms no aumenta esos presupuestos. Factory no tiene un parámetro para ampliar el presupuesto fijo de una regla personalizada.

El programa completo [sandbox-engine.php](https://docs.execkernel.org/examples/production/sandbox-engine.php) ejecuta el ejemplo de revisión con el cronómetro habitual del motor. Acepta `fiber` o `php` como modalidad:

```sh
php sandbox-engine.php fiber
php sandbox-engine.php php
```

La ejecución Fiber con `reviewCount: 2` produjo:

```json
{
    "mode": "fiber",
    "preview": "pending",
    "current_node": 2,
    "result_type": "terminal"
}
```

La vista previa está pendiente porque una consulta normal aplaza la ejecución de un handler personalizado. Elegir la arista ejecuta el handler y, en esta medición, produce el resultado terminal.

La ejecución con proceso PHP produjo:

```json
{
    "mode": "php",
    "preview": "pending",
    "error_code": "EK-PERF-002",
    "exception": "UserRuleTooSlowException",
    "state_changed": false
}
```

El subproceso terminó, pero la evaluación medida superó los 2 ms. El motor rechazó la operación y el estado original no cambió. El error es `EK-PERF-002`, no el `SANDBOX_TIMEOUT` del driver.

Esta consecuencia forma parte de la elección de integración. Mide la ejecución real del driver en el entorno donde funcione la aplicación. Si una frontera de proceso necesaria no puede cumplir el presupuesto fijo, aumentar el timeout del driver no hace viable esta vía de `custom_rule`. Tu aplicación puede obtener una decisión externa mediante un servicio de confianza antes de llamar al motor, validar ese resultado y aportar el hecho resultante como contexto para una condición incorporada. Eso cambia dónde y cuándo se toma la decisión; exige que tu aplicación controle la autoridad y la vigencia de ese dato. Una regla de plugin también necesita su propio diseño de ejecución y sigue sujeta a los presupuestos del motor que le correspondan.

## Define el contrato del lanzador externo

`DockerIsolatedDriver` es un transporte hacia un componente de ejecución de confianza. En la modalidad de comando escribe un objeto JSON con `code` y `context` en la entrada estándar del comando, y después lee un objeto JSON de su salida estándar.

Este es un fragmento de configuración para un lanzador que tu aplicación ya ha instalado. `$launcherPath` es una ruta de ejecutable de confianza procedente de la configuración de la aplicación, no una ruta aceptada desde una petición. `$launcherWorkingDirectory` es el directorio de confianza en el que debe ejecutarse ese lanzador:

```php
use ExecKernel\Infrastructure\Sandbox\DockerIsolatedDriver;

$driver = new DockerIsolatedDriver(
    command: [$launcherPath],
    timeoutMs: 200,
    workingDirectory: $launcherWorkingDirectory,
    env: [],
);
```

El comando debe consumir la entrada, ejecutar la evaluación con los controles previstos y emitir un resultado como este:

```json
{"allowed":true,"errorCode":null}
```

Una decisión negativa normal es `{"allowed":false,"errorCode":null}`. Un fallo de ejecución lleva un código de error admitido y no debe permitir la elección.

El transporte limita la entrada declarativa a 1 MiB y la suma de las salidas estándar y de error del subproceso a 64 KiB. Utiliza el entorno explícito más un `PATH` predeterminado, en lugar de heredar implícitamente el entorno de la aplicación. Para aceptar el resultado del comando exige un código de salida cero, stderr vacío o compuesto solo por espacios en blanco y un objeto JSON válido; se rechazan las claves JSON duplicadas.

Estas comprobaciones validan el transporte y los resultados. El lanzador se encarga de los permisos del worker, los archivos accesibles, el acceso a red y los controles de recursos. También se encarga de limpiar los descendientes o contenedores: el transporte termina el proceso que supervisa, no un árbol de procesos arbitrario ni un contenedor identificado por otra vía. Un `command` que funciona no demuestra por sí solo esas garantías de aislamiento.

La opción `executor` del constructor es distinta: invoca un callable y normaliza el array o `SandboxResult` que devuelve. Si se aportan tanto `executor` como `command`, tiene prioridad la vía del callable. Comprobar el tiempo después de que termine ese callable tiene la misma limitación que otras comprobaciones dentro del proceso: no detiene el callable mientras se ejecuta.

## Gestiona un fallo sin tratarlo como un «false»

En la frontera del driver, estos son los resultados relevantes:

| Resultado del driver | Significado | Conversión habitual mediante `custom_rule` |
| --- | --- | --- |
| `allowed: true`, sin error | El predicado permite la arista. | El motor continúa con las comprobaciones restantes. |
| `allowed: false`, sin error | El predicado rechaza la arista de forma normal. | Una condición bloqueada, que finalmente produce `ForbiddenEdgeException` con `EK-SEC-NAV-002`. |
| `SANDBOX_INVALID_RETURN` | El handler o el lanzador no produjo el resultado requerido. | `SandboxInvalidReturnException`, `EK-RULE-022`. |
| `SANDBOX_TIMEOUT`, `SANDBOX_SECURITY_VIOLATION` o `SANDBOX_RUNTIME_ERROR` | La ejecución falló en lugar de devolver una decisión de negocio. | `SandboxRuntimeException`, `EK-RULE-021`. |
| `SANDBOX_INTERNAL_FAILURE` o ausencia de driver configurado | El componente de ejecución no está disponible o ha fallado internamente. | `SandboxDriverUnavailableException`, `EK-FATAL-003`. |

El motor comprueba los presupuestos de tiempo tanto al finalizar una evaluación correcta como al terminar una fallida. Por tanto, una excepción de presupuesto puede tener prioridad sobre el error del driver; la tabla de resultados directos no promete que todas las llamadas al motor expongan exactamente ese mismo error.

Conserva el estado de sesión conocido ante un rechazo local definitivo y ofrece una respuesta de error técnico adecuada cuando la evaluación haya fallado. No reintentes un handler que ha agotado su tiempo cambiando silenciosamente a una modalidad con menos aislamiento. El propio driver PHP no recurre a la ejecución dentro del proceso cuando no puede arrancar su subproceso.

Por último, envía solo los datos que la regla necesita. El sandbox recibe el contexto candidato de la sesión; no es un almacén de secretos y el contrato del driver no elimina automáticamente los campos sensibles. [Políticas de seguridad y gestión de credenciales](https://docs.execkernel.org/es/production/security-credentials/) muestra cómo tu aplicación conserva las credenciales en la configuración y restringe el contexto admitido antes de ejecutar una regla.
