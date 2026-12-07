---
title: "Inicio rápido con PHP remoto"
description: "Llama a una API de ExecKernel en ejecución desde PHP."
---

Si el motor se ejecuta como servicio, tu aplicación PHP no necesita el grafo ni un almacén de sesiones. El cliente remoto envía las peticiones y transforma las respuestas en el mismo tipo de objetos que obtienes localmente.

Utilizaremos el grafo de entrega de [Tu primer grafo](first-graph.md) a través del servicio iniciado en el [inicio rápido con la API HTTP](https://docs.execkernel.org/es/getting-started/http-api-quickstart/). Instala el [paquete PHP](installation.md) y habilita `allow_url_fopen` para utilizar el transporte predeterminado basado en streams. Mantén el servicio en ejecución y utiliza las variables `EXECKERNEL_BASE_URL` y `EXECKERNEL_API_TOKEN` exportadas allí.

## Escribir el script

Guarda lo siguiente como [`remote.php`](https://docs.execkernel.org/examples/getting-started/remote.php), junto a `vendor/`:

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

El cliente se configura una vez y después se utiliza de forma muy similar al cliente local. Inicia una sesión con la entrega disponible, elige la arista `20` y, finalmente, recupera la sesión por su identificador, tal como haría una petición posterior.

## Ejecutar el script

```bash
php remote.php
```

```text
How would you like to receive your order?
Home delivery selected
Resumed at node 3
```

## Gestionar los fallos

Los errores del SDK extienden `ExecKernelException`, cuyo método `code()` identifica el problema. Los fallos de red requieren cierta precaución: si la conexión se interrumpe después de enviar una elección, el servicio puede haberla aplicado ya. Si conoces el identificador de sesión, recupérala y consulta su posición confirmada antes de volver a enviar nada. Conserva el identificador en tu aplicación en cuanto la petición de inicio se complete correctamente.
