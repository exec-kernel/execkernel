---
title: "SDK PHP remoto"
description: "Conecta una aplicación PHP con una API de ExecKernel, convierte las respuestas de sesión en vistas y recupera la ejecución guardada en peticiones posteriores."
---

El SDK PHP remoto conecta tu aplicación PHP con una API de ExecKernel. La API carga el grafo, evalúa cada elección y guarda la sesión. Tu aplicación conserva el identificador de sesión, envía los datos de entrada y convierte el payload recibido en una pantalla o en otra acción de la aplicación.

Utiliza este cliente cuando el motor se ejecute en un servicio separado. Si tu aplicación PHP debe cargar los grafos y gestionar directamente el almacén de sesiones, utiliza el [SDK PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/). Ambas modalidades pueden devolver datos de presentación similares, pero el cliente remoto accede a la ejecución guardada mediante HTTP.

## Establecer el contrato con el servicio

Necesitas el paquete PHP en tu aplicación y una API accesible que disponga de un almacén de sesiones y del grafo necesario en su catálogo. El [inicio rápido de PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) explica la primera conexión; el [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) cubre la preparación del servicio.

La conexión tiene dos ajustes:

| Ajuste | Significado |
| --- | --- |
| `EXECKERNEL_BASE_URL` | La raíz del servicio, por ejemplo `https://api.example.org`. El SDK añade sus rutas `/execkernel/…`. |
| `EXECKERNEL_API_TOKEN` | La credencial Bearer del despliegue. Consérvala en el entorno del servidor que ejecuta este código PHP. |

El token autoriza las llamadas al servicio. El identificador de sesión selecciona una ejecución dentro de ese servicio. Asócialo al usuario o registro correspondiente de tu aplicación y comprueba el acceso en tu propio controlador de peticiones.

Para ilustrar esta separación, retomamos el grafo **learning-path** presentado en [Anatomía de un grafo](https://docs.execkernel.org/es/graphs/anatomy/). Ofrece una guía o un ejercicio en el navegador: el nodo `10` presenta las opciones, la arista `101` conduce a la guía en el nodo `20`, y la arista `102` conduce al ejercicio en el nodo `30` sólo cuando `practiceEnabled` es true. Es un ejemplo de cómo convertir datos de la aplicación en opciones disponibles.

El servicio debe tener disponible `learning-path`. Su [JSON preparado para el catálogo](https://docs.execkernel.org/examples/integration/http-learning-path.json) añade `graph_id: 7006` al grafo de ese capítulo porque el catálogo de la API independiente requiere una identidad numérica positiva. La [guía de integración HTTP](https://docs.execkernel.org/es/integration/http-api/) explica esa entrada del catálogo. La aplicación PHP remota envía el código del grafo; no necesita un loader local ni carga el JSON mediante una petición.

## Configurar el cliente y su transporte

`Config` describe la conexión. `ExecKernelHttpClient` lo utiliza para enviar peticiones y convertir las respuestas correctas en objetos PHP tipados:

```php
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;

$baseUrl = getenv('EXECKERNEL_BASE_URL');
$token = getenv('EXECKERNEL_API_TOKEN');

if (!$baseUrl || !$token) {
    throw new RuntimeException('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
}

$config = new Config(
    baseUrl: $baseUrl,
    authToken: $token,
    timeoutSeconds: 5,
);
$client = new ExecKernelHttpClient($config);
```

El transporte predeterminado, `HttpTransport`, utiliza streams de PHP y requiere `allow_url_fopen`. Aplica `timeoutSeconds` al stream; si omites el ajuste, el valor predeterminado es de 10 segundos. El cliente añade la cabecera Bearer y codifica el JSON. Los reintentos están desactivados de forma predeterminada.

Puedes proporcionar `GuzzleTransport` cuando tu aplicación utilice un cliente HTTP PSR-18. Configura los tiempos de espera en ese cliente inyectado: `GuzzleTransport` no le aplica `Config::timeoutSeconds()`.

```php
use ExecKernel\Client\GuzzleTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

$http = new Client(['timeout' => 5.0, 'connect_timeout' => 2.0]);
$factory = new HttpFactory();
$transport = new GuzzleTransport($config, $http, $factory, $factory);
$client = new ExecKernelHttpClient($config, $transport);
```

Esto sustituye el transporte del cliente anterior. Las operaciones de sesión siguen siendo las mismas. Para entender qué llamadas admiten reintentos, las excepciones de timeout y los envíos cuyo resultado es incierto, consulta [Errores del cliente, transporte y diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/); cambiar de transporte puede cambiar la clasificación de los fallos de conexión.

## Iniciar una ejecución y preparar las opciones

Tu aplicación proporciona los datos que necesita el grafo. En este caso, ha determinado que la práctica no está disponible, así que inicia la sesión con un valor booleano false:

```php
$state = $client->start(
    'learning-path',
    ['practiceEnabled' => false],
    'es',
);
$sessionId = $state->sessionId;
```

La API crea y guarda la ejecución, y el cliente devuelve un `SessionStateDTO`. Su propiedad `sessionId` contiene el identificador que debes conservar; `nodeId`, `context` e `history` describen la posición recibida. El `payload` contiene los datos que se pueden presentar en ese punto, mientras que `isTerminal` indica si el grafo ha llegado a un final.

Con la API independiente, los valores del contexto deben ser cadenas, números finitos o booleanos bajo claves de texto. Los arrays anidados, los objetos y los valores null se rechazan aunque un helper de PHP pueda representarlos. Envía los datos concretos que utiliza el grafo, como `practiceEnabled`, en lugar de una entidad completa de tu aplicación.

En el nodo `10`, el payload es un `NodePayloadDTO`. Su título sirve como encabezado y cada arista se convierte en un control seleccionable:

```php
use ExecKernel\DTO\NodePayloadDTO;

$payload = $state->payload;
if (!$payload instanceof NodePayloadDTO) {
    throw new LogicException('Expected the learning choices.');
}

$view = [
    'title' => $payload->title,
    'choices' => array_map(static fn (array $edge): array => [
        'edgeId' => $edge['id'],
        'label' => $edge['labels'][0]['text'] ?? (string) $edge['id'],
        'enabled' => $edge['enabled'],
    ], $payload->edges),
];
```

La vista resultante contiene:

```json
{
  "title": "¿Cómo quieres aprender?",
  "choices": [
    {"edgeId": 101, "label": "Leer la guía", "enabled": true},
    {"edgeId": 102, "label": "Practicar en el navegador", "enabled": false}
  ]
}
```

Tu plantilla puede mostrar un botón por opción y desactivar el segundo. Conserva el identificador entero de la arista junto al control para que el valor enviado exprese la transición elegida. La API vuelve a comprobar esa transición cuando recibe la elección.

## Enviar una elección y utilizar el nuevo payload

Después de validar la elección recibida en tu controlador de peticiones, pasa su identificador de arista a `navigate()`. La selección de la guía se expresa así:

```php
$state = $client->navigate($state, 101);
```

El cliente envía el identificador de sesión y la arista `101`. La API carga el estado guardado, evalúa la transición y almacena el resultado en el nodo `20`. Al asignar el DTO devuelto a `$state`, tu aplicación obtiene el resultado confirmado. Un DTO anterior sigue siendo una representación local de una respuesta anterior; modificar datos del cliente no sustituye la sesión guardada en el servidor.

El nuevo payload es un `TerminalPayloadDTO`. Sus outputs describen lo que la aplicación puede presentar cuando termina el grafo:

```php
use ExecKernel\DTO\TerminalPayloadDTO;

$payload = $state->payload;
if (!$payload instanceof TerminalPayloadDTO) {
    throw new LogicException('Expected the selected learning resource.');
}

$messages = [];
foreach ($payload->outputs as $output) {
    if ($output['type'] === 'content' && is_string($output['content'] ?? null)) {
        $messages[] = $output['content'];
    }
}
```

Aquí, `$messages` contiene «Lee la guía a tu ritmo.». El mismo payload incluye un output `url` para la guía. El ejemplo completo de abajo prepara los textos, los enlaces y una posible redirección como datos de la vista. Tu aplicación muestra esos datos o actúa sobre ellos; el SDK no abre un navegador ni cambia su página. Las URL de `example.org` ilustran los formatos de salida y deben sustituirse por las ubicaciones de los recursos de tu aplicación.

Si han cambiado los datos de la aplicación, `navigate()` también permite enviar una actualización parcial del contexto como tercer argumento. Retoma los valores candidatos presentados en [Actualizaciones de contexto y valores candidatos](https://docs.execkernel.org/es/execution/context-updates/): los datos propuestos para esta elección pasan al resultado guardado sólo si se acepta la transición. Por ejemplo, desde el nodo de la pregunta, `$client->navigate($state, 102, ['practiceEnabled' => true])` propone habilitar la práctica para esa elección. Tu backend debe haber establecido ese dato antes de enviarlo. La API evalúa los valores propuestos junto al contexto guardado; una elección rechazada no los confirma.

## Recuperar la ejecución en otra petición

Guarda `$sessionId` con el registro de tu aplicación. Una petición PHP posterior puede construir otro cliente con la misma configuración y obtener el payload actual sin conservar el DTO anterior:

```php
$state = $client->resume($sessionId);
$payload = $state->payload;
```

Después de seleccionar la guía, `nodeId` sigue siendo `20` y el payload describe ese resultado. `resume()` no recorre otra arista. La posibilidad de recuperar la sesión depende del almacén de la API y de su política de retención.

Para consultar sólo la posición, utiliza `$client->status($sessionId)`: devuelve un `SessionStatusDTO` con `currentNode` y `nodeStatus`. Utiliza `resume()` cuando necesites el payload completo de presentación. Cuando tu aplicación ya no necesite la ejecución guardada, `$client->destroy($sessionId)` solicita su eliminación y devuelve una confirmación booleana.

## Resolver una llamada rechazada o incierta

Las operaciones del SDK comunican los fallos mediante subclases de `ExecKernelException`. Utiliza `code()` para decidir el comportamiento de tu aplicación y `details()` para acceder a la información HTTP y de trazas disponible. La API convierte el bloqueo de una arista en `EK-SEC-NAV-002`; tu aplicación puede recuperar la pregunta y explicar que esa opción no está disponible.

Si la conexión falla después de enviar una elección, la API puede haberla guardado ya. Conserva el identificador de sesión conocido y recupera la sesión antes de decidir si hace falta otra transición. Un `start()` correcto devuelve un identificador nuevo generado por el servidor, por lo que perder esa respuesta es un caso distinto: esta API no admite un identificador de inicio proporcionado por el cliente ni una clave de idempotencia. La [guía de diagnóstico](https://docs.execkernel.org/es/integration/client-errors-transport-diagnostics/) desarrolla estas decisiones de recuperación.

## Ejemplo PHP completo

El [programa completo](https://docs.execkernel.org/examples/integration/remote-learning.php) reúne la conexión, el adaptador de vistas y las operaciones de sesión. Con el paquete PHP ya instalado, colócalo junto a `vendor/` y ejecútalo con la conexión configurada:

```bash
EXECKERNEL_LANG=es php remote-learning.php
php remote-learning.php
```

Muestra las opciones, el resultado de la guía, la vista recuperada y un estado terminal en el nodo `20`; después confirma la eliminación de su sesión de demostración. La elección de la guía es automática en este programa; en tu aplicación procede del formulario enviado. Conserva la sesión mientras tu aplicación la necesite y decide expresamente cuándo eliminarla.

<details>
<summary>Programa PHP completo</summary>

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\SessionStateDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

function learningView(SessionStateDTO $state): array
{
    $payload = $state->payload;
    $view = [
        'sessionId' => $state->sessionId,
        'nodeId' => $state->nodeId,
        'title' => $payload?->title,
    ];

    if ($payload instanceof NodePayloadDTO) {
        return $view + [
            'kind' => 'choices',
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['labels'][0]['text'] ?? (string) $edge['id'],
                'enabled' => $edge['enabled'],
            ], $payload->edges),
        ];
    }

    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        $links = [];
        $redirect = null;

        foreach ($payload->outputs as $output) {
            if ($output['type'] === 'content' && is_string($output['content'] ?? null)) {
                $messages[] = $output['content'];
            } elseif ($output['type'] === 'url' && is_string($output['url'] ?? null)) {
                $links[] = [
                    'url' => $output['url'],
                    'label' => $output['label'] ?? $output['url'],
                ];
            } elseif ($output['type'] === 'redirect' && is_string($output['url'] ?? null)) {
                $redirect = $output['url'];
            }
        }

        return $view + [
            'kind' => 'result',
            'messages' => $messages,
            'links' => $links,
            'redirect' => $redirect,
        ];
    }

    throw new RuntimeException('The API did not return a displayable payload.');
}

$baseUrl = getenv('EXECKERNEL_BASE_URL');
$token = getenv('EXECKERNEL_API_TOKEN');
$lang = getenv('EXECKERNEL_LANG') ?: 'en';

if (!$baseUrl || !$token) {
    throw new RuntimeException('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
}

$client = new ExecKernelHttpClient(new Config(
    baseUrl: $baseUrl,
    authToken: $token,
    timeoutSeconds: 5,
));

$sessionId = null;

try {
    $state = $client->start('learning-path', ['practiceEnabled' => false], $lang);
    $sessionId = $state->sessionId;
    $choices = learningView($state);

    // In a request handler, take the edge ID from the validated submitted choice.
    $state = $client->navigate($state, 101);
    $result = learningView($state);

    // A later request needs the retained identifier, not the previous DTO.
    $resumed = $client->resume($sessionId);
    $status = $client->status($sessionId);

    // This demonstration removes its session after reading the result.
    $deleted = $client->destroy($sessionId);

    echo json_encode([
        'choices' => $choices,
        'result' => $result,
        'resumedView' => learningView($resumed),
        'status' => [
            'currentNode' => $status->currentNode,
            'nodeStatus' => $status->nodeStatus,
        ],
        'deleted' => $deleted,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, json_encode([
        'sessionId' => $sessionId,
        'code' => $error->code(),
        'message' => $error->getMessage(),
        'http' => $error->details()['http'] ?? null,
        'traceId' => $error->details()['trace_id'] ?? null,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit(1);
}
```

</details>
