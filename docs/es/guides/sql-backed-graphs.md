---
title: "Grafos almacenados en SQL"
description: "Almacena una definición de grafo en SQL y cárgala mediante PDO."
---

Cuando tu aplicación gestiona las definiciones de grafos en una base de datos, puedes cargarlas mediante `SqlGraphRepository` y `SqlGraphLoader` en lugar de mantener un directorio de archivos JSON. El motor recibe el mismo tipo `Graph` que vimos en [Cargar grafos](loading-graphs.md).

Utilizaremos un pequeño grafo de aprendizaje: el lector puede abrir una guía o practicar en el navegador. La arista de práctica solo está disponible cuando `practiceEnabled` es true. Este ejemplo utiliza un grafo distinto del inicio rápido de entrega, para que puedas ver también textos localizados y varios tipos de salida terminal.

## Preparar una base de datos

Instala el [paquete PHP](../getting-started/installation.md). Para este ejemplo, PHP necesita PDO con su controlador SQLite. SQLite es la base de datos del ejemplo, no un requisito para utilizar el motor.

Guarda [learning-path.sql](https://docs.execkernel.org/examples/guides/learning-path.sql) y [load-learning-path-sqlite.php](https://docs.execkernel.org/examples/guides/load-learning-path-sqlite.php) en el directorio `examples/` de tu proyecto. La [definición JSON equivalente](https://docs.execkernel.org/examples/guides/learning-path.json) también está disponible para comparar.

El script abre una base de datos SQLite nueva y aplica el esquema completo que proporciona el paquete:

```php
$pdo = new PDO('sqlite:learning-graphs.sqlite');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA foreign_keys = ON');

$schema = file_get_contents(
    'vendor/execkernel/execkernel/'
    . 'Infrastructure/Repository/schema/sqlite.sql'
);
$pdo->exec($schema);
```

Aplica el esquema una sola vez, incluidas sus colecciones vacías, como las tablas de webhooks. Tu aplicación se encarga de instalar el esquema y realizar las escrituras; el repositorio lee una definición completa.

## Almacenar la definición

El archivo SQL descargable inserta el grafo de aprendizaje y todos sus registros asociados. Observa la diferencia entre la clave del grafo en la base de datos y los identificadores dentro del grafo:

![La definición del grafo de aprendizaje se construye a partir de un registro de grafo y tablas relacionadas mediante graph_id, incluidos nodos, aristas, metadatos y condiciones.](https://docs.execkernel.org/docs-assets/guides/sql-definition-es.svg)

Por ejemplo, el grafo tiene el identificador de base de datos `1`, el nodo raíz `10` y una arista `102` que va del nodo `10` al nodo `30`. Un registro de condición hace referencia a la arista `102`. Los campos `sort_order` conservan el orden de los registros dentro de sus colecciones.

El script termina de insertar los datos y confirma la transacción de escritura antes de cargar el grafo. No necesitas volver a crear el esquema ni insertar los registros con cada petición de tu aplicación.

## Cargar y utilizar el grafo

```php
use ExecKernel\Infrastructure\Loader\SqlGraphLoader;
use ExecKernel\Infrastructure\Repository\SqlGraphRepository;

$loader = new SqlGraphLoader(new SqlGraphRepository($pdo));
$graph = $loader->load('learning-path');
```

El repositorio lee los registros y el cargador reconstruye y valida el grafo. Utiliza ese resultado con el motor igual que cualquier definición basada en archivos.

Desde la raíz del proyecto, ejecuta el ejemplo completo con un nombre de archivo de base de datos **nuevo**:

```bash
php examples/load-learning-path-sqlite.php learning-graphs.sqlite en
```

Salida esperada:

```text
learning-path: root=10, nodes=3, edges=2
How would you like to learn?
101: Read the guide [available]
102: Practise in the browser [available]
```

El script se niega a sobrescribir una base de datos existente. Para volver a experimentar, elige otro nombre de archivo. Cambia el último argumento a `es` para ver la presentación en español.

## Si la carga falla

Comprueba el código de grafo, el esquema completo, los valores JSON de los campos de condiciones y la coherencia de las referencias entre nodos y aristas. Una base de datos puede aceptar una arista que apunta a un nodo inexistente; la validación del grafo sigue rechazando esa definición. Lee el código de validación subyacente y su contexto para encontrar el registro incorrecto.

Utiliza una conexión PDO configurada en modo de excepciones. El repositorio necesita gestionar su propia transacción de lectura, así que termina primero cualquier transacción que gestione tu aplicación o utiliza una conexión independiente para las lecturas de grafos.

## MySQL

El cargador y el repositorio también admiten PDO MySQL. Utiliza el archivo `Infrastructure/Repository/schema/mysql.sql` del paquete en lugar de su esquema SQLite y configura tu conexión MySQL. El repositorio utiliza una transacción de solo lectura con aislamiento `REPEATABLE READ` para leer la definición de forma coherente.

Estas tablas almacenan **definiciones de grafos**, no el progreso de un usuario a través de ellos. Elige un [almacén de sesiones](session-storage.md) independiente para conservar las sesiones.
