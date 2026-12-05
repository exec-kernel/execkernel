---
title: "Inicio rápido con PHP remoto"
description: "Conecta una aplicación PHP a la API de ExecKernel, utiliza los resultados en tu interfaz y recupera una sesión guardada."
---

El cliente PHP remoto permite utilizar grafos que se ejecutan en una API de ExecKernel. El servicio carga el grafo, evalúa las transiciones y guarda la sesión; tu aplicación PHP envía los datos de entrada y utiliza la respuesta para construir su interfaz. En esta página aprenderás a iniciar una sesión desde PHP, enviar una elección y recuperar la sesión más adelante.

Para practicarlo, retomaremos el grafo de ejemplo de [Tu primer grafo](first-graph.md), que representa la elección entre recoger un pedido en tienda o recibirlo a domicilio. La entrega depende de que haya cobertura para la dirección indicada. Usaremos ese caso para convertir las opciones disponibles y el resultado del motor en datos que una plantilla PHP pueda mostrar.

## Antes de conectar

Necesitas el [paquete PHP](installation.md) instalado en tu aplicación y acceso a una API que tenga disponible el grafo `delivery-options` de [Tu primer grafo](first-graph.md). Si vas a desplegar el servicio, completa primero el [Inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/). La aplicación remota no necesita su propia copia del archivo del grafo.

Los ejemplos leen dos variables de entorno: `EXECKERNEL_BASE_URL`, con la URL base del servicio, y `EXECKERNEL_API_TOKEN`, con su token de acceso. El inicio rápido de la API prepara estas variables. Para otro despliegue, utiliza la URL y el token correspondientes a ese servicio. Conserva el token en el entorno del servidor: es la credencial con la que esta aplicación PHP llama a la API.

El transporte predeterminado que utilizamos aquí necesita que PHP tenga activada la opción `allow_url_fopen`. La URL base corresponde a la raíz del servicio, por ejemplo `http://127.0.0.1:4320`; el SDK añade las rutas `/execkernel/…` de cada operación.

## Configurar la conexión

Bastan dos clases para crear el cliente remoto. `Config` describe la conexión, mientras que `ExecKernelHttpClient` realiza las operaciones HTTP y convierte las respuestas en objetos PHP.

```php
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;

$baseUrl = getenv('EXECKERNEL_BASE_URL');
$token = getenv('EXECKERNEL_API_TOKEN');

if (!$baseUrl || !$token) {
    throw new RuntimeException('Set EXECKERNEL_BASE_URL and EXECKERNEL_API_TOKEN.');
}

$client = new ExecKernelHttpClient(new Config(
    baseUrl: $baseUrl,
    authToken: $token,
));
```

El cliente envía el token como credencial Bearer. No necesitas construir las cabeceras, codificar el JSON ni crear una instancia del motor dentro de esta aplicación.

## Iniciar una sesión y preparar las opciones

Al iniciar una sesión, creas una ejecución individual del grafo. El identificador del grafo es `delivery-options`; el contexto aporta los datos de esta ejecución. En este caso, enviamos `delivery_available => true` para representar una dirección que la aplicación ya ha comprobado y en la que puede realizar la entrega.

```php
$state = $client->start(
    'delivery-options',
    ['delivery_available' => true],
    'es'
);

$sessionId = $state->sessionId;
```

El resultado es un `SessionStateDTO`: un objeto de datos PHP que contiene el identificador de sesión, el nodo actual, el contexto y el **payload** actual. El payload reúne la información que la aplicación puede presentar en ese punto. En el nodo 1, es un `NodePayloadDTO` con la pregunta y las opciones de salida.

Para una plantilla PHP, podemos extraer un encabezado y una entrada por botón. El identificador de la arista será el valor que envíe la aplicación cuando el cliente elija ese botón.

```php
use ExecKernel\DTO\NodePayloadDTO;

$payload = $state->payload;
if (!$payload instanceof NodePayloadDTO) {
    throw new LogicException('Expected delivery choices.');
}

$view = [
    'heading' => $payload->title,
    'choices' => array_map(static fn (array $edge): array => [
        'edgeId' => $edge['id'],
        'label' => $edge['labels'][0]['text'],
        'enabled' => $edge['enabled'],
    ], $payload->edges),
];
```

`$view` es un array definido por la aplicación, no otro tipo de respuesta de ExecKernel. Su encabezado es «¿Cómo quieres recibir tu pedido?» y contiene estas opciones:

| Texto del botón | Valor que se envía | Habilitado |
| --- | --- | --- |
| Recoger en tienda | `10` | Sí |
| Entrega a domicilio | `20` | Sí |

Este grafo incluye una etiqueta por arista en el idioma solicitado; por eso el ejemplo utiliza la primera entrada de `labels`. La plantilla puede mostrar cada etiqueta y utilizar `enabled` para controlar el botón. Como con cualquier otro texto recibido de un servicio, escápalo al insertarlo en HTML.

## Aplicar la elección del cliente

Cuando el cliente elige la entrega a domicilio, la aplicación envía la arista `20`. La API comprueba esa transición utilizando la sesión guardada y la condición del grafo, y devuelve el estado correspondiente al nodo terminal 3.

```php
$state = $client->navigate($state, 20);
```

Asigna el valor devuelto: `navigate()` devuelve un nuevo `SessionStateDTO` y deja intacto el objeto anterior. En este punto ya no hay más opciones del grafo que mostrar. El payload terminal contiene el contenido que necesita la aplicación para presentar la confirmación.

```php
use ExecKernel\DTO\TerminalPayloadDTO;

$payload = $state->payload;
if (!$payload instanceof TerminalPayloadDTO) {
    throw new LogicException('Expected a delivery result.');
}

$confirmation = [
    'heading' => $payload->title,
    'messages' => array_column($payload->outputs, 'content'),
];
```

En este grafo, el encabezado es «Entrega a domicilio seleccionada» y el mensaje es «Confirma la dirección de entrega de tu pedido». La aplicación puede sustituir el formulario de elección por esta confirmación. Organizar el envío o actualizar un pedido sigue siendo tarea de la aplicación; alcanzar este terminal proporciona el resultado elegido y su contenido.

Si `delivery_available` hubiera sido `false`, el payload inicial habría indicado que la entrega a domicilio estaba bloqueada. Mostrar el botón deshabilitado ayuda al usuario a entender sus opciones, y la API sigue comprobando la transición que se solicite.

## Recuperar la sesión en otra petición

En una aplicación real, iniciar la sesión, recibir la elección del cliente y mostrar el resultado pueden suceder en peticiones HTTP distintas. Guarda `$sessionId` junto al registro correspondiente de tu aplicación para poder recuperar la ejecución en una petición posterior.

```php
$state = $client->resume($sessionId, 'es');
```

`resume()` solicita a la API la sesión que tiene guardada. Después de la selección anterior, devuelve el nodo 3 y el payload de entrega a domicilio; no vuelve a empezar desde la raíz. La sesión debe seguir existiendo y encontrarse dentro del periodo de conservación del servicio.

Los fallos del SDK generan una `ExecKernelException`. Su método `code()` proporciona el código de error de ExecKernel y `getMessage()`, el mensaje. Si falla la conexión después de enviar una elección, la operación remota puede haberse completado: recupera la sesión antes de decidir si hace falta solicitar otra transición.

## Ejecutar el ejemplo completo

El [ejemplo PHP completo](../../examples/getting-started/remote-delivery.php) reúne las operaciones anteriores y una función `deliveryView()` que prepara las opciones o los mensajes de confirmación. Guárdalo como `remote-delivery.php` en la raíz de tu proyecto PHP, junto a `vendor/`, y ejecútalo con las variables de conexión ya definidas:

```bash
EXECKERNEL_LANG=es php remote-delivery.php
```

Muestra las dos vistas de la aplicación, el identificador de sesión y `resumedNode: 3`. Así puedes examinar de forma compacta qué recibiría una plantilla en cada momento. El programa selecciona automáticamente la arista `20` para demostrar el recorrido; en tu aplicación, ese valor procederá de la elección enviada por el cliente.

<details>
<summary>Programa PHP completo</summary>

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Exceptions\ExecKernelException;

function deliveryView(NodePayloadDTO|TerminalPayloadDTO|null $payload): array
{
    if ($payload instanceof NodePayloadDTO) {
        return [
            'heading' => $payload->title,
            'choices' => array_map(static fn (array $edge): array => [
                'edgeId' => $edge['id'],
                'label' => $edge['labels'][0]['text'],
                'enabled' => $edge['enabled'],
            ], $payload->edges),
        ];
    }

    if ($payload instanceof TerminalPayloadDTO) {
        $messages = [];
        foreach ($payload->outputs as $output) {
            if ($output['type'] === 'content' && isset($output['content'])) {
                $messages[] = $output['content'];
            }
        }
        return [
            'heading' => $payload->title,
            'messages' => $messages,
        ];
    }

    throw new RuntimeException('The service did not return a displayable payload.');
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
));

try {
    $state = $client->start('delivery-options', ['delivery_available' => true], $lang);
    $sessionId = $state->sessionId;
    $choices = deliveryView($state->payload);

    $state = $client->navigate($state, 20);
    $confirmation = deliveryView($state->payload);

    $resumed = $client->resume($sessionId, $lang);

    echo json_encode([
        'sessionId' => $sessionId,
        'choices' => $choices,
        'confirmation' => $confirmation,
        'resumedNode' => $resumed->nodeId,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
```

</details>

Para explorar cómo influye el contexto en las opciones disponibles, abre la demo [Contexto y condiciones](https://showcase.execkernel.org/context-conditions/) del Showcase. Cambia los datos y compara las transiciones habilitadas antes de elegir una. Si quieres utilizar la misma API desde JavaScript, consulta el [Inicio rápido con JavaScript y TypeScript](javascript-typescript-quickstart.md).
