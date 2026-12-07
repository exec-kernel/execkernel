---
title: "Versionar grafos"
description: "Modifica un proceso mientras hay sesiones en curso."
---

Tarde o temprano cambiarás un grafo que otras personas están utilizando. El [grafo de entrega](../getting-started/first-graph.md) puede tener varias revisiones sin cambiar su identidad. Una sesión recuerda con qué grafo, `graph_version` y `dsl_version` comenzó, y el motor se niega a continuarla con una revisión distinta (`VersionCompatibilityException`, `EK-GRAPH-060`).

Por tanto, trata una versión publicada como inmutable: asigna a cada cambio un nuevo número de versión y conserva la definición anterior mientras haya sesiones que la necesiten. Editar un archivo sin cambiar su versión anula esta comprobación.

## Tus opciones

1. **Seguir utilizando el grafo original** para las sesiones existentes y el nuevo para las sesiones nuevas. Es la opción más sencilla y segura.
2. **Actualizar una sesión** a una versión que hayas revisado.

## Actualizar una sesión

Tú decides qué cambios de versión están permitidos mediante una política. Guarda [VersionsReviewedUpgrade.php](https://docs.execkernel.org/examples/guides/VersionsReviewedUpgrade.php) junto a `vendor/`; acepta una única versión de origen y un único grafo de destino:

```php
<?php
declare(strict_types=1);

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Domain\Versioning\SessionVersionMismatch;
use ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision;
use ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface;

/** The application supplies the exact target Graph it has reviewed. */
final class VersionsReviewedUpgrade implements SessionVersionUpgradePolicyInterface
{
    public function __construct(
        private readonly string $sourceVersion,
        private readonly Graph $target,
    ) {
    }

    public function resolve(SessionVersionMismatch $mismatch): SessionVersionUpgradeDecision
    {
        if ($mismatch->graph !== $this->target
            || $mismatch->state->graphCode !== $this->target->graphCode
            || $mismatch->sessionGraphVersion !== $this->sourceVersion
            || $mismatch->sessionDslVersion !== $this->target->dslVersion
            || $this->target->graphVersion === null) {
            return SessionVersionUpgradeDecision::block('No reviewed upgrade for this session.');
        }

        $data = $mismatch->state->toArray();
        $data['graph_version'] = $this->target->graphVersion;

        return SessionVersionUpgradeDecision::allow(state: SessionState::fromArray($data));
    }
}
```

Descarga [delivery-v1.json](https://docs.execkernel.org/examples/guides/delivery-v1.json) y [delivery-v2.json](https://docs.execkernel.org/examples/guides/delivery-v2.json) junto a la política. Comparten el código `delivery-options`, los mismos identificadores y reglas, y cambia el título de la recogida. Ambos declaran la versión de DSL y de esquema `1.0`; sus versiones de grafo son `1.0.0` y `1.1.0`. Mantenlos separados de un catálogo indexado por código que espera un único archivo por código de grafo.

Guarda [upgrade-delivery.php](https://docs.execkernel.org/examples/guides/upgrade-delivery.php) en el mismo directorio:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/VersionsReviewedUpgrade.php';

use ExecKernel\Domain\Session\Context;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\JsonGraphLoader;

$loader = new JsonGraphLoader();
$old = $loader->load(__DIR__ . '/delivery-v1.json');
$new = $loader->load(__DIR__ . '/delivery-v2.json');

$engine = (new ExecKernelFactory())->build(
    versionUpgradePolicy: new VersionsReviewedUpgrade('1.0.0', $new),
);

$state = $engine->start($old, 'en', new Context([]))->state;
$state = $engine->choose($new, $state, 10, 'en')->state;

echo $state->toArray()['graph_version'], PHP_EOL;
```

```text
1.1.0
```

Ejecuta `php upgrade-delivery.php`. La actualización solo ocurre en `choose()`, nunca en una lectura, y el historial de la sesión debe seguir siendo compatible con el nuevo grafo. Una política debe revisar tanto el significado del destino como sus identificadores; que las versiones coincidan no demuestra por sí solo la compatibilidad. Guarda el estado devuelto mediante una [escritura condicional](concurrency.md).

## Distinguir los números de versión

La comprobación de compatibilidad del grafo utiliza una versión del motor cuyo valor predeterminado es `1.0.0` y que no tiene ninguna entrada para la versión mayor `0`. **No es** la versión del paquete (`{{CORE_VERSION}}`), así que no pases allí la versión del paquete. Las versiones del grafo, DSL, esquema, paquete y compatibilidad del modelo de ejecución cumplen funciones distintas. Consulta la [matriz de compatibilidad de versiones](https://docs.execkernel.org/es/reference/version-compatibility/).

## Migrar definiciones

Si quieres cambios que se puedan revisar, `execkernel migrate` genera y aplica planes sobre una definición de grafo, con planes de reversión cuando el cambio se puede deshacer (consulta la [guía de publicación de cambios de grafos](https://docs.execkernel.org/es/production/publishing-changes/)). Las migraciones modifican grafos, no las sesiones almacenadas.
