---
title: "Matriz de compatibilidad de versiones"
description: "Restricciones de paquetes, políticas numéricas de compatibilidad y combinaciones ejecutadas por los ejemplos de integración."
---

ExecKernel utiliza versiones para seleccionar un paquete, validar un formato de grafo, comparar una sesión con su grafo y comprobar declaraciones de compatibilidad SDK/API. Esos valores no son intercambiables. Esta referencia separa los requisitos de paquetes, la política codificada en la matriz incluida y la evidencia de ejecución de combinaciones concretas.

## Dominios de versión

| Versión | Dónde aparece | Interpretación |
| --- | --- | --- |
| Release de paquete | Metadatos Composer/npm | Identificador de distribución, incluida una prerelease como `0.2.0-rc.2`. |
| Versión de compatibilidad del motor | Configuración de loader/importador/plugin | `major.minor.patch` numérico utilizado por la política; suele valer `1.0.0` por defecto. No se lee automáticamente de la versión del paquete instalado. |
| `graphVersion` / `graph_version` | Grafo y sesión | Revisión del grafo. La restauración la compara con la registrada en la sesión; la regla opcional de validación de versiones también comprueba su sintaxis y major del motor. |
| `schemaVersion` / `schema_version` | Definición del grafo | Versión numérica del modelo de schema de grafo. |
| `dslVersion` / `dsl_version` | Grafo y sesión | Versión numérica del modelo FlowDSL y revisión registrada para compatibilidad de sesión. |
| `version` de condición | Condición declarativa | Versión numérica opcional del contrato de regla. |
| Declaración SDK/API | Petición al middleware HTTP del core | SDK `major.minor.patch` y major de API normalizado, como `v1`. |
| `version` de plantilla | Manifiesto de plantilla | `v1`, `v1.2` o `v1.2.3`; consulta el [schema de plantillas](https://docs.execkernel.org/es/reference/template-manifest-schema/). |

`VersionNumber::semver` acepta exactamente tres componentes numéricos no negativos. `VersionNumber::model` admite dos o tres y devuelve la pareja major/minor. Los componentes rechazan ceros iniciales salvo `0` y valores fuera del rango entero de PHP. Estos parsers numéricos no admiten sufijos de prerelease/build. Por tanto, un identificador de paquete válido como `0.2.0-rc.2` no es una entrada válida de política del motor.

`VersionNumber::api` normaliza un major de API con prefijo `v` opcional, sin distinguir mayúsculas, y elimina espacios ASCII exteriores: `" V2 "` se convierte en `"v2"`. No interpreta `1.2` como API `v1`.

## Requisitos de paquetes y combinaciones verificadas

| Componente o combinación | Declaración | Evidencia de ejecución y límite |
| --- | --- | --- |
| Paquete PHP core | `php: ^8.2` en `composer.json` | Los ejemplos de core, CLI e integración local se ejecutan con PHP `8.3.37`. La restricción Composer no demuestra ejecución en cada versión PHP admitida. |
| API independiente | versión API `0.2.0`; `php: ^8.2`; dependencia exacta `execkernel/execkernel: 0.2.0` | Los ejemplos de integración y despliegue utilizan el core fijado con el lockfile de API y SQLite. Un core posterior arbitrario queda fuera de ese pin. |
| SDK PHP | Incluido en los paths de autoload del paquete core | Los contratos locales y remotos se ejecutan con ese core y la API independiente; en este árbol no es un paquete Composer con versión propia. |
| SDK JavaScript | `@execkernel/sdk`, versión `0.2.0`, CommonJS, `index.js` e `index.d.ts` | Ejemplos y comprobaciones de cliente en Node `22.23.5`; declaraciones comprobadas con TypeScript `5.9.3`. No se declara rango `engines`. |
| Transporte JavaScript de navegador | Necesita `fetch` global o `fetchImpl` aportado | Fetch es la dependencia de transporte; ejecutar en Node no establece una matriz de versiones de navegador soportadas. |
| Comprobación del consumidor TypeScript | Consumidor `.cts`, `strict`, target `ES2022`, módulo y resolución de módulos `NodeNext`, libs `ES2022,DOM` | Comprueba las declaraciones incluidas y emite CommonJS para ese consumidor; no garantiza cualquier modo de compilador o bundler. |

El SDK JavaScript está preparado para su publicación pública en npm (`publishConfig.access: public`), pero la configuración no demuestra que ya esté disponible en el registro. El pin de API y la matriz incluida tampoco garantizan la disponibilidad de futuras versiones del motor, el editor o los SDK.

Las guías de [PHP local](https://docs.execkernel.org/es/integration/local-php-sdk/), [PHP remoto](https://docs.execkernel.org/es/integration/remote-php-sdk/) e [integración JavaScript](https://docs.execkernel.org/es/integration/javascript-typescript-sdk/) muestran los contratos de aplicación correspondientes.

## Política incluida de motor y modelo

`CompatibilityMatrixLoader` lee `resources/versioning/EXECKERNEL_VERSION_MATRIX.json`. Puedes descargar la [matriz JSON](https://docs.execkernel.org/examples/reference/version-compatibility-matrix.json) para consultar la declaración exacta.

Los números siguientes son **majores configurados de política**. Cada celda describe una decisión del validador; no informa de que se haya ejecutado un producto con ese número de release.

| Major del motor | Major de modelo 1 | Major de modelo 2 | Major de modelo 3 | Major de modelo 4 |
| --- | --- | --- | --- | --- |
| `1` | compatible | warning, sujeto al límite minor | incompatible | incompatible |
| `2` | compatible | compatible | warning | incompatible |
| `3` | warning | compatible | compatible | warning |

Para el motor major `1` con modelo major `2`, los minors hasta `3` conservan `warning`; los superiores a `3` son `incompatible`. Una pareja ausente o un argumento numérico negativo resulta incompatible.

`CompatibilityMatrix::modelCompatibility(int $engineMajor, int $modelMajor, int $modelMinor): CompatibilityLevel` aplica la consulta y la restricción minor:

```php
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

$matrix = new CompatibilityMatrix(new CompatibilityMatrixLoader());

$matrix->modelCompatibility(1, 2, 3)->value; // "warning"
$matrix->modelCompatibility(1, 2, 4)->value; // "incompatible"
```

El resultado es un valor de política. Para decidir si puede cargarse un grafo, también deben superarse el modo de validación del llamante y las comprobaciones de sus demás campos.

### Cómo utiliza la política la validación del grafo

`VersionCompatibilityRule(engineVersion, mode, …)` comprueba versiones de grafo, schema y DSL.

| Entrada o resultado | `LOOSE` | `STRICT` |
| --- | --- | --- |
| Versión de grafo/schema/DSL ausente | Se tolera el campo ausente. | Fallo por versión obligatoria. |
| Versión de motor inválida | Rechazo. | Rechazo. |
| Versión de grafo presente no numérica | Advertencia: compatibilidad sin verificar. | Rechazo. |
| Versión numérica de grafo con major distinto del motor | Rechazo. | Rechazo. |
| Versión de modelo schema/DSL presente e incorrecta | Rechazo. | Rechazo. |
| Política de modelo `compatible` | Esta regla la acepta. | Esta regla la acepta. |
| Política de modelo `warning` | Registra advertencia. | Rechaza como estructura de grafo inválida. |
| Política de modelo `incompatible` | Rechazo. | Rechazo. |

Los fallos de versión utilizan `VersionCompatibilityException`, código `EK-GRAPH-060`. Una advertencia de modelo rechazada en modo estricto utiliza `InvalidGraphStructureException`, `EK-SEC-LOD-001`. Otros límites de carga pueden envolver los fallos de validación con su propio contexto.

El flag estructural `strict` del importador es distinto de `compatibilityMode`. Configura la política deseada explícitamente en lugar de suponer que un único booleano controla ambas. [Compatibilidad de versiones y actualización de sesiones](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) explica cómo combinar estas comprobaciones con sesiones en curso.

## Política de editor y modelo

`EditorModelCompatibilityMatrix` lee esta política declarada independiente:

| Major del editor | Major de modelo 1 | Major de modelo 2 | Major de modelo 3 |
| --- | --- | --- | --- |
| `1` | compatible | compatible, sujeto al límite minor | incompatible |
| `2` | compatible | compatible | compatible |
| `3` | warning | compatible | compatible |

Editor major `1` con modelo major `2` acepta el minor `0` en la matriz; los superiores son incompatibles. Las parejas desconocidas y argumentos negativos son incompatibles. Esta tabla es un contrato de política del editor, no evidencia de que se haya ejecutado una distribución de editor ni todas las combinaciones.

## Política de declaraciones SDK/API

`SdkApiCompatibilityMatrix` declara:

| Major del SDK | Declaraciones API soportadas |
| --- | --- |
| `1` | `v1` |
| `2` | `v1`, `v2` |
| Otro | Lista vacía |

`SdkApiCompatibilityValidator` del core se utiliza en [ExecKernelHttpMiddleware](https://docs.execkernel.org/es/reference/core-http-replay-middleware/). Lee declaraciones API desde `X-ExecKernel-Api-Version`, `X-Api-Version`, `api_version` y un segmento de versión inicial reconocido en la ruta. Las declaraciones SDK proceden de `X-ExecKernel-Sdk-Version`, `X-Sdk-Version` y `sdk_version`.

Los alias contradictorios y las declaraciones mal formadas fallan la validación de entrada. La comparación de matriz se ejecuta solo cuando están presentes ambas versiones. Una declaración aislada válida no constituye una comprobación completa de compatibilidad. Una pareja no admitida produce `SdkApiCompatibilityException` con `EK-VERSION-100` y la lista de APIs soportadas.

Ni el SDK PHP ni el JavaScript envían automáticamente estas declaraciones o ejecutan esta comprobación. La API independiente no instala este validador del core. Detectar una versión en una ruta tampoco crea un alias de routing. Por tanto, una celda SDK `2` / API `v2` no implica que el servicio independiente exponga endpoints `/v2`.

## Versiones de reglas y revisiones de sesión

`RuleVersionCompatibilityRule` admite major `1` para las reglas integradas de [Reglas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/). Omitir la versión evita esta comprobación. Una versión aportada debe tener tres componentes numéricos; los tipos de regla desconocidos o majores no admitidos fallan con `EK-GRAPH-060`. Esta regla normaliza el alias `custom` a `custom_rule`.

La sesión registra las revisiones de grafo y DSL con las que se creó. La compatibilidad del runtime las compara con el grafo aportado y consulta `SessionVersionUpgradePolicyInterface` si corresponde y está configurada. Una celda compatible de modelo no vuelve intercambiables revisiones de sesión distintas, y una decisión de actualización no publica ni persiste automáticamente un grafo nuevo.

Si un minor de modelo supera el límite declarado, mantén esa definición fuera del runtime seleccionado, utiliza una definición realmente soportada o completa una migración validada. Si el fallo es una discrepancia de revisión de sesión, sigue el [procedimiento de actualización](https://docs.execkernel.org/es/state/version-compatibility-upgrades/) y el [contrato de migración](https://docs.execkernel.org/es/reference/migration-plan/). Cambiar únicamente la etiqueta de versión no demuestra compatibilidad del grafo ni del estado guardado.
