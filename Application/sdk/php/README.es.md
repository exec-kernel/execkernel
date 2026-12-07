<img src="https://execkernel.org/favicon.svg" alt="Logo de ExecKernel" width="64" height="64">

# SDK PHP de ExecKernel

**Ejecuta grafos dentro de una aplicación PHP o controla sesiones en un servicio HTTP de ExecKernel.**

[Web](https://execkernel.org/es/) · [Documentación](https://docs.execkernel.org/es/) · [Showcase interactivo](https://showcase.execkernel.org/?lang=es) · [English](README.md)

El SDK está incluido en el [paquete Composer de ExecKernel](https://packagist.org/packages/execkernel/execkernel). Ambos clientes implementan la misma interfaz orientada a sesiones. El cliente local ejecuta el motor en tu proceso; el cliente HTTP se comunica con un servicio independiente.

## Instalación

Requisitos: PHP 8.2 o posterior dentro de la serie PHP 8 y Composer.

```bash
composer require execkernel/execkernel
```

| Cliente | Cuándo utilizarlo |
| --- | --- |
| `ExecKernelLocalClient` | Integra el motor y elige el cargador de grafos y el almacén de sesiones. |
| `ExecKernelHttpClient` | Accede a una API HTTP en ejecución; el servicio carga los grafos y conserva las sesiones. |

## Ejecución local

No necesitas un servidor HTTP. Desde el directorio de tu proyecto, guarda el [grafo de entrega](https://docs.execkernel.org/examples/getting-started/delivery-options.json) como `graphs/delivery-options.json`:

```bash
mkdir -p graphs
curl -fsSLo graphs/delivery-options.json https://docs.execkernel.org/examples/getting-started/delivery-options.json
```

Guarda el siguiente código como `local.php`, junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\Infrastructure\SessionStore\InMemorySessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new InMemorySessionStore()
));

$state = $client->start('delivery-options', ['delivery_available' => false], 'en');

foreach ($state->payload->edges as $edge) {
    printf("%d: %s\n", $edge['id'], $edge['availability']);
}

$state = $client->navigate($state, 10);
echo $state->payload->title, PHP_EOL;
```

Ejecútalo:

```bash
php local.php
```

```text
10: available
20: blocked
Collection selected
```

El cliente devuelve el estado de la sesión con un payload para tu interfaz. El motor valida la arista elegida por tu aplicación. El grafo del tutorial contiene textos en inglés. En este ejemplo, el almacén en memoria solo dura mientras vive el proceso. Utiliza un almacén persistente para continuar la sesión entre peticiones.

## Ejecución mediante HTTP

Arranca el servicio del [inicio rápido de la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/) con el mismo grafo de entrega y exporta la URL y el token tal como se explica allí. El transporte HTTP predeterminado de PHP requiere `allow_url_fopen`.

Guarda este código como `remote.php`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;

$client = new ExecKernelHttpClient(new Config(
    baseUrl: getenv('EXECKERNEL_BASE_URL'),
    authToken: getenv('EXECKERNEL_API_TOKEN'),
));

try {
    $state = $client->start('delivery-options', ['delivery_available' => true], 'en');
    echo $state->payload->title, PHP_EOL;

    $state = $client->navigate($state, 20);
    echo $state->payload->title, PHP_EOL;

    $resumed = $client->resume($state->sessionId, 'en');
    echo 'Resumed at node ', $resumed->nodeId, PHP_EOL;
} catch (ExecKernelException $error) {
    fwrite(STDERR, $error->code() . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
```

```bash
php remote.php
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

El cliente HTTP no necesita un cargador de grafos ni un almacén de sesiones local. Mantén el token en el servidor. El contexto HTTP debe contener claves de texto y valores escalares (cadenas, booleanos y números finitos).

## Detalles de integración

- Conserva el identificador de sesión después de iniciarla. `navigate()` devuelve un nuevo estado; guarda el valor devuelto. Utiliza `resume()` para recuperar el estado confirmado y `destroy()` para eliminar una sesión.
- Captura `ExecKernelException` y utiliza su método `code()` para distinguir errores. Tras un fallo de red con resultado incierto, recupera la sesión antes de repetir una transición.
- Tu aplicación proporciona contexto fiable, controla el acceso de usuarios y realiza las operaciones de negocio. El SDK no es una capa de autorización.

## Documentación

[Inicio rápido de PHP local](https://docs.execkernel.org/es/getting-started/local-php-quickstart/) · [Sesiones persistentes](https://docs.execkernel.org/es/getting-started/persistent-sessions-quickstart/) · [Inicio rápido de PHP remoto](https://docs.execkernel.org/es/getting-started/remote-php-quickstart/) · [Referencia del SDK PHP](https://docs.execkernel.org/es/reference/php-sdk/)

Se distribuye con el paquete Core. Consulta el [README del Core](../../../README.es.md) para conocer la política de versiones y la [licencia MIT](../../../LICENSE).

[Issues](https://github.com/exec-kernel/execkernel/issues)
