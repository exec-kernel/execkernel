---
title: "Inicio rápido con sesiones persistentes"
description: "Inicia una sesión en un proceso PHP y continúa en otro."
---

En una aplicación web, una sesión suele iniciarse en una petición y continuar en otra. El almacén en memoria no permite hacerlo porque desaparece con el proceso. En este inicio rápido pasarás a utilizar `FilesystemSessionStore` y comprobarás su funcionamiento con dos scripts independientes.

Continuaremos con el grafo de entrega del [inicio rápido con PHP local](local-php-quickstart.md). Conserva `graphs/delivery-options.json` y `vendor/` en el mismo proyecto; no necesitas conservar la sesión anterior.

## Compartir la configuración del cliente

Ambos scripts necesitan el mismo cliente, así que colócalo en [`client.php`](https://docs.execkernel.org/examples/getting-started/client.php). El único cambio respecto al ejemplo local es el almacén, que ahora escribe en un directorio:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Client\ExecKernelLocalAdapter;
use ExecKernel\Client\ExecKernelLocalClient;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;
use ExecKernel\SessionStore\FilesystemSessionStore;

$client = new ExecKernelLocalClient(new ExecKernelLocalAdapter(
    (new ExecKernelFactory())->build(),
    new LocalGraphLoader(basePath: __DIR__ . '/graphs'),
    new FilesystemSessionStore(__DIR__ . '/var/sessions')
));

return $client;
```

## Iniciar una sesión

Guarda lo siguiente como [`start.php`](https://docs.execkernel.org/examples/getting-started/start.php). Crea la sesión e imprime su identificador. Ese identificador es todo lo que necesitas para volver a localizar la ejecución.

```php
<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->start('delivery-options', ['delivery_available' => true], 'en');
echo $state->sessionId, PHP_EOL;
```

## Continuar la sesión

Guarda lo siguiente como [`continue.php`](https://docs.execkernel.org/examples/getting-started/continue.php). Recibe el identificador, recupera la sesión donde estaba y recorre la arista de entrega a domicilio. Recuperar la sesión solo reconstruye el paso actual; no hace que avance.

```php
<?php
declare(strict_types=1);

$client = require __DIR__ . '/client.php';

$state = $client->resume($argv[1], 'en');
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;

$state = $client->navigate($state, 20);
echo 'Node ', $state->nodeId, ': ', $state->payload->title, PHP_EOL;
```

## Ejecutar ambos scripts

```bash
SESSION_ID=$(php start.php)
php continue.php "$SESSION_ID"
```

```text
Node 1: How would you like to receive your order?
Node 3: Home delivery selected
```

El segundo proceso ha continuado exactamente donde se detuvo el primero.

## En tu aplicación

Guarda el identificador de sesión junto al pedido o usuario al que pertenece y comprueba esa pertenencia antes de recuperarla: conocer un identificador no debe ser suficiente. Mantén el directorio de sesiones fuera de la raíz pública de tu servidor web. El almacenamiento en archivos funciona entre procesos que pueden acceder al mismo directorio. Coordina las escrituras concurrentes cuando lo integres en una aplicación que las permita.

A continuación, puedes [ejecutar el motor como servicio](https://docs.execkernel.org/es/getting-started/http-api-quickstart/).
