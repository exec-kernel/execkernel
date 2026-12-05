---
title: "Integrar el motor · Factory y Facade"
description: "Compón el motor PHP y un loader de grafos, conserva el estado en tu aplicación y convierte cada resultado en la siguiente pantalla."
---

Integrar ExecKernel directamente consiste en ejecutar una decisión del grafo dentro del proceso PHP de tu aplicación. Tu servicio aporta el grafo y los datos de la sesión; el motor devuelve el siguiente estado y un **payload**, los datos que tu aplicación utiliza para presentar el paso actual o su resultado.

Dos clases simplifican esta integración. `ExecKernelFactory` construye un motor con componentes de ejecución compatibles. `ExecKernelFacade` combina ese motor con un loader de grafos, de modo que tu servicio puede iniciar o continuar un grafo mediante su código. Tu aplicación sigue decidiendo dónde guardar el estado de la sesión y cómo convertir el resultado en una respuesta.

Esta guía presupone que ExecKernel ya está disponible mediante el autoloader de tu aplicación; encontrarás la preparación en [Instalación y requisitos](https://docs.execkernel.org/es/getting-started/installation/).

## Decide qué responsabilidades tendrá tu servicio

Factory y Facade intervienen en momentos distintos. Utilizas la factory al componer los servicios de tu aplicación. Llamas a la fachada cuando atiendes un inicio, una elección o el regreso a una sesión existente.

| Componente | Qué hace | Qué aporta tu aplicación |
| --- | --- | --- |
| `ExecKernelFactory` | Conecta el evaluador, el navegador, el constructor de payloads y el dispatcher de eventos compartido; devuelve un motor `ExecKernel`. | Dependencias opcionales, como reglas propias, un reloj, un puente de eventos, logging o políticas de sesión. |
| `ExecKernelFacade` | Carga un grafo, resuelve su idioma predeterminado y llama al motor; devuelve un `EngineResult`. | El motor configurado, un `GraphLoaderInterface` y, al continuar, el `SessionState` existente. |
| El servicio de tu aplicación | Asocia el estado a un ID de sesión, lo guarda y lo recupera, y prepara una vista u otra respuesta de la aplicación. | Un almacén, la comprobación de pertenencia de las sesiones y la lógica de respuesta que necesita tu aplicación. |

![Tu aplicación llama a Facade, recibe estado y payload, y guarda o carga el estado de sesión por separado. Facade utiliza un loader de grafos y el motor creado por Factory. Facade no contiene un almacén.](../../assets/integration/cards-07/direct-composition-es.svg)

Esta composición resulta útil cuando tu aplicación ya tiene un lugar donde coordinar el estado y las respuestas. Si quieres que un adaptador gestione los IDs de sesión, el guardado y los tipos de respuesta del SDK, utiliza el [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/).

También puedes llamar directamente al motor que devuelve la factory. Elige ese nivel cuando una operación necesite un idioma de presentación explícito, actualizaciones de contexto durante una elección, un ID de sesión para correlacionar la ejecución o eventos de ejecución diferidos. Las firmas más reducidas de la fachada no exponen esas opciones.

## Conecta el motor y el loader de grafos

El motor es independiente del lugar donde guardes las definiciones. Un loader convierte un identificador en el `Graph` que necesita el motor. Aquí, `LocalGraphLoader` busca las definiciones en un directorio controlado por tu aplicación:

```php
use ExecKernel\Application\ExecKernelFacade;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$engine = (new ExecKernelFactory())->build();
$loader = new LocalGraphLoader(basePath: __DIR__ . '/graphs');
$facade = new ExecKernelFacade($engine, $loader);

$sessions = new FilesystemSessionStore(__DIR__ . '/var/sessions');
```

Retomaremos el ejemplo de elección de aprendizaje presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Empieza en el nodo `10`: el edge `101` selecciona una guía de lectura y llega al terminal `20`; el edge `102` selecciona la práctica y llega al terminal `30`. La práctica requiere `practiceEnabled: true`. La [definición completa](https://docs.execkernel.org/examples/graphs/learning-path.json) incluye datos de presentación en inglés y español.

El grafo declara `default_lang: en`, por lo que los ejemplos de la fachada devuelven los textos de presentación en inglés.

Con este loader, `learning-path` se resuelve como `graphs/learning-path.json`; el `graph_code` de la definición debe coincidir con ese código. Mantén el identificador del grafo bajo el control de tu aplicación: el mismo loader también puede aceptar una ruta directa a un archivo. El argumento `graphRepository` del constructor permite aportar definiciones como arrays; los archivos tienen prioridad cuando se encuentra uno que coincide.

El almacén es una dependencia separada de tu servicio. Recibe el estado que devuelve el motor; no se pasa a la fachada. Utiliza un directorio persistente fuera del directorio público del servidor web si otra petición debe recuperar la sesión.

Los argumentos con nombre opcionales de Factory configuran responsabilidades de ejecución. Por ejemplo, `eventBridge` conecta el tratamiento de eventos, `customRules` registra clases de reglas y `timeProvider` aporta el reloj. Esos colaboradores necesitan su propia configuración en la aplicación. Crear una factory no descubre un directorio de grafos, crea un almacén ni conecta automáticamente tus servicios de negocio.

## Inicia una decisión y conserva su estado

Una operación de inicio crea el progreso de una sesión a partir de la raíz declarada en el grafo. El contexto inicial contiene los datos que tu aplicación quiere que el motor utilice para evaluar las opciones.

El servicio descargable que encontrarás al final recibe un booleano que tu aplicación ya ha obtenido de sus propios datos. Su método de inicio realiza tres acciones distintas:

```php
public function start(bool $practiceEnabled): array
{
    $result = $this->facade->start('learning-path', [
        'practiceEnabled' => $practiceEnabled,
    ]);
    $sessionId = bin2hex(random_bytes(16));
    $this->save($sessionId, $result);

    return $this->present($sessionId, $result);
}
```

Primero, `start()` carga el grafo y evalúa la pantalla inicial. El `EngineResult` devuelto contiene `state`, un `SessionState` del core con el nodo actual, el contexto y el historial, y `payload`, un array que describe la pantalla. El estado es lo que debe conservarse; el payload es lo que tu aplicación presenta en ese momento.

Después, el servicio crea un ID de sesión de la aplicación y guarda el estado con ese ID. El `SessionState` del core no contiene esta clave de almacenamiento. Tu aplicación conserva la relación entre la persona autenticada y el ID para que una petición posterior pueda recuperar la sesión correcta.

Por último, `present()` convierte el resultado en el modelo de vista de tu aplicación. Mantener esa transformación en el servicio permite que un controlador devuelva JSON, renderice una plantilla o elija otra respuesta sin exponer todo el estado persistido.

El helper privado `save()` comprueba que el almacén confirma el estado solicitado:

```php
$saved = $this->sessions->save($sessionId, $result->state);

if (!$saved->persisted || $saved->state->toArray() !== $result->state->toArray()) {
    throw new RuntimeException('The session store did not confirm the requested state.');
}
```

Este servicio sólo devuelve una pantalla de éxito después de esa comprobación. La diferencia entre un resultado calculado y un guardado confirmado se desarrolla en [Almacenes de sesión y modos de persistencia](https://docs.execkernel.org/es/state/session-stores/).

## Convierte el payload en una pantalla

Un payload de nodo contiene los textos de presentación y los edges salientes. El ID del edge es el valor que envía tu aplicación cuando la persona elige una opción; su etiqueta es el texto que muestras.

Este extracto de `present()` prepara las opciones para una plantilla o una respuesta JSON:

```php
$payload = $result->payload;
$choices = [];

foreach ($payload['edges'] as $edge) {
    $choices[] = [
        'edgeId' => $edge['id'],
        'label' => $edge['labels'][0]['text'] ?? 'Continue',
        'enabled' => $edge['enabled'],
        'availability' => $edge['availability'],
    ];
}
```

Con `practiceEnabled: false`, el título es «How would you like to learn?» y la aplicación puede representar estos controles:

| Etiqueta | ID de edge enviado | Presentación |
| --- | --- | --- |
| Read the guide | `101` | Habilitada; la disponibilidad es `available`. |
| Practise in the browser | `102` | Deshabilitada; la disponibilidad es `blocked`. |

La disponibilidad describe la observación del motor para ese payload. Algunos grafos pueden devolver `pending` con `enabled: true`, lo que indica que la evaluación se ha aplazado. Incluso una opción disponible vuelve a comprobarse al elegirla. Envía el ID del edge al motor en lugar de decidir el siguiente nodo en el controlador.

Un payload terminal cambia lo que presenta la aplicación. Contiene `outputs` en lugar de `edges`. En este grafo, seleccionar la guía devuelve una salida de contenido, «Read the guide at your own pace.», y una salida de URL para `https://example.org/learning/guide`. Seleccionar la práctica devuelve un destino de redirección.

El servicio completo adapta esos tipos de salida a los campos `paragraphs`, `links` y `redirect`. Son campos de la vista de la aplicación, no campos adicionales de ExecKernel. Una salida de contenido aporta texto para la plantilla; una salida de URL aporta un enlace; una salida de redirección aporta un destino que puede utilizar el controlador. ExecKernel no envía una redirección HTTP ni abre un navegador. Tu código de presentación escapa los textos y aplica la política de destinos de tu aplicación.

## Continúa desde el estado guardado

Una petición posterior necesita el ID de sesión y el ID del edge elegido. Antes de llamar al servicio, tu aplicación comprueba que la sesión pertenece a la persona que realiza la petición. El servicio carga su estado guardado y se lo entrega a la fachada:

```php
public function choose(string $sessionId, int $edgeId): array
{
    $state = $this->load($sessionId);
    try {
        $result = $this->facade->next($state->graphCode, $state, $edgeId);
    } catch (ForbiddenEdgeException) {
        $view = $this->resume($sessionId);
        $view['notice'] = 'This option is unavailable. Choose another option.';
        return $view;
    }

    $this->save($sessionId, $result);

    return $this->present($sessionId, $result);
}
```

En el archivo completo, `load()` llama al almacén y lanza `SessionNotFoundException` cuando el ID no tiene un estado guardado. `ForbiddenEdgeException` es la excepción del core importada desde `ExecKernel\Exception`.

Cuando se acepta la elección de la guía, `next()` devuelve un nuevo estado en el nodo `20` con el edge `101` en el historial. El servicio guarda ese estado antes de presentar la guía. No construye el siguiente estado a partir de los campos del formulario.

Si una interfaz desactualizada envía la práctica mientras `practiceEnabled` es falso, el motor lanza `ForbiddenEdgeException`. Ningún estado nuevo llega al `save()` de este servicio. El manejador vuelve a cargar la sesión existente, reconstruye su pantalla y añade un mensaje de la aplicación. Los demás fallos se propagan para que tu aplicación los trate según su causa; un fallo de almacenamiento no se presenta como una opción no disponible.

Para volver a mostrar una sesión sin enviar una elección, el servicio utiliza:

```php
$state = $this->load($sessionId);
$result = $this->facade->resume($state->graphCode, $state);
```

`resume()` recibe un estado existente y devuelve un `EngineResult` para él; no consulta el almacén ni elige otro edge. Sigue comprobando requisitos de ejecución, como la compatibilidad del grafo y la validez de la sesión. Al llamar directamente al motor, `getPayload($graph, $state, $lang)` produce únicamente el array de presentación. Ese método también necesita que tu aplicación ya disponga del grafo y del estado.

La fachada utiliza el `default_lang` del grafo en start, next y resume. Una clave de contexto llamada `lang` no selecciona el idioma de presentación. En esta definición, las respuestas de la fachada están en inglés. Utiliza un idioma explícito con el motor, o los argumentos de idioma del SDK local, cuando cada persona deba recibir un idioma diferente.

## Coordina la persistencia y los efectos

El ejemplo no instala listeners que realicen trabajo externo y presupone que las peticiones de una misma sesión se atienden de forma secuencial. Estas condiciones permiten utilizar su secuencia de guardar y presentar sin atribuir a la fachada una transacción que no proporciona.

Las llamadas de Facade utilizan la entrega normal de eventos del motor: los eventos de ejecución se publican antes de que la llamada retorne. Guardar `$result->state` después no puede deshacer un listener que ya haya enviado un mensaje o modificado otro sistema.

Cuando los eventos de ejecución de una operación aceptada deban esperar a la confirmación del guardado, llama directamente al motor con `deferEvents: true`. Confirma el resultado del almacén y después publica `$result->eventBatch`; descarta el lote si el guardado falla. El adaptador del SDK local ya coordina ese orden. Los eventos diferidos no convierten la ejecución de reglas y el almacenamiento en una única transacción, ni hacen que los efectos externos ocurran exactamente una vez. Conecta esos efectos con el mecanismo de idempotencia o entrega persistente de tu aplicación. [Eventos y listeners](https://docs.execkernel.org/es/extending/events-listeners/) explica el lado de los eventos en esta relación.

La persistencia tampoco serializa por sí sola las peticiones concurrentes. `FilesystemSessionStore` escribe archivos de estado, pero no compara el estado leído por dos peticiones simultáneas antes de guardar. Para elecciones concurrentes, selecciona el almacén y la estrategia de coordinación descritos en [Concurrencia y revisiones de sesión](https://docs.execkernel.org/es/state/concurrency-revisions/). En particular, añadir un bloqueo al motor no puede incluir en él el guardado que la aplicación hace después de llamar a la fachada.

## Servicio de aplicación completo

Descarga [direct-learning-service.php](https://docs.execkernel.org/examples/integration/direct-learning-service.php) y el [grafo learning-path](https://docs.execkernel.org/examples/graphs/learning-path.json). El archivo PHP contiene la composición completa, la carga y el guardado del estado, la recuperación tras una elección rechazada y la adaptación de la vista explicadas arriba.

Coloca el servicio junto al `vendor/autoload.php` de tu aplicación y conserva el grafo como `graphs/learning-path.json`. Tu aplicación puede incluir el archivo y construir el servicio con sus propios directorios:

```php
require __DIR__ . '/direct-learning-service.php';

$service = DirectLearningService::fromDirectories(
    __DIR__ . '/graphs',
    __DIR__ . '/var/sessions',
);
$view = $service->start(practiceEnabled: false);
```

Llama a `choose($sessionId, $edgeId)` para una elección recibida y a `resume($sessionId)` para volver a abrir la pantalla. El servicio devuelve un modelo de vista; tu controlador se encarga de la respuesta efectiva y de la relación entre la sesión y su usuario.

El archivo también incluye una demostración ejecutable opcional:

```sh
php direct-learning-service.php ./graphs ./var/sessions
```

Imprime la pantalla inicial de elección, esa misma pantalla con un aviso de práctica rechazada, la guía seleccionada y la guía recuperada mediante una nueva instancia del servicio. La sesión guardada sigue disponible cuando termina el programa. Leer esas operaciones en el servicio basta para comprender la integración; ejecutarlas permite comprobar el mismo comportamiento de la aplicación.
