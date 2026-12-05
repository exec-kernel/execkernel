---
title: "Migraciones de grafos y rollback"
description: "Aplica un cambio a una instantánea del grafo, inspecciona el candidato y verifica un plan de compensación sin reescribir el historial de las sesiones."
---

Una migración de grafo describe cómo cambiar una definición: sus nodos, conexiones, reglas o datos de presentación. Tu aplicación aporta una definición guardada y un plan de acciones; ExecKernel comprueba esas acciones y devuelve una definición nueva. Así puedes inspeccionar el cambio antes de ponerlo a disposición de la aplicación.

En esta página seguiremos un cambio pequeño desde su instantánea original hasta una compensación verificada. El ejemplo modifica el título que se muestra al iniciar una solicitud de soporte. El grafo conserva los mismos nodos y conexiones, lo que permite centrarnos en la relación entre el origen, el cambio y el registro de lo que se ha aplicado.

## Conserva el origen sobre el que revisaste el plan

Una **instantánea** o *snapshot* es el array completo que describe la definición en un momento determinado. Para una migración incluye los datos del grafo, las declaraciones de versión y `applied_migrations`, la lista ordenada de identificadores de las migraciones ya aplicadas. Conserva ese origen junto al plan: necesitas los valores originales tanto para revisar el cambio como para preparar una compensación.

Nuestro grafo `support-request` comienza en el nodo `10`. Su título es «Contact support» en inglés y «Contactar con soporte» en español. Al elegir la arista `100` se llega al nodo terminal `20`, donde tu aplicación puede presentar el formulario de solicitud. Cambiaremos el título inicial a «Describe your request» y «Describe tu solicitud». No cambia ningún identificador de nodo ni ninguna conexión.

La [instantánea de origen completa](../../examples/state/migration-source.json) declara la versión de grafo `1.0.0`, `engine_version: "1.0.0"` y la versión `1.0` de DSL y schema. Estos valores son entradas para las comprobaciones de compatibilidad; `engine_version` selecciona la política de compatibilidad declarada del motor y no es una lectura de la versión del paquete instalado mediante Composer. [Compatibilidad de versiones y actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) desarrolla esa distinción.

Este ejemplo aislado no tiene sesiones activas, por lo que las listas `active_nodes` y `active_edges` están vacías. Si tu aplicación tiene sesiones activas, debe aportar listas fieles a esa situación. El validador estricto de migraciones las utiliza para rechazar cambios estructurales o de reglas protegidos; no descubre tus sesiones ni las traslada a la nueva definición.

## Vincula el plan con esa instantánea

Un plan de migración contiene un identificador y una lista ordenada de acciones. Este es el [plan completo](../../examples/state/migration-plan.json) del ejemplo:

```json
{
  "version": "1.0.0-mig.001",
  "description": "Clarify the request prompt in both supported languages",
  "source_snapshot_hash": "aca9a760e8d895ef1e62bcc283e2f169e9bbf4fdfe1681b2843549714d1a543e",
  "actions": [
    {
      "type": "RENAME_NODE",
      "nodeId": 10,
      "lang": "en",
      "title": "Describe your request"
    },
    {
      "type": "RENAME_NODE",
      "nodeId": 10,
      "lang": "es",
      "title": "Describe tu solicitud"
    }
  ]
}
```

Aquí, `RENAME_NODE` cambia el título localizado. Mantiene el identificador numérico del nodo. Las dos acciones actualizan los dos idiomas que puede mostrar tu aplicación.

El identificador sigue el formato `X.Y.Z-mig.N`. Debe avanzar el registro de migraciones; cambiar los ceros iniciales de un contador existente no crea otra migración. Este identificador permite seguir un cambio aplicado. Por sí solo no asigna un nuevo `graph_version`; publicar una revisión posterior del grafo es otro paso.

Calcula `source_snapshot_hash` mediante `MigrationSnapshot::hash($source)` al preparar el plan. Representa la instantánea completa con sus tipos, incluido el orden de las listas y el registro de migraciones. Si alguien cambia ese origen después de revisarlo, se rechaza el mismo plan en lugar de aplicarlo silenciosamente a otros datos. Esta vinculación es más específica que el checksum del grafo descrito en [Identidad y versionado de grafos](https://docs.execkernel.org/es/state/graph-identity-versioning/).

## Valida y aplica el cambio

Los siguientes fragmentos utilizan la instantánea y el plan descargables en una aplicación PHP que ya tiene ExecKernel instalado. Carga la instantánea como array y analiza el plan con `MigrationPlanParser`:

```php
use ExecKernel\Infrastructure\Migration\MigrationPlanParser;

$source = json_decode(
    file_get_contents(__DIR__ . '/migration-source.json'),
    true,
    512,
    JSON_THROW_ON_ERROR,
);
$plan = (new MigrationPlanParser())->parseFile(
    __DIR__ . '/migration-plan.json',
);
```

La validación contrasta el plan con ese origen: comprueba su vinculación con la instantánea, los datos de las acciones, los nodos y aristas referenciados, el orden de las migraciones y la validez del grafo resultante. Puedes llamar al validador cuando quieras revisar el resultado antes de aplicar el plan:

```php
use ExecKernel\Domain\Versioning\CompatibilityMode;
use ExecKernel\Infrastructure\Migration\MigrationApplier;
use ExecKernel\Infrastructure\Migration\MigrationValidator;

$mode = CompatibilityMode::STRICT;
(new MigrationValidator())->validate($plan, $source, $mode);

$applier = new MigrationApplier();
$candidate = $applier->apply($plan, $source, $mode);
```

`apply()` repite la validación y devuelve otro array. Conserva `$source`. Tu aplicación puede comparar el candidato con el original, mostrar una revisión y guardar ambos artefactos sin sustituir una definición publicada.

En este cambio, la diferencia observable es:

| Parte de la definición | Origen | Candidato |
|---|---|---|
| Nodo `10`, título inglés | Contact support | Describe your request |
| Nodo `10`, título español | Contactar con soporte | Describe tu solicitud |
| Nodos y arista `100` | `10 → 20` | `10 → 20` |
| `graph_version` | `1.0.0` | `1.0.0` |
| `applied_migrations` | Vacío | `1.0.0-mig.001` |

Si la validación rechaza el cambio, conserva el origen y corrige o reconsidera el plan. Una acción rechazada no ha publicado una definición ni ha avanzado ninguna sesión.

## Prepara una compensación a partir de los valores originales

Un plan de rollback es otra migración. Restaura los valores afectados por el cambio inicial y recibe un identificador posterior. `RollbackPlanBuilder` utiliza la instantánea original para recuperar esos valores, aplica internamente la compensación que propone y comprueba que restaura fielmente el contenido de origen antes de devolver el plan.

```php
use ExecKernel\Infrastructure\Migration\RollbackPlanBuilder;

$rollback = (new RollbackPlanBuilder())->build(
    plan: $plan,
    graphSnapshot: $source,
    rollbackVersion: '1.0.0-mig.002',
    mode: $mode,
);
$restored = $applier->apply($rollback, $candidate, $mode);
```

El plan devuelto queda vinculado al resultado exacto del cambio inicial. Se rechaza su aplicación sobre un candidato que haya vuelto a cambiar. Así, una compensación preparada para un cambio concreto no puede sobrescribir trabajo posterior.

![Una segunda migración restaura el título original y el registro conserva tanto el cambio inicial como su compensación.](../../assets/state/cards-06/migration-compensation-es.svg)

El título restaurado coincide con el original, pero el registro contiene ahora `1.0.0-mig.001` y `1.0.0-mig.002`. Ese historial explica por qué el contenido actual ha vuelto a su forma anterior.

La comparación de contenido de migración permite distinguir entre restaurar el contenido y obtener una instantánea completa idéntica:

```php
use ExecKernel\Domain\Migration\MigrationSnapshot;

$contentRestored = MigrationSnapshot::content($restored)
    === MigrationSnapshot::content($source); // true

$identicalSnapshot = $restored === $source; // false: the ledger grew
```

`content()` excluye el registro de migraciones y normaliza algunos valores opcionales de la envoltura para esta comparación. Conserva el orden significativo de las listas y los tipos escalares. Guarda las instantáneas y el registro reales; la comparación no borra su historia.

No todos los cambios admiten una compensación fiel. Por ejemplo, una eliminación puede descartar datos que las acciones inversas disponibles no permiten restaurar. En ese caso, el constructor rechaza el rollback en vez de prometer una restauración parcial. Conserva la revisión original y revisa cómo proceder. Una compensación del grafo tampoco deshace efectos de negocio externos, como un correo enviado.

## Ejemplo completo y publicación

Descarga [migration-source.json](../../examples/state/migration-source.json), [migration-plan.json](../../examples/state/migration-plan.json) y [migration-roundtrip.php](../../examples/state/migration-roundtrip.php). Coloca los tres archivos en la raíz de tu proyecto, junto a `vendor/`. El archivo PHP carga `vendor/autoload.php` desde esa raíz e incluye la secuencia completa que hemos explicado.

```bash
php migration-roundtrip.php
```

El resultado incluye los títulos originales, modificados y restaurados; `content_restored: true`; `snapshot_identical: false`; las dos entradas del registro; y `changed_source_rejected: true` para un origen alterado deliberadamente. No se modifica ningún grafo publicado ni ninguna sesión guardada.

El candidato queda preparado para el [Proceso de actualización y publicación de grafos](https://docs.execkernel.org/es/state/upgrade-publication-pipeline/), que valida una revisión de destino, comprueba su ejecución y confirma que el repositorio de grafos de tu aplicación puede recuperar el artefacto exacto publicado. Decidir si una sesión existente puede utilizar esa revisión sigue siendo una [decisión de compatibilidad de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) independiente.
