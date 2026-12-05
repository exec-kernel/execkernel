---
title: "Inicio rápido con PHP local"
description: "Ejecuta un grafo dentro de PHP, transforma su respuesta en datos para tu aplicación y avanza hasta un terminal con el SDK local."
---

El cliente PHP local ejecuta ExecKernel dentro de tu aplicación. Tú le proporcionas una forma de cargar los grafos y un lugar donde guardar las sesiones; el cliente ofrece las operaciones para iniciar una sesión, elegir una transición y obtener el resultado. En esta página aprenderás a conectar esos componentes y a utilizar los resultados desde tu aplicación.

Retomaremos el grafo de ejemplo de [Tu primer grafo](first-graph.md), que representa la elección entre recoger un pedido en tienda o recibirlo a domicilio. La entrega depende del valor de contexto `delivery_available`. Para ver cómo responde el motor cuando una opción está bloqueada, iniciaremos una sesión con ese valor a `false`, prepararemos las opciones para una interfaz y elegiremos la recogida.

Necesitas el [paquete PHP instalado con Composer](installation.md#instalar-el-paquete-php) y el [grafo completo](../../examples/getting-started/delivery-options.json) guardado como `graphs/delivery-options.json` dentro de tu proyecto. El archivo PHP del ejemplo irá en la raíz del proyecto, junto a `vendor/`. Todo se ejecuta en este proceso PHP; no hace falta desplegar la API.

## Conecta el cliente con el motor

Antes de ejecutar un grafo, tenemos que proporcionar tres componentes: el motor, un cargador de grafos y un almacén de sesiones.

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$engine = (new ExecKernelFactory())->build();
$loader = new LocalGraphLoader(basePath: __DIR__ . '/graphs');
$store = new InMemorySessionStore();
```

`ExecKernelFactory` construye el motor con sus componentes habituales y sus reglas incorporadas. `LocalGraphLoader` busca los grafos en el directorio indicado: al solicitar `delivery-options`, carga `graphs/delivery-options.json`. El cargador también valida la definición.

El almacén guarda el progreso de cada sesión por separado de la definición del grafo. Usamos `InMemorySessionStore` para poder ejecutar el ejemplo sin configurar almacenamiento. Sus datos duran únicamente mientras exista esa instancia del almacén; más adelante veremos qué implica esto para una aplicación que recibe peticiones independientes.

Conectamos estos componentes mediante el adaptador local:

```php
use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;

$client = new ExecKernelLocalClient(
    new ExecKernelLocalAdapter($engine, $loader, $store)
);
```

El adaptador se ocupa de cargar el grafo, llamar al motor y guardar la sesión como parte de las operaciones del cliente. El cliente presenta el resultado mediante objetos PHP, de modo que la aplicación puede acceder a la posición actual y a sus datos de presentación sin manipular directamente el resultado interno del motor.

Los fragmentos forman parte de un mismo programa. Más abajo encontrarás una versión completa para copiar, con la carga del autoloader de Composer incluida.

## Inicia una sesión para este pedido

Llama a `start()` con el nombre del grafo, el contexto de esta ejecución y el idioma de presentación:

```php
$state = $client->start(
    'delivery-options',
    ['delivery_available' => false],
    'es'
);
```

La llamada crea una nueva sesión en la raíz del grafo, el nodo `1`. La aplicación ha proporcionado `false` porque ya ha comprobado que el pedido está fuera de la zona de reparto. En un proceso de compra real, calcularías ese valor a partir del pedido en lugar de escribirlo directamente en el código.

El objeto devuelto, `SessionStateDTO`, es la representación de la sesión que ofrece el SDK. Su propiedad `sessionId` identifica esta ejecución, `nodeId` indica dónde se encuentra y `isTerminal` señala si la navegación ha terminado. La propiedad `payload` contiene los textos y las opciones de la posición actual.

En este momento, `$state->payload` es un `NodePayloadDTO`. Incluye la pregunta en `title` y dos entradas en `edges`: la recogida está habilitada y la entrega a domicilio está bloqueada. Con esta información, la aplicación ya puede preparar su interfaz.

## Transforma el resultado en opciones

No necesitas enviar todos los campos del SDK a una plantilla. Puedes seleccionar los datos que utiliza tu interfaz:

```php
$before = [
    'heading' => $state->payload->title,
    'choices' => array_map(
        static fn (array $edge): array => [
            'edgeId' => $edge['id'],
            'label' => $edge['labels'][0]['text'],
            'enabled' => $edge['enabled'],
        ],
        $state->payload->edges
    ),
];
```

Cada opción conserva el identificador de arista que habrá que enviar, la etiqueta traducida que se mostrará y si el control debe estar habilitado. En este grafo, todas las aristas tienen una etiqueta en el idioma solicitado; `labels[0]` contiene la etiqueta resuelta para ese idioma.

El array es un dato de tu aplicación, no otro tipo de ExecKernel. Una plantilla puede utilizar `heading` como pregunta, representar `choices` mediante botones y deshabilitar el de entrega a domicilio. Al insertar los textos en HTML, aplica el escape habitual de tu sistema de plantillas.

![Representación de una interfaz antes y después de avanzar. En el nodo 1, el botón de recogida envía la arista 10 y el de entrega a domicilio está deshabilitado porque delivery_available vale false. Tras elegir la arista 10, el nodo 2 es terminal y la aplicación muestra el título de recogida y la instrucción de traer el número de pedido.](../../assets/getting-started/local-result-es.svg)

*Interfaz ilustrativa construida con los datos devueltos. ExecKernel proporciona los datos; tu aplicación construye la interfaz.*

## Aplica la elección del cliente

Supongamos que el cliente elige recoger su pedido. La arista correspondiente es la `10`, así que la aplicación solicita esa transición:

```php
$state = $client->navigate($state, 10);
```

El cliente devuelve un **nuevo** objeto de sesión. Al asignarlo a `$state`, el código posterior utilizará el resultado de la transición. El motor comprueba la arista con el estado actual de la sesión; deshabilitar un botón es una decisión de presentación y no sustituye esa comprobación.

La sesión se encuentra ahora en el nodo `2` y `isTerminal` vale `true`. Su payload es un `TerminalPayloadDTO`, con el título y las salidas del terminal en lugar de nuevas opciones:

```php
$after = [
    'heading' => $state->payload->title,
    'messages' => array_column($state->payload->outputs, 'content'),
];
```

El grafo de entrega solo utiliza salidas `content`, por lo que este fragmento extrae el mensaje «Trae el número de pedido cuando vengas a recogerlo». La aplicación puede mostrarlo en un panel de confirmación. Registrar la forma de entrega en el pedido u organizar la recogida sigue siendo responsabilidad de la aplicación.

## Ejecuta el ejemplo completo

Guarda este programa como `local-delivery.php`, o [descarga el ejemplo PHP completo](../../examples/getting-started/local-delivery.php). Construye las dos vistas descritas y las imprime como JSON para que puedas inspeccionar los datos que un controlador pasaría a una plantilla.

<details>
<summary>Archivo local-delivery.php completo</summary>

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\DTO\NodePayloadDTO;
use ExecKernel\DTO\TerminalPayloadDTO;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$engine = (new ExecKernelFactory())->build();
$loader = new LocalGraphLoader(basePath: __DIR__ . '/graphs');
$store = new InMemorySessionStore();
$client = new ExecKernelLocalClient(
    new ExecKernelLocalAdapter($engine, $loader, $store)
);

$state = $client->start(
    'delivery-options',
    ['delivery_available' => false],
    getenv('EXECKERNEL_LANG') ?: 'en'
);

if (!$state->payload instanceof NodePayloadDTO) {
    throw new LogicException('Expected delivery choices.');
}

$before = [
    'heading' => $state->payload->title,
    'choices' => array_map(
        static fn (array $edge): array => [
            'edgeId' => $edge['id'],
            'label' => $edge['labels'][0]['text'],
            'enabled' => $edge['enabled'],
        ],
        $state->payload->edges
    ),
];

$state = $client->navigate($state, 10);

if (!$state->payload instanceof TerminalPayloadDTO) {
    throw new LogicException('Expected a collection result.');
}

$after = [
    'heading' => $state->payload->title,
    'messages' => array_column($state->payload->outputs, 'content'),
];

echo json_encode(
    ['before' => $before, 'after' => $after],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
), PHP_EOL;
```

</details>

Ejecútalo desde el directorio de tu proyecto, indicando el idioma español:

```bash
EXECKERNEL_LANG=es php local-delivery.php
```

El objeto `before` contiene la pregunta y las dos opciones: la arista `10` tiene `enabled: true` y la `20`, `enabled: false`. El objeto `after` contiene «Recogida seleccionada» y la instrucción para recoger el pedido. Si ejecutas `php local-delivery.php` sin indicar idioma, obtendrás los textos en inglés del mismo grafo.

Para probar otra situación, cambia `delivery_available` a `true` y la arista seleccionada a `20`. Las dos opciones iniciales estarán habilitadas y la vista final pedirá al cliente que confirme la dirección de entrega. Si cambias solo la arista y mantienes la cobertura en `false`, la transición se rechazará.

## Lleva la sesión a tu aplicación

El nombre del grafo identifica una definición reutilizable; el identificador de sesión corresponde a una ejecución concreta. Si el cliente vuelve en una petición posterior, conserva ese identificador en la sesión de tu aplicación o en el registro del pedido y solicita al cliente que lo reanude:

```php
$state = $client->resume($sessionId, 'es');
```

Aquí `$sessionId` es el identificador que recibiste previamente en `$state->sessionId`. La llamada solo funcionará si el almacén configurado sigue conservando ese estado. Crear un nuevo almacén en memoria en otra petición PHP produce un almacén vacío, por lo que una aplicación que continúa entre peticiones necesita almacenamiento persistente para las sesiones.

Esta elección de almacenamiento es independiente del grafo y de su presentación. Puedes mantener el mismo patrón —iniciar o reanudar, mostrar el payload y solicitar la arista elegida— al integrar ExecKernel en un controlador o un servicio de tu aplicación.
