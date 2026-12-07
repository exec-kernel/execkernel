---
title: "Cargar grafos"
description: "Elige dónde almacenar tus definiciones."
---

Al motor le da igual de dónde procede un grafo: los cargadores incluidos producen el mismo tipo `Graph`. Esto significa que puedes empezar con archivos y pasar después a una base de datos sin cambiar el código que ejecuta las sesiones.

| Cargador | Lee desde |
| --- | --- |
| `LocalGraphLoader` | Un directorio (o un mapa de arrays), seleccionado por código de grafo |
| `JsonGraphLoader` | Una cadena o un archivo JSON |
| `DslGraphLoader` | Texto o archivo FlowDSL |
| `ArrayGraphLoader` | Un array PHP que ya tienes |
| `SqlGraphLoader` + `SqlGraphRepository` | Tablas de una base de datos, mediante PDO |

Para la mayoría de las aplicaciones basta con un directorio. Utilizando `graphs/delivery-options.json` de [Tu primer grafo](../getting-started/first-graph.md), guarda [load-delivery.php](https://docs.execkernel.org/examples/guides/load-delivery.php) junto a `vendor/`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use ExecKernel\Infrastructure\Loader\JsonGraphLoader;
use ExecKernel\Infrastructure\Loader\LocalGraphLoader;

// By graph code
$graph = (new LocalGraphLoader(basePath: __DIR__ . '/graphs'))->load('delivery-options');
echo $graph->graphCode, PHP_EOL;

// By path, checking that it is the graph you expect
$graph = (new JsonGraphLoader())->load(
    __DIR__ . '/graphs/delivery-options.json',
    expectedIdentity: 'delivery-options',
);
echo $graph->graphCode, PHP_EOL;
```

Ambas llamadas imprimen `delivery-options`. Una ruta o una cadena con el contenido de origen permite localizar la entrada; el código de grafo identifica la definición que contiene. La identidad esperada opcional permite detectar una discrepancia accidental. Si guardas las definiciones en SQL, tu aplicación proporciona la conexión, el esquema y los registros; sigue [Grafos almacenados en SQL](sql-backed-graphs.md).

Cargar un grafo no recupera el progreso de nadie. [Almacenar sesiones](session-storage.md) describe el contrato de persistencia independiente. Si ninguno de los cargadores incluidos se ajusta a tu almacenamiento, utiliza tu propia implementación de la interfaz de carga de grafos.
