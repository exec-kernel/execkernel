---
title: "Proceso de actualización y publicación de grafos"
description: "Construye y verifica un único candidato, publica una revisión inmutable en el repositorio de tu aplicación y reconcilia una escritura sin confirmar."
---

Publicar una revisión de grafo significa que tu aplicación puede recuperar una definición concreta mediante su código y su versión. El pipeline de actualización toma una definición guardada y un plan de migración, construye un candidato, lo comprueba y solicita al repositorio de tu aplicación que almacene esa revisión exacta. Después, tu aplicación puede seleccionar la versión publicada al cargar un grafo.

El pipeline coordina las comprobaciones; tu repositorio se encarga del almacenamiento y de garantizar que una revisión existente no se sobrescriba. Tener claras esas responsabilidades resulta especialmente útil cuando la escritura puede haber tenido éxito, pero se ha perdido su confirmación.

Retomaremos el ejemplo de [Migraciones de grafos y rollback](https://docs.execkernel.org/es/state/migrations-rollback/). El grafo `support-request` comienza en el nodo `10` y llega al terminal `20` mediante la arista `100`. Su versión de origen es `1.0.0`. La migración cambia el título inicial de «Contactar con soporte» a «Describe tu solicitud», con el cambio equivalente en inglés. Aquí publicaremos esa definición modificada como `1.1.0`.

## Elige el origen y el destino explícitamente

El pipeline necesita la instantánea completa de origen, el plan de migración revisado y una versión de grafo posterior como destino. `UpgradeExportRequest` identifica el grafo y ambas revisiones:

```php
use ExecKernel\Domain\Versioning\Pipeline\UpgradeExportRequest;

$request = new UpgradeExportRequest(
    graphCode: 'support-request',
    graphVersion: '1.0.0',
    targetGraphVersion: '1.1.0',
);
```

El destino debe ser una revisión SemVer posterior y explícita que supere las comprobaciones de compatibilidad. No se deduce del identificador de migración. En este ejemplo, `1.0.0-mig.001` registra el cambio, mientras que `1.1.0` identifica la definición que recuperará la aplicación.

El origen declara `engine_version: "1.0.0"` y la versión `1.0` de DSL y schema. Estas declaraciones seleccionan una combinación aceptada por la matriz de compatibilidad incorporada. Son entradas de configuración para esa política, no una afirmación de que el paquete instalado mediante Composer sea la versión `1.0.0`. Mantén la política elegida coherente con la configuración que utilizas para cargar grafos; [Compatibilidad de versiones y actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) explica los contratos de versión.

La instantánea también incluye `active_nodes` y `active_edges`. En este ejemplo aislado están vacíos. Cuando describen el uso activo de una aplicación, esta debe obtenerlos y aportarlos fielmente antes de utilizar la validación estricta de migraciones.

## Sigue un único candidato durante las comprobaciones

`UpgradePipelineRunner` ejecuta estas etapas en orden:

| Etapa | Qué establece |
|---|---|
| `EXPORT` | Obtiene la instantánea de origen y comprueba que su identidad y sus versiones coinciden con la solicitud. |
| `CHECK` | Comprueba la compatibilidad de las versiones declaradas en el origen. |
| `MIGRATOR` | Obtiene el plan de migración. |
| `VALIDATE` | Valida y aplica el plan, asigna la versión de grafo de destino y valida el candidato resultante. |
| `ROLLBACK` | Construye y verifica un plan de compensación vinculado a ese candidato. |
| `DRY_RUN` | Ejecuta el candidato con entradas controladas. |
| `PUBLISH` | Almacena el candidato y confirma que puede volver a leerse la misma revisión. |

El runner materializa el cambio inicial una sola vez. Las etapas posteriores reciben ese candidato, incluida la versión de destino y el registro de migraciones. Por tanto, una ejecución de prueba satisfactoria comprueba la definición que se entrega al publicador.

![Un origen y un plan producen el candidato que se comprueba antes de publicar; una lectura exacta lo confirma y una confirmación perdida o distinta exige reconciliación.](../../assets/state/cards-06/publication-pipeline-es.svg)

Si falla una etapa antes de que comience la publicación, el runner no invoca al publicador. Tu aplicación puede así rechazar un cambio incompatible, inválido, sin compensación fiel o que no puede ejecutarse antes de intentar escribir en el repositorio.

## Conecta las etapas incorporadas

El ejemplo utiliza `SnapshotExportStage` para un array de origen y `MigrationPlanStage` para el plan JSON. En tu aplicación, `SnapshotExportStage` también puede utilizar un `GraphSnapshotProviderInterface` para recuperar un origen por código y revisión. Esta exportación contiene una definición de grafo; es distinta de exportar el estado actual de una sesión.

El siguiente fragmento supone que `$source` es la [instantánea de origen](../../examples/state/migration-source.json) decodificada, que `$planJson` contiene [el plan](../../examples/state/migration-plan.json) y que `$repository` implementa `ConfirmedPublishedGraphRepositoryInterface`. La descarga completa incluye los imports y un adaptador de ejemplo.

```php
$mode = CompatibilityMode::STRICT;
$check = new CompatibilityCheckStage($mode);

$runner = new UpgradePipelineRunner(
    exportStage: new SnapshotExportStage(snapshot: $source),
    compatibilityCheckStage: $check,
    migratorStage: new MigrationPlanStage(
        migrationContents: $planJson,
        migrationFormat: 'json',
    ),
    validationStage: new MigrationValidationStage(
        $check,
        new MigrationValidator(),
        $mode,
    ),
    rollbackStage: new RollbackPlanStage(),
    dryRunStage: new MigrationDryRunStage(
        mode: $mode,
        smoke: new EngineRuntimeDryRun(
            mode: $mode,
            context: new Context([]),
            timestamp: 1700000000,
            maxSteps: 8,
        ),
    ),
    publishStage: new PublishStage($repository),
    mode: $mode,
);
```

Pasar el mismo modo a las etapas correspondientes mantiene coherente su política de validación. `RollbackPlanStage` prepara una migración posterior y el runner verifica que sus acciones restauran el contenido de origen conservando la versión de grafo de destino del candidato. El plan devuelto queda vinculado a la instantánea exacta del candidato. Prepararlo no ejecuta un rollback contra tu repositorio.

El `EngineRuntimeDryRun` incorporado inicia el candidato con el contexto y el instante fijo indicados, y sigue la primera arista disponible hasta alcanzar un terminal o el límite de pasos. Nuestro grafo no necesita valores de contexto y llega al nodo `20` en una transición. Si tus reglas necesitan datos, aporta un contexto representativo; de lo contrario, que no haya un camino disponible puede detener correctamente la publicación.

Es una comprobación acotada de la ejecución de un recorrido. No explora todas las alternativas ni contacta con los servicios externos de tu aplicación. Utiliza reglas incorporadas y descarta los lotes de eventos diferidos. Una comprobación de integración opcional mediante `RuntimeDryRunInterface` puede añadir verificaciones que necesite tu aplicación, pero no sustituye la ejecución incorporada. Configura esa comprobación de integración con dependencias controladas.

## Haz que la confirmación del repositorio sea real

`PublishStage` requiere `ConfirmedPublishedGraphRepositoryInterface`. Tu adaptador aporta dos operaciones:

```php
public function publish(
    UpgradeGraphExport $export,
    ?MigrationPlan $plan = null,
): PublishedGraphReference;

public function readPublished(
    string $graphCode,
    string $graphVersion,
): ?UpgradeGraphExport;
```

`publish()` debe crear atómicamente una revisión sólo si todavía no existe ese código y versión. Impón esa condición en la operación real de almacenamiento, por ejemplo con una transacción y una clave única. La lectura previa de la etapa sirve para detectar una revisión existente, pero dos publicadores podrían leer a la vez «ausente»; esa lectura por sí sola no protege frente a la concurrencia.

Devuelve un `PublishedGraphReference` con el código, la versión y el hash de la instantánea completa almacenada. `readPublished()` debe recuperar los datos guardados de manera independiente; devolver directamente la entrada no demostraría que el repositorio la ha conservado.

Después de escribir, `PublishStage` compara la referencia devuelta y la lectura posterior con el candidato. Deben coincidir el código, la versión, la instantánea completa y su hash. Esta comprobación abarca más que el checksum del grafo utilizado para identificar una proyección de runtime.

El descargable `PublicationMemoryRepository` muestra este contrato en un único proceso PHP síncrono. Sus revisiones desaparecen con esa instancia. Sustitúyelo por el adaptador persistente de tu aplicación cuando la revisión deba sobrevivir al proceso e impón la creación atómica en el almacenamiento de ese adaptador.

## Utiliza un resultado confirmado

Ejecuta el pipeline y recupera la revisión mediante la identidad devuelta:

```php
$result = $runner->run($request);

$published = $result->published;
$stored = $repository->readPublished(
    $published->graphCode,
    $published->graphVersion,
);
```

Si `run()` termina correctamente, devuelve un `UpgradePipelineResult`: la referencia de publicación confirmada, el plan de compensación y los avisos de compatibilidad recogidos. En este ejemplo, el grafo guardado es `support-request` versión `1.1.0`, cuyo título español es «Describe tu solicitud». La compensación devuelta es `1.0.0-mig.002` y queda vinculada a la instantánea publicada.

Tu aplicación decide cuándo utilizar esa definición para las sesiones nuevas. Publicarla no modifica las sesiones existentes ni hace que sus historiales sean compatibles automáticamente. Mantén recuperables sus revisiones originales y aplica la [política de actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) por separado cuando corresponda.

Del mismo modo, aplicar el plan de compensación a un array no sustituye la revisión `1.1.0` publicada. Para poner el contenido restaurado a disposición de la aplicación, prepara y publica otra revisión inmutable mediante el mismo proceso de revisión y validación.

## Reconcilia una escritura que no pudo confirmarse

Un fallo después de invocar `publish()` en el repositorio puede significar que la revisión existe aunque quien llamó no haya recibido confirmación. El pipeline informa de una publicación no confirmada. No reintenta, elimina la revisión ni publica una compensación automáticamente.

El ejemplo completo ejecuta un segundo caso con un repositorio que guarda el candidato y después pierde deliberadamente su acuse. Una lectura posterior encuentra la revisión esperada. Estos son los dos resultados observados:

| Observación | Publicación confirmada | Acuse perdido después de escribir |
|---|---|---|
| El pipeline devuelve un resultado confirmado | Sí | No |
| La versión `1.1.0` está guardada | Sí | Sí |
| La instantánea guardada coincide con el candidato | Sí | Sí, comprobado durante la reconciliación |
| Intentos de escritura | Uno | Uno |

Conserva el origen, el plan, la identidad de destino y el candidato esperado para que tu aplicación pueda reconciliar ese resultado. Lee la revisión de destino del repositorio que actúa como fuente de verdad y compárala con la instantánea esperada. Si coincide, registra que la publicación existe sin emitir otra escritura. Si difiere, no aparece o todavía no puede leerse de forma fiable, mantén la operación sin resolver mientras determinas qué aceptó el repositorio. Una excepción por sí sola no demuestra que no se haya escrito nada.

## Ejemplo completo

Descarga [publication-example.php](../../examples/state/publication-example.php) y [publication-memory-repository.php](../../examples/state/publication-memory-repository.php), junto con [migration-source.json](../../examples/state/migration-source.json) y [migration-plan.json](../../examples/state/migration-plan.json). Coloca estos archivos en la raíz de tu proyecto, junto a `vendor/`. El script carga el autoloader del proyecto y la clase de repositorio de ejemplo.

```bash
php publication-example.php
```

El resultado muestra el código, la versión y el hash confirmados y el título modificado, verifica la compensación devuelta sobre otro array e informa de la escritura deliberadamente no confirmada y su posterior comparación de lectura. Ambos repositorios existen sólo dentro del proceso del ejemplo; el script no publica en el catálogo de tu aplicación.
