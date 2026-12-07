---
title: "Matriz de compatibilidad de versiones"
description: "Restricciones de paquetes, políticas de compatibilidad numérica y combinaciones utilizadas por los ejemplos de integración actuales."
---

Las versiones de distribución de paquetes, la compatibilidad numérica del modelo, las revisiones de grafo y las declaraciones de protocolo pertenecen a dominios de versión distintos.

## Dominios de versión

| Versión | Dónde aparece | Interpretación |
| --- | --- | --- |
| Versión de distribución del paquete | Metadatos de Composer/npm | Identificador de distribución, incluida una versión preliminar como `0.2.0-rc.2`. |
| Versión de compatibilidad motor/modelo | Política de modelo del cargador/importador | `major.minor.patch` numérico, habitualmente `1.0.0` por defecto; no se deduce de la versión de distribución. |
| Versión del motor para compatibilidad de plugins | `PluginRegistry(engineVersion: …)` | Entrada explícita de comparación para requisitos de manifiesto; valor predeterminado `1.0.0`, no se detecta a partir del paquete instalado. Consulta [Contratos de plugins](https://docs.execkernel.org/es/reference/plugin-extension-contracts/). |
| `graphVersion` / `graph_version` | Grafo y sesión | Revisión de grafo. La recuperación en ejecución la compara con la revisión registrada de la sesión; la regla opcional de validación de versiones comprueba también su sintaxis y la versión mayor del motor. |
| `schemaVersion` / `schema_version` | Definición de grafo | Versión numérica del modelo para el esquema de grafo. |
| `dslVersion` / `dsl_version` | Grafo y sesión | Versión numérica del modelo para FlowDSL y revisión registrada utilizada por la compatibilidad de sesiones. |
| `version` de condición | Condición declarativa | Versión numérica opcional del contrato de regla. |
| Declaración SDK/API | Petición al middleware HTTP de Core | `major.minor.patch` de SDK y versión mayor de API normalizada como `v1`. |
| `version` de plantilla | Manifiesto de plantilla | `v1`, `v1.2` o `v1.2.3`; consulta el [esquema de plantillas](https://docs.execkernel.org/es/guides/graph-tools/). |

`VersionNumber::semver` admite exactamente tres componentes numéricos no negativos. `VersionNumber::model` admite dos o tres y devuelve el par mayor/menor. Los componentes rechazan ceros iniciales salvo `0` y valores fuera del rango de enteros de PHP. Estos analizadores numéricos no admiten sufijos de versión preliminar/build. Por tanto, un identificador de paquete válido como `0.2.0-rc.2` no es una entrada válida de política del motor.

`VersionNumber::api` normaliza una versión mayor de API con prefijo `v` opcional, sin distinguir mayúsculas de minúsculas, y elimina espacios ASCII de los extremos: `" V2 "` se convierte en `"v2"`. No interpreta `1.2` como API `v1`.

## Compatibilidad de distribución

| Componente | Declaración |
| --- | --- |
| Paquete PHP Core | `execkernel/execkernel: {{CORE_VERSION}}`; PHP `^8.2`. |
| API independiente | Versión de API `{{API_VERSION}}`; PHP `^8.2`; dependencia exacta de Core `execkernel/execkernel: {{CORE_VERSION}}`. |
| SDK PHP | Incluido en Core; no es un paquete Composer con versión independiente. |
| SDK JavaScript | `@execkernel/sdk`, versión `{{JS_SDK_VERSION}}`, CommonJS, `index.js` y `index.d.ts`. No se declara rango `engines` de Node. |
| Transporte fetch | `fetch` global o `fetchImpl` proporcionado. |

Estas declaraciones no son una matriz de pruebas de navegadores o versiones PHP. Las imágenes de despliegue API y web se publican juntas; mantén sus etiquetas alineadas.

**Estabilidad (0.x):** las versiones menores pueden cambiar deliberadamente el contrato público; las versiones de parche pretenden ser compatibles. Utiliza la serie menor que hayas probado e incluye los archivos de bloqueo en tus commits. Consulta [Instalación](https://docs.execkernel.org/es/getting-started/installation/) y el [registro de cambios](https://github.com/exec-kernel/execkernel/blob/main/CHANGELOG.md).

## Política motor/modelo incluida

`CompatibilityMatrixLoader` lee `resources/versioning/EXECKERNEL_VERSION_MATRIX.json`. Descarga el [JSON de la matriz](https://docs.execkernel.org/examples/reference/version-compatibility-matrix.json) para inspeccionar la declaración exacta.

Versiones mayores de la política configurada, no versiones de distribución probadas:

| Versión mayor del motor | Modelo mayor 1 | Modelo mayor 2 | Modelo mayor 3 | Modelo mayor 4 |
| --- | --- | --- | --- | --- |
| `1` | compatible | advertencia, sujeto al límite menor | incompatible | incompatible |
| `2` | compatible | compatible | advertencia | incompatible |
| `3` | advertencia | compatible | compatible | advertencia |

Para motor mayor `1` con modelo mayor `2`, las versiones menores de modelo hasta `3` conservan `warning`; las mayores que `3` son `incompatible`. Un par ausente o argumento numérico negativo es incompatible.

`CompatibilityMatrix::modelCompatibility(int $engineMajor, int $modelMajor, int $modelMinor): CompatibilityLevel` aplica esa búsqueda y la excepción por versión menor:

```php
use ExecKernel\Domain\Versioning\CompatibilityMatrix;
use ExecKernel\Infrastructure\Versioning\CompatibilityMatrixLoader;

$matrix = new CompatibilityMatrix(new CompatibilityMatrixLoader());

$matrix->modelCompatibility(1, 2, 3)->value; // "warning"
$matrix->modelCompatibility(1, 2, 4)->value; // "incompatible"
```

Es una consulta de política; la carga requiere también las demás comprobaciones de validación.

### Cómo utiliza la validación del grafo la política

`VersionCompatibilityRule(engineVersion, mode, …)` comprueba las versiones de grafo, esquema y DSL.

| Entrada o resultado | `LOOSE` | `STRICT` |
| --- | --- | --- |
| Versión de grafo/esquema/DSL ausente | Se tolera el campo ausente. | Fallo por versión obligatoria. |
| Versión del motor no válida | Rechazada. | Rechazada. |
| Versión de grafo presente no numérica | Advertencia: compatibilidad sin verificar. | Rechazada. |
| Versión numérica de grafo con versión mayor de motor distinta | Rechazada. | Rechazada. |
| Versión de modelo de esquema/DSL presente mal formada | Rechazada. | Rechazada. |
| Política de modelo `compatible` | Aceptada por esta regla. | Aceptada por esta regla. |
| Política de modelo `warning` | Se registra una advertencia. | Rechazada como estructura de grafo no válida. |
| Política de modelo `incompatible` | Rechazada. | Rechazada. |

Los fallos de versión utilizan `VersionCompatibilityException`, código `EK-GRAPH-060`. Una advertencia de modelo rechazada en modo estricto utiliza `InvalidGraphStructureException`, `EK-SEC-LOD-001`. Otros límites de carga pueden envolver los fallos de validación con su propio contexto.

`strict` estructural y `compatibilityMode` de versión son independientes. Consulta [Versionar grafos](https://docs.execkernel.org/es/guides/versioning/).

## Política editor/modelo

`EditorModelCompatibilityMatrix` lee esta política declarada independiente:

| Versión mayor del editor | Modelo mayor 1 | Modelo mayor 2 | Modelo mayor 3 |
| --- | --- | --- | --- |
| `1` | compatible | compatible, sujeto al límite menor | incompatible |
| `2` | compatible | compatible | compatible |
| `3` | advertencia | compatible | compatible |

Editor 1 / modelo 2 admite solo la versión menor 0. Los pares ausentes o argumentos negativos son incompatibles. Son datos de política, no un editor publicado ni una combinación probada.

## Política de declaraciones SDK/API

`SdkApiCompatibilityMatrix` declara:

| Versión mayor del SDK | Declaraciones de API admitidas |
| --- | --- |
| `1` | `v1` |
| `2` | `v1`, `v2` |
| Otra | Lista vacía |

El `SdkApiCompatibilityValidator` de Core se utiliza en [ExecKernelHttpMiddleware](https://docs.execkernel.org/es/reference/core-http-replay-middleware/). Lee declaraciones de API desde `X-ExecKernel-Api-Version`, `X-Api-Version`, `api_version` y un segmento de versión inicial reconocido en la ruta. Las declaraciones de SDK proceden de `X-ExecKernel-Sdk-Version`, `X-Sdk-Version` y `sdk_version`.

Los alias en conflicto y las declaraciones mal formadas no superan la validación de entrada. La comparación de matriz se ejecuta solo cuando están presentes ambas versiones API y SDK. Una declaración aislada válida no es una comprobación completa de compatibilidad. Un par no admitido provoca `SdkApiCompatibilityException` con `EK-VERSION-100` y la lista de API admitidas.

Los SDK no envían estas declaraciones ni realizan automáticamente esta comprobación de matriz. La API independiente no instala el validador. Una versión detectada en la ruta no es un alias de enrutamiento.

## Versiones de reglas y revisiones de sesión

`RuleVersionCompatibilityRule` permite la versión mayor `1` para las reglas integradas enumeradas en [Reglas y parámetros de condiciones](https://docs.execkernel.org/es/reference/rules-condition-parameters/). Una versión ausente omite esta comprobación. Una versión proporcionada debe tener tres componentes numéricos; los tipos de regla desconocidos o versiones mayores no admitidas fallan con `EK-GRAPH-060`. Esta regla normaliza el alias `custom` a `custom_rule`.

Una sesión registra las revisiones de grafo y DSL con las que se creó. La compatibilidad en ejecución compara esas revisiones con el grafo proporcionado y consulta un `SessionVersionUpgradePolicyInterface` configurado cuando corresponde. Una celda compatible de la matriz de modelo no hace intercambiables distintas revisiones de sesión, y una decisión de actualización no publica ni persiste automáticamente un grafo nuevo.

Las etiquetas de versión por sí solas no establecen compatibilidad. Para cambios de grafo/sesión, consulta [Versionar grafos](https://docs.execkernel.org/es/guides/versioning/) y [Plan de migración](https://docs.execkernel.org/es/reference/migration-plan/).
