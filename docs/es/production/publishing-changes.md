---
title: "Publicar cambios de grafos"
description: "Convierte un cambio revisado en una nueva revisión de grafo, comprobada antes de guardarla."
---

En [Versionar grafos](../guides/versioning.md), manteníamos disponible la definición original mientras introducíamos una nueva revisión. Para muchos proyectos basta con preparar y validar un nuevo archivo JSON. Cuando los cambios necesitan una migración revisada, una compensación y una publicación confirmada, utiliza el pipeline de actualización.

Esta guía utiliza un grafo de solicitudes de soporte. Cambiaremos el nombre de su primera pantalla a «Describe your request», manteniendo intactos el recorrido y la revisión existente.

## Preparar una migración

Descarga [migration-source.json](https://docs.execkernel.org/examples/production/migration-source.json), [migration-plan.json](https://docs.execkernel.org/examples/production/migration-plan.json) y [migration-roundtrip.php](https://docs.execkernel.org/examples/production/migration-roundtrip.php) junto al directorio `vendor/` de tu proyecto.

El plan identifica la instantánea original mediante su hash y describe el cambio. Este es el cambio de título en inglés; el plan actualiza también el título en español:

```json
{
  "type": "RENAME_NODE",
  "nodeId": 10,
  "lang": "en",
  "title": "Describe your request"
}
```

El ejemplo analiza y valida el plan, y después lo aplica a la instantánea original:

```php
$plan = (new MigrationPlanParser())->parseFile(__DIR__ . '/migration-plan.json');
$mode = CompatibilityMode::STRICT;

(new MigrationValidator())->validate($plan, $source, $mode);
$applier = new MigrationApplier();
$candidate = $applier->apply($plan, $source, $mode);
```

Aquí `$source` es la definición original decodificada. El plan está vinculado a esa instantánea: un cambio en el original después de la revisión no debe sobrescribirse silenciosamente.

Ejecuta `php migration-roundtrip.php` para ver los títulos antes y después y el plan de compensación. Aplicar la compensación restaura el contenido original, pero no los bytes de la instantánea original: el registro de migraciones conserva tanto el cambio inicial como su compensación.

![Una migración cambia el título y una compensación restaura su valor original, conservando ambas entradas del registro.](https://docs.execkernel.org/docs-assets/production/migration-compensation-es.svg)

## Publicar una revisión

El pipeline de actualización coordina las comprobaciones y delega el almacenamiento en tu aplicación. Descarga [publication-example.php](https://docs.execkernel.org/examples/production/publication-example.php) y [publication-memory-repository.php](https://docs.execkernel.org/examples/production/publication-memory-repository.php) junto a los archivos de migración.

```php
$request = new UpgradeExportRequest('support-request', '1.0.0', '1.1.0');

$repository = new PublicationMemoryRepository();
$result = publicationPipeline($source, $planJson, $repository)->run($request);
```

El programa completo define `publicationPipeline()`, proporciona las etapas y utiliza un repositorio en memoria. No publica en un catálogo real.

| Etapa | Qué hace |
| --- | --- |
| `EXPORT` | Obtiene el origen y comprueba su identidad |
| `CHECK` | Comprueba la compatibilidad de versiones |
| `MIGRATOR` | Obtiene el plan de migración |
| `VALIDATE` | Lo aplica y valida la revisión propuesta |
| `ROLLBACK` | Construye el plan de compensación |
| `DRY_RUN` | Recorre un camino por la revisión propuesta |
| `PUBLISH` | Almacena la nueva revisión y la confirma leyéndola de nuevo |

![El pipeline prepara y comprueba una revisión propuesta antes de delegar su publicación y confirmar la revisión almacenada.](https://docs.execkernel.org/docs-assets/production/publication-pipeline-es.svg)

Un fallo anterior a la publicación no publica una revisión. La simulación sigue un camino disponible hasta un terminal; no explora todos los contextos ni recorridos. Prueba las alternativas de las que depende tu aplicación.

Ejecuta `php publication-example.php`. La salida confirma el grafo `support-request`, la versión `1.1.0`, el título «Describe your request» y la compensación vinculada a la instantánea publicada. Tu repositorio de producción debe garantizar la creación atómica de revisiones inmutables y proporcionar una lectura de comprobación fiable. El ejemplo en memoria solo sirve para un proceso.

## Cuando se pierde la confirmación

El mismo programa simula un repositorio que almacena una revisión pero pierde su confirmación. El pipeline no puede confirmar la escritura. No reintenta automáticamente, no elimina la revisión ni ejecuta una compensación.

Lee el código y la versión de grafo solicitados de tu repositorio. Compara la instantánea observada con la revisión propuesta y revisada antes de decidir qué hacer. El ejemplo verifica que la revisión observada coincide con la propuesta y que solo se intentó una escritura.

Publicar una nueva revisión no actualiza las sesiones existentes ni activa la revisión en el catálogo de tu aplicación. Mantén explícitas esas decisiones. Para restaurar un contenido anterior, publica otra revisión inmutable utilizando el cambio compensatorio; no deshace los efectos externos de negocio.

Consulta el [formato del plan de migración](https://docs.execkernel.org/es/reference/migration-plan/) y la [matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/) para conocer los contratos exactos. Las versiones de grafo y modelo de este ejemplo no son versiones de distribución del paquete.
