---
title: "SDK PHP local"
description: "Conecta una aplicación PHP al motor local y a un almacén de sesiones, utiliza respuestas tipadas y recupera la pantalla actual tras una elección rechazada."
---

El SDK PHP local conecta las operaciones de sesión de tu aplicación con un motor ExecKernel que se ejecuta en el mismo proceso PHP. Tu aplicación inicia una sesión, envía una elección o solicita la pantalla actual. El adaptador local del SDK carga el grafo, recupera el estado guardado cuando corresponde, llama al motor y confirma el guardado antes de devolver un inicio o una elección aceptados.

El cliente presenta esos resultados como objetos PHP. Así, tu aplicación trabaja con un ID de sesión y payloads tipados mientras el adaptador coordina el motor y el almacén. Tu aplicación sigue eligiendo el almacén, autorizando el acceso a cada sesión y decidiendo cómo presentar la respuesta.

Esta guía presupone que la integración PHP local ya está disponible mediante tu autoloader; encontrarás la preparación en [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/).

## Configura el cliente, el adaptador y el almacén

La integración local separa tres responsabilidades:

| Componente | Responsabilidad |
| --- | --- |
| `ExecKernelLocalClient` | Ofrece operaciones de sesión, convierte los arrays recibidos en DTOs del SDK y expone excepciones del SDK. Un DTO es un objeto tipado que contiene datos de respuesta. |
| `ExecKernelLocalAdapter` | Implementa el contrato `LocalEngineInterface` del cliente mediante el motor PHP real, un loader de grafos y un almacén de sesiones. |
| `SessionStoreInterface` | Guarda, carga y elimina objetos `SessionState` del core. Son los estados persistidos del motor, no los DTOs del SDK que recibe tu aplicación. |

Para guardar grafos y sesiones en directorios, el bootstrap compone el adaptador estándar:

```php
use ExecKernel\Bootstrap\ExecKernelLocalBootstrap;
use ExecKernel\Client\ExecKernelLocalClient;

$adapter = ExecKernelLocalBootstrap::fromFilesystem(
    graphDirectory: __DIR__ . '/graphs',
    sessionDirectory: __DIR__ . '/var/sessions',
);
$client = new ExecKernelLocalClient($adapter);
```

`fromFilesystem()` devuelve un `ExecKernelLocalAdapter`. Al envolverlo en `ExecKernelLocalClient` obtienes respuestas tipadas. El constructor del cliente espera un `LocalEngineInterface`; el motor `ExecKernel` del core no es ese contrato.

El bootstrap crea un motor mediante la factory, un `LocalGraphLoader` y un `FilesystemSessionStore`.

Retomaremos el grafo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). En el nodo `10`, el edge `101` selecciona una guía de lectura y llega al terminal `20`. El edge `102` selecciona la práctica y llega al terminal `30`, siempre que `practiceEnabled` sea verdadero. La [definición completa del grafo](https://docs.execkernel.org/examples/graphs/learning-path.json) contiene textos en inglés y español.

Un código de grafo como `learning-path` se resuelve como `graphs/learning-path.json`. Mantén ese código bajo el control de la aplicación: el loader también acepta rutas a archivos. Su argumento opcional `graphRepository` aporta definiciones en arrays cuando no se encuentra un archivo que coincida.

El directorio de sesiones debe permitir la escritura y ser accesible para los procesos PHP que continuarán esas sesiones. Sitúalo fuera del directorio público del servidor web y consérvalo durante el tiempo que deban poder recuperarse las sesiones. Un cliente nuevo puede utilizar el mismo estado guardado; un directorio vacío o temporal cambia esa duración.

Si tu aplicación ya dispone de un motor configurado, un loader y un almacén, construye el adaptador explícitamente. Aquí, `$engine` es tu motor del core configurado, `$loader` implementa `GraphLoaderInterface` y `$sessions` implementa el `SessionStoreInterface` del core:

```php
use ExecKernel\Client\ExecKernelLocalAdapter;

$client = new ExecKernelLocalClient(
    new ExecKernelLocalAdapter($engine, $loader, $sessions),
);
```

Éste es el punto donde aportas las dependencias de aplicación descritas en [Integrar el motor · Factory y Facade](https://docs.execkernel.org/es/integration/engine-factory-facade/). No necesitas una fachada entre el adaptador y el motor.

## Inicia una sesión y conserva su identidad

Una sesión registra el progreso de una persona por un grafo. El inicio crea ese estado, lo guarda y devuelve la primera respuesta. El parámetro de `start()` llamado `flowId` recibe el código del grafo en este ejemplo.

Tu aplicación decide si la práctica está habilitada y selecciona el idioma de presentación:

```php
$state = $client->start(
    'learning-path',
    ['practiceEnabled' => false],
    'es',
);

$sessionId = $state->sessionId;
```

El `SessionStateDTO` devuelto ofrece estos datos:

| Propiedad | Uso en tu aplicación |
| --- | --- |
| `sessionId` | Conserva este valor para continuar o recuperar la sesión. |
| `nodeId`, `isTerminal` | Identifica la posición actual y si el grafo ha llegado a un terminal. |
| `context`, `history` | Consulta el contexto y el historial de navegación devueltos. Estos arrays describen la respuesta; cambiar los datos del cliente no sustituye el almacén. |
| `payload` | Presenta la elección o el resultado terminal mediante `NodePayloadDTO` o `TerminalPayloadDTO`. El tipo general del DTO también permite `null`. |
| `lang` | Conoce el idioma utilizado para construir esta respuesta. |

Asocia `sessionId` con la sesión o el registro de la persona autenticada en tu aplicación. El almacén del grafo no decide qué usuario puede acceder a un ID. Comprueba esa relación antes de aceptar elecciones, reanudar o eliminar una sesión.

El idioma pertenece a la respuesta generada. La navegación transmite el `lang` del DTO actual, pero el `SessionState` del core no lo guarda. Conserva la preferencia de idioma de la persona en tu aplicación y pásala a `resume()` en peticiones posteriores. Con el adaptador estándar, omitirlo selecciona el idioma predeterminado del grafo; si no hay uno declarado, se utiliza el primer idioma permitido.

## Adapta el payload tipado a tu vista

Un payload de nodo describe una pantalla con opciones. El título y la descripción son propiedades del objeto; los edges siguen siendo arrays con los nombres de campo del motor.

```php
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;

$payload = $state->payload;

if ($payload instanceof NodePayloadDTO) {
    $choices = [];
    foreach ($payload->edges as $edge) {
        $choices[] = [
            'edgeId' => $edge['id'],
            'label' => $edge['labels'][0]['text'] ?? 'Continue',
            'enabled' => $edge['enabled'],
            'availability' => $edge['availability'],
        ];
    }

    $view = [
        'screen' => 'choice',
        'title' => $payload->title,
        'description' => $payload->description,
        'choices' => $choices,
    ];
}
```

Con el contexto inicial anterior, tu aplicación muestra «¿Cómo quieres aprender?», habilita «Leer la guía» y deshabilita «Practicar en el navegador». Un botón envía su `edgeId`; el controlador no envía un nodo de destino.

Conserva la información de disponibilidad al adaptar la respuesta. `available` indica que la observación actual permite la opción, `blocked` la deshabilita y `pending` deja la evaluación para la operación de elección. Un edge pendiente puede tener `enabled: true`. El motor sigue evaluando la elección enviada; el estado mostrado no es una autorización permanente.

Un payload terminal aporta salidas que utiliza tu aplicación. Este fragmento extrae el texto y los enlaces del resultado de la guía:

```php
if ($payload instanceof TerminalPayloadDTO) {
    $paragraphs = [];
    $links = [];

    foreach ($payload->outputs as $output) {
        if ($output['type'] === 'content') {
            $paragraphs[] = $output['content'];
        } elseif ($output['type'] === 'url') {
            $links[] = [
                'url' => $output['url'],
                'label' => $output['label'],
            ];
        }
    }

    $view = [
        'screen' => 'result',
        'title' => $payload->title,
        'paragraphs' => $paragraphs,
        'links' => $links,
    ];
}
```

Después de seleccionar la guía, el título es «Guía seleccionada», el párrafo es «Lee la guía a tu ritmo.» y el enlace apunta a `https://example.org/learning/guide`. El servicio completo también trata la salida `redirect` del terminal de práctica exponiendo su destino al controlador.

Estos ejemplos construyen un modelo de vista de la aplicación. Tus plantillas presentan los textos con su escape habitual y tu controlador decide si una redirección permitida debe convertirse en una respuesta HTTP. Leer una salida no la ejecuta. Si tu integración recibe un DTO con `payload === null`, trátalo como datos insuficientes para una pantalla; el servicio completo hace explícito ese caso.

## Envía una elección y recupera la pantalla actual

Cuando tu aplicación conserva el DTO devuelto por el inicio, puede navegar directamente:

```php
$next = $client->navigate($state, 101);
```

El adaptador toma el ID de sesión de ese DTO y carga el estado de referencia desde el almacén. Evalúa el edge `101` con ese estado, guarda el estado nuevo y devuelve un DTO nuevo. El objeto `$state` original sigue siendo la respuesta anterior; utiliza `$next` para presentar el resultado.

En otra petición, lo habitual es que tu aplicación conserve sólo el ID de sesión y el idioma de la persona. Recupera primero la respuesta actual:

```php
$current = $client->resume($sessionId, 'es');
$next = $client->navigate($current, 101);
```

Aquí, `resume()` carga el estado guardado y regenera su payload. El adaptador estándar no guarda durante esta operación y no se selecciona ningún edge. Las comprobaciones de ejecución todavía pueden rechazar la reanudación, por ejemplo si la sesión ya no es válida para el grafo cargado.

El cliente del SDK no tiene una operación independiente `get()` o `getPayload()`. Utiliza `resume()` cuando tu pantalla necesite una sesión y su payload; utiliza `status()` cuando baste un pequeño resumen de la posición.

Una elección también puede incluir actualizaciones de contexto:

```php
$next = $client->navigate(
    $current,
    102,
    ['practiceEnabled' => true],
);
```

Envía esa actualización sólo cuando tu aplicación haya establecido que la práctica debe estar habilitada. El adaptador pasa las actualizaciones al motor, que evalúa la elección con el contexto candidato y guarda el resultado aceptado. Pasar campos arbitrarios del formulario como este array permitiría que los datos de la petición decidieran hechos que debe controlar tu aplicación. Editar `$current->context` o importar un snapshot del cliente no es el mecanismo para actualizar el contexto persistido.

El adaptador local predeterminado construye el `Context` del core con su política estándar. Utiliza claves de texto y valores escalares, como booleanos, enteros, números decimales finitos y texto. Esa política de ejecución rechaza arrays y `null`, aunque un helper o DTO del SDK pueda representarlos. Que un builder produzca datos correctamente no demuestra que el motor los acepte; [Builders, payloads y snapshots de sesión](https://docs.execkernel.org/es/integration/builders-payloads-snapshots/) desarrolla ese límite.

## Recupérate de un rechazo conocido

Una pantalla desactualizada puede enviar la práctica aunque el contexto guardado indique que está deshabilitada. El motor rechaza esa elección con `EK-SEC-NAV-002`. El adaptador local estándar no guarda un estado nuevo para este cálculo rechazado.

Captura la clase base de las excepciones del SDK y decide según el código. En el servicio completo, `$this->present()` es la adaptación de respuesta explicada arriba:

```php
use ExecKernel\Exceptions\ExecKernelException;

try {
    $next = $this->client->navigate($state, $edgeId, $trustedContext);
} catch (ExecKernelException $error) {
    if ($error->code() !== 'EK-SEC-NAV-002') {
        throw $error;
    }

    $view = $this->present($this->client->resume($sessionId, $lang));
    $view['notice'] = 'Esta opción no está disponible. Elige otra.';
    return $view;
}
```

Para la elección de práctica bloqueada de este grafo, la recuperación devuelve el nodo `10` con la guía todavía disponible. Tu aplicación muestra el aviso junto a las opciones actualizadas. No selecciona la guía silenciosamente ni convierte el contexto rechazado en estado guardado.

La clase base es `ExecKernel\Exceptions\ExecKernelException`, con `Exceptions` en plural. Es distinta de `ExecKernel\Exception\ExecKernelException`, la del core. El mapeador del SDK local puede utilizar `ExecKernelRemoteErrorException` para este rechazo de seguridad; ese nombre de clase no significa que se haya realizado una petición HTTP. Consulta `code()`, `context()` y `hint()` para determinar qué ha ocurrido, y separa los detalles de diagnóstico del mensaje que muestras a la persona.

El rechazo de la entrada es otro caso. Por ejemplo, enviar `['practiceEnabled' => null]` durante la navegación produce `EK-SESSION-002` con la política estándar del motor y conserva el estado guardado. Corrige los datos de la aplicación antes de volver a intentarlo.

Un fallo de guardado también es diferente. El adaptador exige que el almacén confirme el mismo estado y transforma un guardado sin confirmar en `EK-SYS-002`. Un almacén podría haber confirmado la escritura internamente antes de perder su respuesta, por lo que ese error no demuestra que siga guardado el estado anterior. Recupera la sesión almacenada antes de decidir el siguiente paso y no repitas automáticamente la elección. Consulta [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) para esas decisiones.

## Utiliza la operación que responde a tu pregunta

| Operación | Datos necesarios | Valor devuelto y finalidad |
| --- | --- | --- |
| `start($flowId, $context, $lang)` | Código de grafo; contexto e idioma opcionales. | `SessionStateDTO` de una sesión nueva guardada. |
| `navigate($state, $edgeId, $context)` | Un DTO de sesión, el ID del edge elegido y actualizaciones de contexto opcionales. | Un `SessionStateDTO` nuevo después de guardar la elección aceptada. |
| `resume($sessionId, $lang)` | ID de sesión e idioma opcional. | `SessionStateDTO` con el payload actual reconstruido desde el almacén. |
| `status($sessionId)` | ID de sesión. | `SessionStatusDTO`: `currentNode`, `nodeStatus` y `logsTail`. El adaptador local estándar devuelve `active` o `terminal` y `null` como cola de logs. |
| `inspect($flowId)` | Código de grafo. | `GraphInspectionDTO` con arrays de nodos, edges y etiquetas; no inicia una sesión. |
| `destroy($sessionId)` | ID de sesión. | `true` cuando se confirma la eliminación. Con el almacén estándar, eliminar una sesión que ya no existe también tiene éxito. |

Aquí, `active` y `terminal` clasifican el nodo actual. `status()` no realiza todas las comprobaciones de una reanudación ni reconstruye una pantalla.

Después de eliminarla, `resume()` no puede recuperar esa sesión y devuelve el error `EK-SESSION-001`. El resumen de estado no contiene un payload; no puede sustituir la respuesta que necesita tu pantalla.

## Servicio completo y elección de persistencia

Descarga [local-learning-service.php](https://docs.execkernel.org/examples/integration/local-learning-service.php) y el [grafo learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json). El servicio completo compone el cliente, adapta ambos tipos de payload, trata el rechazo conocido y expone operaciones de inicio, elección, reanudación, estado y eliminación.

Coloca el archivo PHP junto al `vendor/autoload.php` de tu aplicación y el grafo en `graphs/learning-path.json`. Tu aplicación puede incluir y utilizar el servicio:

```php
require __DIR__ . '/local-learning-service.php';

$service = LocalLearningService::fromDirectories(
    __DIR__ . '/graphs',
    __DIR__ . '/var/sessions',
);
$view = $service->start(practiceEnabled: false, lang: 'es');
```

En una petición posterior, llama a `choose($sessionId, $edgeId, $lang)`. El cuarto argumento opcional aporta actualizaciones de contexto que tu aplicación ya ha validado. Utiliza `resume($sessionId, $lang)` para volver a abrir la pantalla sin elegir.

El adaptador coordina el guardado y los eventos de ejecución diferidos: los eventos de un inicio o una elección aceptados se publican después de que el almacén confirme el estado solicitado. Cuando un almacén admite escrituras condicionales mediante `ConditionalSessionStoreInterface`, el adaptador utiliza esa capacidad. El almacén de archivos utilizado aquí no la proporciona, de modo que este ejemplo presupone peticiones secuenciales por sesión. Una escritura de archivo por sí sola no evita que dos peticiones calculen a partir del mismo estado anterior.

Para sesiones utilizadas de forma concurrente, elige la estrategia de persistencia y coordinación descrita en [Almacenes de sesión y modos de persistencia](https://docs.execkernel.org/es/state/session-stores/) y [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/). Tu aplicación también sigue siendo responsable de coordinar los efectos de negocio que quedan fuera del lote de eventos de ejecución.

El archivo incluye una demostración opcional para probar el servicio completo:

```sh
php local-learning-service.php ./graphs ./var/sessions es
```

Imprime las opciones iniciales, un aviso de práctica rechazada, la guía seleccionada, la recuperación mediante un cliente nuevo, el estado terminal y la eliminación confirmada. Pasa `en` para recibir los textos del grafo en inglés. La secuencia muestra cómo responde la aplicación en cada paso; puedes incluir el servicio reutilizable sin ejecutar esa demostración.
