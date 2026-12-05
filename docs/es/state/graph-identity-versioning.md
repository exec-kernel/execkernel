---
title: "Identidad y versionado de grafos"
description: "Distingue la identidad de un proceso, sus revisiones publicadas, las versiones de representación y los checksums al recuperar sesiones."
---

La **identidad** de un grafo responde a «¿qué proceso es este?». Su **revisión** responde a «¿qué definición de ese proceso es esta?». Tu aplicación necesita ambas cuando un proceso cambia mientras hay personas con sesiones en curso.

El código del grafo da un nombre estable al proceso. Publicar una revisión nueva conserva ese nombre y asigna otra versión a la definición modificada. Una sesión recuerda el código y las versiones de grafo y DSL con las que se interpreta. Tu aplicación debe mantener recuperable la definición correspondiente o decidir expresamente cómo puede continuar esa sesión.

## Un proceso, dos definiciones

Considera una aplicación que revisa solicitudes de gastos. Su grafo se llama `expense-approval`. El nodo `10` prepara una solicitud, la arista `101` la envía a revisión en el nodo `20` y la arista `201` la aprueba en el terminal `90`. El grafo describe el recorrido; tu aplicación aporta los datos de la solicitud y presenta cada paso.

La primera definición tiene la versión `1.0.0`. En la `1.1.0`, la aplicación concreta el título de la revisión: «Revisar el importe y el centro de coste». Los nodos, las aristas y el recorrido se conservan.

| Propiedad | Primera definición | Nueva definición |
|---|---|---|
| `graph_code` | `expense-approval` | `expense-approval` |
| `graph_version` | `1.0.0` | `1.1.0` |
| `dsl_version` | `1.0` | `1.0` |
| `schema_version` | `1.0` | `1.0` |
| Título español del nodo `20` | Revisar la solicitud | Revisar el importe y el centro de coste |
| Checksum de la proyección | Primer valor | Un valor distinto, porque ha cambiado el título |

Una sesión nueva puede empezar en `1.1.0` mientras otra anterior sigue perteneciendo a `1.0.0`. Publicar la definición nueva no reescribe la sesión anterior.

![El catálogo de la aplicación conserva las versiones 1.0.0 y 1.1.0 de expense-approval. La sesión A referencia 1.0.0 y la sesión B referencia 1.1.0. Cada sesión sigue indicando su propia revisión del grafo.](../../assets/state/cards-06/versions-catalog-es.svg)

Por eso sustituir un archivo llamado «grafo actual» no basta para una aplicación con sesiones activas. Conserva la definición anterior bajo una clave de revisión estable y decide por separado qué revisión reciben las sesiones nuevas.

## Qué identifica cada valor

`graph_code` es la identidad canónica que utiliza el runtime. Es una cadena no vacía, como `expense-approval`. Una sesión de ese código no puede utilizarse con un grafo llamado `travel-review`, aunque sus nodos, aristas e identificadores numéricos sean idénticos. El motor rechaza esa sustitución con `EK-SESSION-002`.

Algunos loaders también admiten un entero `graph_id` como referencia de búsqueda. Ese campo legado opcional es distinto del código. El `flow_id` de la sesión conserva un valor numérico de correlación cuando existe; no sustituye a `graph_code` como identidad de la sesión.

En las definiciones nuevas, declara el código expresamente. El loader de arrays puede derivar un código de texto de una definición legada que solo tenga identificador numérico, pero una sesión persistida debe contener un `graph_code` válido para restaurarse. No recuperes la identidad de una sesión deduciéndola de `flow_id`.

Los demás identificadores tienen un alcance menor. Los IDs de nodos y aristas identifican posiciones y elecciones dentro de una definición. Reutilizar un ID de arista para otra conexión en una revisión posterior puede cambiar el significado de un historial antiguo. Una versión nueva del grafo es, por tanto, un motivo para comprobar la compatibilidad; no autoriza a reinterpretar esos IDs.

## Versiones del grafo y de su representación

Una definición puede incluir varios campos de versión porque pueden cambiar cosas distintas:

| Campo o valor | Qué describe | Relación con la sesión |
|---|---|---|
| `graph_version` | La revisión de la definición de este proceso; utiliza tres componentes numéricos, como `1.1.0`. | Se guarda como `graph_version` de la sesión. |
| `dsl_version` | El formato DSL/modelo declarado que interpreta el comprobador de compatibilidad. | Se guarda como `dsl_version` de la sesión y se compara al continuar. |
| `schema_version` | El esquema declarado de representación del grafo, comprobado durante la carga. | Es un campo del grafo; no tiene un campo independiente en `SessionState`. |
| Versión del paquete instalado | La versión de la librería, API o SDK que ejecuta tu aplicación. | No es la revisión del proceso definido por el grafo. |
| Hash del estado core o generación de escritura de la API | El valor guardado o la escritura que espera una petición concurrente. | Se utiliza para la [persistencia condicional](https://docs.execkernel.org/es/state/concurrency-revisions/). |

«Versión del modelo» describe la representación que se comprueba; no introduce otro campo `model_version` en este grafo. Los contratos de DSL y schema admiten formas numéricas de versión mayor y menor, como `1.0`, con un componente numérico de parche opcional. Las comprobaciones de revisión de sesión comparan las cadenas exactas, por lo que `1.0` y `1.0.0` no son valores intercambiables en una sesión.

También debes considerar por separado la configuración de compatibilidad del loader y la versión del paquete instalado. [Compatibilidad de versiones y actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) explica las comprobaciones de carga y la política explícita necesaria cuando la revisión de la sesión difiere de la del grafo disponible.

## La sesión conserva su propia revisión

Las dos definiciones están disponibles como [versions-expense-1.0.json](https://docs.execkernel.org/examples/state/versions-expense-1.0.json) y [versions-expense-1.1.json](https://docs.execkernel.org/examples/state/versions-expense-1.1.json). Al cargarlas, tu aplicación obtiene dos objetos `Graph` independientes:

```php
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/versions-expense-1.0.json');
$new = $loader->load(__DIR__ . '/versions-expense-1.1.json');
$engine = (new ExecKernelFactory())->build();

$sessionA = $engine->start($old, 'en')->state;
$sessionB = $engine->start($new, 'en')->state;
```

`$sessionA->graphCode` y `$sessionB->graphCode` valen `expense-approval`. Sus valores `graphVersion` son `1.0.0` y `1.1.0`. Conservar ambos objetos en este ejemplo ilustra la misma responsabilidad que tiene el catálogo de grafos de tu aplicación entre peticiones.

Al restaurar A, recupera su definición original o utiliza una política explícita de resolución de revisiones. Sin esa política, pasar `$new` a `resume()`, `getPayload()` o `choose()` para A provoca un error de versión. Cargar o publicar el grafo nuevo no actualiza A.

El motor compara las revisiones declaradas de grafo y DSL; la sesión no guarda el checksum del grafo. Si tu aplicación cambia una definición silenciosamente conservando esas cadenas de versión, esa comparación no puede identificar la sustitución. Trata una revisión publicada como inmutable. [Pipeline de actualización y publicación de grafos](https://docs.execkernel.org/es/state/upgrade-publication-pipeline/) muestra cómo la publicación y la confirmación de lectura pueden conservar un candidato concreto.

## Qué permite saber el checksum

`GraphChecksumCalculator::calculate($graph)` devuelve un hash SHA-256 de una proyección normalizada. Esa proyección incluye el nodo raíz, los IDs y marcadores terminales de los nodos, los IDs y extremos de las aristas, las etiquetas, los metadatos de nodos, las salidas terminales y las condiciones.

```php
use ExecKernel\Infrastructure\Loader\GraphChecksumCalculator;

$oldChecksum = GraphChecksumCalculator::calculate($old);
$newChecksum = GraphChecksumCalculator::calculate($new);
```

Estos dos valores difieren porque el nodo `20` tiene otro texto de presentación. Reordenar las colecciones externas que ordena el calculador no cambia por sí solo el contenido proyectado correspondiente.

La proyección no incluye todas las propiedades del grafo. Excluye el código, el ID numérico, las declaraciones de versión, los idiomas predeterminado y permitidos, y las declaraciones de webhooks. Por ello, estas comparaciones dan resultados distintos:

| Cambio sobre la primera definición | Checksum de la proyección |
|---|---|
| Cambiar el título de la revisión | Cambia. |
| Cambiar solo `graph_version` | Se conserva. |
| Cambiar solo `default_lang` de `en` a `es` | Se conserva, aunque haya cambiado la política de idioma de la definición. |

Un checksum igual sirve para comparar esa proyección. No demuestra que dos snapshots completos sean exactamente iguales ni que una sesión pueda pasar de uno a otro con seguridad. Para una publicación inmutable, compara el candidato completo según el contrato exacto de snapshots del repositorio. Para actualizar una sesión, comprueba su identidad, sus revisiones y su historial.

El [ejemplo completo de identidad](https://docs.execkernel.org/examples/state/versions-catalog.php) carga ambas definiciones descargables, inicia una sesión en cada una y demuestra estas comparaciones de checksum. Colócalo con los dos JSON en la raíz de tu proyecto, junto a `vendor/`. También intenta reanudar una sesión con otro código de grafo y recibe `EK-SESSION-002`.

La transformación de una definición se desarrolla en [Migraciones de grafos y rollback](https://docs.execkernel.org/es/state/migrations-rollback/). Decidir si una sesión existente puede continuar con esa definición es la tarea distinta que explica [Compatibilidad de versiones y actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/).
